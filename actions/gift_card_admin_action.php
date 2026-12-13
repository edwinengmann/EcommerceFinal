<?php
require_once __DIR__ . '/../core/admin_helpers.php';
require_once __DIR__ . '/../core/gift_card_helpers.php';

$destination = 'views/admin/gift_cards.php';
$intent = isset($_POST['intent']) && is_string($_POST['intent']) ? $_POST['intent'] : '';
$giftCardId = isset($_POST['gift_card_id']) ? (int) $_POST['gift_card_id'] : 0;
$cardPage = static function ($id) {
    return 'views/admin/gift_cards.php?card=' . (int) $id . '#card';
};
if ($giftCardId > 0) {
    $destination = $cardPage($giftCardId);
}
admin_require_post($destination);
unset($_SESSION['gift_card_admin_issue']);

$readText = static function ($name, $maxLength) {
    $value = isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
    $value = (string) preg_replace('/[^\P{C}]/u', '', $value);
    if (mb_strlen($value) > $maxLength) {
        throw new InvalidArgumentException('One of the fields is too long.');
    }
    return $value;
};
$readAmount = static function ($name) {
    $raw = isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
    if (!preg_match('/\A-?[0-9]{1,6}(\.[0-9]{1,2})?\z/', $raw)) {
        throw new InvalidArgumentException('Enter the amount as a number, for example 250 or 99.50.');
    }
    return round((float) $raw, 2);
};

