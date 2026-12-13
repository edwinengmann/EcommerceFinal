<?php
require_once __DIR__ . '/../core/gift_card_helpers.php';

$back = app_url('views/gift_cards.php');
$fail = static function ($message) use ($back) {
    $_SESSION['gift_card_message'] = $message;
    $_SESSION['gift_card_message_type'] = 'error';
    $_SESSION['gift_card_form'] = [];
    foreach (['amount', 'custom_amount', 'send_to', 'recipient_name', 'recipient_email', 'sender_name', 'message', 'purchaser_email'] as $name) {
        $_SESSION['gift_card_form'][$name] = isset($_POST[$name]) && is_string($_POST[$name]) ? substr($_POST[$name], 0, 500) : '';
    }
    redirect($back);
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect($back);
}
if (!is_logged_in()) {
    $_SESSION['auth_message'] = 'Please sign in to buy a gift card.';
    $_SESSION['auth_message_type'] = 'error';
    redirect(app_url('views/login.php'));
}
$token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
if (empty($_SESSION['gift_card_csrf_token']) || !hash_equals($_SESSION['gift_card_csrf_token'], $token)) {
    $fail('Your session expired. Please try again.');
}

$text = static function ($name, $max) {
    $value = isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
    $value = preg_replace('/[^\P{C}\n]/u', '', str_replace("\r\n", "\n", $value));
    return mb_substr((string) $value, 0, $max);
};

// Amount: one of the presets or a whole-cedi custom amount.
$amountChoice = $text('amount', 10);
if ($amountChoice === 'custom') {
    $custom = $text('custom_amount', 10);
    if (!preg_match('/\A[0-9]{1,5}\z/', $custom)) {
        $fail('Enter a whole amount in cedis for your gift card.');
    }
    $amount = (int) $custom;
} elseif (in_array((int) $amountChoice, gift_card_amount_options(), true) && (string) (int) $amountChoice === $amountChoice) {
    $amount = (int) $amountChoice;
} else {
    $fail('Choose a gift card amount.');
}
if ($amount < GIFT_CARD_MIN || $amount > GIFT_CARD_MAX) {
    $fail('Gift cards can be from GHS ' . GIFT_CARD_MIN . ' to GHS ' . number_format(GIFT_CARD_MAX) . '.');
}

$purchaserEmail = strtolower($text('purchaser_email', 191));
if (filter_var($purchaserEmail, FILTER_VALIDATE_EMAIL) === false) {
    $fail('Enter your email address for the receipt.');
}
$purchaserName = trim((string) ($_SESSION['first_name'] ?? '') . ' ' . (string) ($_SESSION['last_name'] ?? ''));
$sendTo = $text('send_to', 10) === 'someone' ? 'someone' : 'self';
if ($sendTo === 'someone') {
    $recipientName = $text('recipient_name', 100);
    $recipientEmail = strtolower($text('recipient_email', 191));
    $senderName = $text('sender_name', 100);
    $message = $text('message', 300);
    if ($recipientName === '') {
        $fail("Enter the recipient's name.");
    }
    if (filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
        $fail("Enter the recipient's email address. That's where the gift card is sent.");
    }
    if ($senderName === '') {
        $fail('Enter your name so they know who the gift is from.');
    }
} else {
    $recipientName = $purchaserName;
    $recipientEmail = $purchaserEmail;
    $senderName = '';
    $message = '';
}

try {
    $secretKey = paystack_secret_key();
    $callbackUrl = gift_card_callback_url();
} catch (RuntimeException $exception) {
    error_log('INRI gift card Paystack configuration error: ' . $exception->getMessage());
    $fail('Online payment is temporarily unavailable. Please try again later.');
}

$connection = null;
$giftCardId = 0;
try {
    $connection = (new Database())->getConnection();
    if (!gift_card_ensure_schema($connection)) {
        throw new RuntimeException('Gift card tables are not available.');
    }
    $reference = 'INRIGC-' . strtoupper(bin2hex(random_bytes(10)));
    $customerId = (int) $_SESSION['customer_id'];
    $amountValue = (float) $amount;
    $insert = $connection->prepare(
        "INSERT INTO inri_gift_cards
        (initial_amount, balance, status, source, send_to, purchaser_customer_id, purchaser_name, purchaser_email,
         recipient_name, recipient_email, sender_name, message, payment_reference)
        VALUES (?, 0.00, 'pending', 'purchase', ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $insert->bind_param(
        'dsisssssss',
        $amountValue, $sendTo, $customerId, $purchaserName, $purchaserEmail,
        $recipientName, $recipientEmail, $senderName, $message, $reference
    );
    $insert->execute();
    $giftCardId = (int) $insert->insert_id;
    $insert->close();

    $authorizationUrl = paystack_initialize_transaction(
        $secretKey,
        $purchaserEmail,
        $amount * 100,
        $reference,
        $callbackUrl,
        ['type' => 'gift_card', 'gift_card_id' => $giftCardId, 'send_to' => $sendTo]
    );
    $connection->close();
    redirect($authorizationUrl);
} catch (Throwable $exception) {
    error_log('INRI gift card purchase failed: ' . $exception->getMessage());
    if ($connection !== null && $giftCardId > 0) {
        try {
            $failed = $connection->prepare("UPDATE inri_gift_cards SET status = 'failed' WHERE gift_card_id = ? AND status = 'pending'");
            $failed->bind_param('i', $giftCardId);
            $failed->execute();
            $failed->close();
        } catch (Throwable $ignored) {
        }
    }
    $fail('We could not start your Paystack payment. Please try again.');
}