try {
    $connection = (new Database())->getConnection();
    if (!gift_card_ensure_schema($connection)) {
        throw new InvalidArgumentException('The gift card tables could not be created. Run database/gift_cards_migration.sql in phpMyAdmin.');
    }

    if ($intent === 'issue') {
        $amount = $readAmount('amount');
        $recipientName = $readText('recipient_name', 200);
        $recipientEmail = strtolower($readText('recipient_email', 191));
        $senderName = $readText('sender_name', 100);
        $message = $readText('message', 500);
        if ($amount < 1 || $amount > GIFT_CARD_MAX) {
            throw new InvalidArgumentException('Gift card amounts must be between GHS 1 and GHS ' . number_format(GIFT_CARD_MAX) . '.');
        }
        if ($recipientName === '') {
            throw new InvalidArgumentException('Enter the name of the person getting the gift card.');
        }
        if (filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Enter a valid email address for the person getting the gift card.');
        }
        if ($senderName === '') {
            $senderName = '1NRI';
        }

        $insert = $connection->prepare(
            "INSERT INTO inri_gift_cards (
                initial_amount, balance, currency, status, source, send_to,
                purchaser_name, purchaser_email, recipient_name, recipient_email, sender_name, message
            ) VALUES (?, 0.00, 'GHS', 'pending', 'admin', 'someone', ?, ?, ?, ?, ?, ?)"
        );
        $insert->bind_param('dssssss', $amount, $senderName, $recipientEmail, $recipientName, $recipientEmail, $senderName, $message);
        $insert->execute();
        $newId = (int) $connection->insert_id;
        $insert->close();

        $card = gift_card_activate($connection, $newId, 'admin');
        $sent = false;
        try {
            $sent = gift_card_send_emails($connection, $card);
        } catch (Throwable $mailException) {
            error_log('INRI admin gift card email failed: ' . $mailException->getMessage());
        }
        $connection->close();
        admin_redirect_message(
            'Gift card ' . $card['code'] . ' created for ' . $recipientEmail . '. '
                . ($sent ? 'The code was emailed to them.' : 'The email could not be sent: use RESEND EMAIL, or give them the code yourself.'),
            $sent ? 'success' : 'error',
            $cardPage($newId)
        );
    }

    $card = $giftCardId > 0 ? gift_card_find_by_id($connection, $giftCardId) : null;
    if ($card === null) {
        throw new InvalidArgumentException('That gift card could not be found.');
    }

    if ($intent === 'resend') {
        if ($card['status'] !== 'active') {
            throw new InvalidArgumentException('Only active gift cards can be emailed.');
        }
        $sent = gift_card_send_emails($connection, $card);
        $connection->close();
        admin_redirect_message(
            $sent ? 'Gift card emailed to ' . $card['recipient_email'] . '.' : 'The email could not be sent. Check Email settings and try again.',
            $sent ? 'success' : 'error',
            $cardPage($giftCardId)
        );
    }

    if ($intent === 'disable' || $intent === 'enable') {
        $from = $intent === 'disable' ? 'active' : 'disabled';
        $to = $intent === 'disable' ? 'disabled' : 'active';
        if ($card['status'] !== $from) {
            throw new InvalidArgumentException($intent === 'disable' ? 'Only active gift cards can be disabled.' : 'That gift card is not disabled.');
        }
        $update = $connection->prepare('UPDATE inri_gift_cards SET status = ? WHERE gift_card_id = ? AND status = ?');
        $update->bind_param('sis', $to, $giftCardId, $from);
        $update->execute();
        $update->close();
        $connection->close();
        admin_redirect_message(
            $intent === 'disable' ? 'Gift card disabled. It cannot be used until you enable it again.' : 'Gift card enabled again.',
            'success',
            $cardPage($giftCardId)
        );
    }

    if ($intent === 'adjust') {
        $change = $readAmount('amount');
        $note = $readText('note', 255);
        if (abs($change) < 0.01) {
            throw new InvalidArgumentException('Enter an amount to add (for example 50) or take off (for example -50).');
        }
        if ($card['status'] !== 'active' && $card['status'] !== 'disabled') {
            throw new InvalidArgumentException('This gift card was never paid for, so its balance cannot be changed.');
        }
        $connection->begin_transaction();
        try {
            $locked = gift_card_find_by_id($connection, $giftCardId, true);
            $newBalance = round($locked['balance'] + $change, 2);
            if ($newBalance < 0) {
                throw new InvalidArgumentException('The balance cannot go below zero. It is GHS ' . number_format($locked['balance'], 2) . ' now.');
            }
            if ($newBalance > GIFT_CARD_MAX) {
                throw new InvalidArgumentException('The balance cannot go above GHS ' . number_format(GIFT_CARD_MAX) . '.');
            }
            $update = $connection->prepare('UPDATE inri_gift_cards SET balance = ? WHERE gift_card_id = ?');
            $update->bind_param('di', $newBalance, $giftCardId);
            $update->execute();
            $update->close();
            $noteValue = $note !== '' ? $note : 'Changed by admin';
            $insert = $connection->prepare(
                "INSERT INTO inri_gift_card_transactions (gift_card_id, order_id, amount, type, status, note)
                VALUES (?, NULL, ?, 'adjust', 'completed', ?)"
            );
            $insert->bind_param('ids', $giftCardId, $change, $noteValue);
            $insert->execute();
            $insert->close();
            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollback();
            throw $exception;
        }
        $connection->close();
        admin_redirect_message('Balance is now GHS ' . number_format($newBalance, 2) . '.', 'success', $cardPage($giftCardId));
    }

    throw new InvalidArgumentException('That gift card action is not valid.');
} catch (InvalidArgumentException $exception) {
    if ($intent === 'issue') {
        $_SESSION['gift_card_admin_issue'] = [];
        foreach (['amount', 'recipient_name', 'recipient_email', 'sender_name', 'message'] as $name) {
            $_SESSION['gift_card_admin_issue'][$name] = isset($_POST[$name]) && is_string($_POST[$name]) ? substr($_POST[$name], 0, 600) : '';
        }
        $destination = 'views/admin/gift_cards.php#issue';
    }
    admin_redirect_message($exception->getMessage(), 'error', $destination);
} catch (Throwable $exception) {
    error_log('INRI gift card admin action failed: ' . $exception->getMessage());
    admin_redirect_message('That could not be completed. Please try again.', 'error', $destination);
}
