<?php
/*
 * 1NRI gift cards: bought with Paystack (like orders), emailed with a code,
 * and spent at checkout. Part of an order can be paid by gift card and the
 * rest by Paystack; if Paystack fails the gift card balance is given back.
 */
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/mail_helpers.php';
require_once __DIR__ . '/paystack_helpers.php';
require_once __DIR__ . '/tracking_helpers.php';

const GIFT_CARD_MIN = 50;
const GIFT_CARD_MAX = 5000;
const GIFT_CARD_VALID_MONTHS = 12;

function gift_card_amount_options()
{
    return [200, 500, 1000, 2000];
}

/**
 * Colour themes for the card design, picked by amount.
 * 'min' is the lowest amount that gets the theme; 'solid' is the email fallback colour.
 */
function gift_card_themes()
{
    return [
        'sunset' => ['min' => 0, 'solid' => '#ff3d77', 'gradient' => 'linear-gradient(135deg, #ff7a18 0%, #ff3d77 52%, #a83cff 100%)'],
        'electric' => ['min' => 400, 'solid' => '#2575fc', 'gradient' => 'linear-gradient(135deg, #6a11cb 0%, #2575fc 55%, #00c6ff 100%)'],
        'jade' => ['min' => 800, 'solid' => '#11998e', 'gradient' => 'linear-gradient(135deg, #134e5e 0%, #11998e 50%, #38ef7d 100%)'],
        'royal' => ['min' => 1500, 'solid' => '#e0218a', 'gradient' => 'linear-gradient(135deg, #8e2de2 0%, #ff0080 55%, #ff8c00 100%)'],
    ];
}

function gift_card_theme_name($amount)
{
    $chosen = 'sunset';
    foreach (gift_card_themes() as $name => $theme) {
        if ((float) $amount >= $theme['min']) {
            $chosen = $name;
        }
    }
    return $chosen;
}

/** Theme name => lowest amount, for the live preview on the gift card page. */
function gift_card_theme_steps_json()
{
    $steps = [];
    foreach (gift_card_themes() as $name => $theme) {
        $steps[] = [$name, $theme['min']];
    }
    return json_encode($steps);
}

/**
 * Creates the gift card tables and order columns when missing.
 * Call it before starting a transaction: ALTER/CREATE commit implicitly.
 */
function gift_card_ensure_schema($connection)
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $connection->query(
            "CREATE TABLE IF NOT EXISTS inri_gift_cards (
                gift_card_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(30) DEFAULT NULL,
                initial_amount DECIMAL(10,2) NOT NULL,
                balance DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                currency CHAR(3) NOT NULL DEFAULT 'GHS',
                status ENUM('pending','active','disabled','failed') NOT NULL DEFAULT 'pending',
                source ENUM('purchase','admin') NOT NULL DEFAULT 'purchase',
                send_to ENUM('self','someone') NOT NULL DEFAULT 'self',
                purchaser_customer_id INT UNSIGNED DEFAULT NULL,
                purchaser_name VARCHAR(200) DEFAULT NULL,
                purchaser_email VARCHAR(191) NOT NULL,
                recipient_name VARCHAR(200) DEFAULT NULL,
                recipient_email VARCHAR(191) NOT NULL,
                sender_name VARCHAR(100) DEFAULT NULL,
                message VARCHAR(500) DEFAULT NULL,
                payment_reference VARCHAR(191) DEFAULT NULL,
                payment_channel VARCHAR(50) DEFAULT NULL,
                paid_at DATETIME DEFAULT NULL,
                expires_at DATE DEFAULT NULL,
                email_sent_at DATETIME DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_inri_gift_cards_code (code),
                UNIQUE KEY uq_inri_gift_cards_reference (payment_reference),
                INDEX idx_inri_gift_cards_purchaser (purchaser_customer_id),
                INDEX idx_inri_gift_cards_recipient (recipient_email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $connection->query(
            "CREATE TABLE IF NOT EXISTS inri_gift_card_transactions (
                transaction_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                gift_card_id INT UNSIGNED NOT NULL,
                order_id INT UNSIGNED DEFAULT NULL,
                amount DECIMAL(10,2) NOT NULL,
                type ENUM('redeem','adjust') NOT NULL DEFAULT 'redeem',
                status ENUM('held','completed','reversed') NOT NULL DEFAULT 'completed',
                note VARCHAR(255) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_inri_gift_tx_card FOREIGN KEY (gift_card_id)
                    REFERENCES inri_gift_cards(gift_card_id) ON DELETE CASCADE,
                INDEX idx_inri_gift_tx_order (order_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        $existing = [];
        $result = $connection->query(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inri_orders'"
        );
        while ($row = $result->fetch_row()) {
            $existing[$row[0]] = true;
        }
        $result->free();
        $columns = [
            'gift_card_code' => 'ADD COLUMN gift_card_code VARCHAR(30) DEFAULT NULL',
            'gift_card_amount' => 'ADD COLUMN gift_card_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        ];
        $missing = array_diff_key($columns, $existing);
        if (count($missing) > 0) {
            $connection->query('ALTER TABLE inri_orders ' . implode(', ', $missing));
        }
        $ready = true;
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI gift card schema could not be prepared: ' . $exception->getMessage());
        $ready = false;
    }
    return $ready;
}

/** True when the gift card tables exist (safe to call inside a transaction). */
function gift_card_tables_exist($connection)
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }
    $result = $connection->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inri_gift_card_transactions'"
    );
    $row = $result->fetch_row();
    $result->free();
    $exists = (int) $row[0] === 1;
    return $exists;
}

/* ---------------------------- Codes ------------------------------------- */

/** Accepts "gc-ab12 cd34 ef56", "GCAB12CD34EF56" etc. Returns "GC-AB12-CD34-EF56" or null. */
function gift_card_normalise_code($input)
{
    $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $input));
    if (strpos($clean, 'GC') === 0) {
        $clean = substr($clean, 2);
    }
    if (!preg_match('/\A[A-HJ-NP-Z2-9]{12}\z/', $clean)) {
        return null;
    }
    return 'GC-' . substr($clean, 0, 4) . '-' . substr($clean, 4, 4) . '-' . substr($clean, 8, 4);
}

function gift_card_generate_code($connection)
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $raw = '';
        for ($i = 0; $i < 12; $i++) {
            $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $code = gift_card_normalise_code($raw);
        $check = $connection->prepare('SELECT 1 FROM inri_gift_cards WHERE code = ? LIMIT 1');
        $check->bind_param('s', $code);
        $check->execute();
        $check->bind_result($one);
        $taken = $check->fetch();
        $check->close();
        if (!$taken) {
            return $code;
        }
    }
    throw new RuntimeException('A gift card code could not be generated.');
}

/** "GC-AB12-••••-EF56" for places where the full code should not be shown. */
function gift_card_mask_code($code)
{
    $parts = explode('-', (string) $code);
    if (count($parts) !== 4) {
        return (string) $code;
    }
    return $parts[0] . '-' . $parts[1] . '-••••-' . $parts[3];
}

/* ---------------------------- Reading ----------------------------------- */

const GIFT_CARD_COLUMNS = 'gift_card_id, code, initial_amount, balance, currency, status, source, send_to,
    purchaser_customer_id, purchaser_name, purchaser_email, recipient_name, recipient_email, sender_name,
    message, payment_reference, payment_channel, paid_at, expires_at, email_sent_at, created_at';

function gift_card_fetch_rows($statement)
{
    $statement->execute();
    $statement->bind_result(
        $id, $code, $initial, $balance, $currency, $status, $source, $sendTo,
        $purchaserId, $purchaserName, $purchaserEmail, $recipientName, $recipientEmail, $senderName,
        $message, $reference, $channel, $paidAt, $expiresAt, $emailSentAt, $createdAt
    );
    $rows = [];
    while ($statement->fetch()) {
        $rows[] = [
            'gift_card_id' => (int) $id,
            'code' => $code,
            'initial_amount' => (float) $initial,
            'balance' => (float) $balance,
            'currency' => $currency,
            'status' => $status,
            'source' => $source,
            'send_to' => $sendTo,
            'purchaser_customer_id' => $purchaserId === null ? null : (int) $purchaserId,
            'purchaser_name' => (string) $purchaserName,
            'purchaser_email' => $purchaserEmail,
            'recipient_name' => (string) $recipientName,
            'recipient_email' => $recipientEmail,
            'sender_name' => (string) $senderName,
            'message' => (string) $message,
            'payment_reference' => $reference,
            'payment_channel' => $channel,
            'paid_at' => $paidAt,
            'expires_at' => $expiresAt,
            'email_sent_at' => $emailSentAt,
            'created_at' => $createdAt,
        ];
    }
    $statement->close();
    return $rows;
}

function gift_card_find_by_code($connection, $code, $forUpdate = false)
{
    $code = gift_card_normalise_code($code);
    if ($code === null) {
        return null;
    }
    $statement = $connection->prepare(
        'SELECT ' . GIFT_CARD_COLUMNS . ' FROM inri_gift_cards WHERE code = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
    );
    $statement->bind_param('s', $code);
    $rows = gift_card_fetch_rows($statement);
    return $rows[0] ?? null;
}

function gift_card_find_by_id($connection, $giftCardId, $forUpdate = false)
{
    $giftCardId = (int) $giftCardId;
    $statement = $connection->prepare(
        'SELECT ' . GIFT_CARD_COLUMNS . ' FROM inri_gift_cards WHERE gift_card_id = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
    );
    $statement->bind_param('i', $giftCardId);
    $rows = gift_card_fetch_rows($statement);
    return $rows[0] ?? null;
}

function gift_card_find_by_reference($connection, $reference, $forUpdate = false)
{
    $statement = $connection->prepare(
        'SELECT ' . GIFT_CARD_COLUMNS . ' FROM inri_gift_cards WHERE payment_reference = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
    );
    $statement->bind_param('s', $reference);
    $rows = gift_card_fetch_rows($statement);
    return $rows[0] ?? null;
}

function gift_card_is_expired(array $card)
{
    return !empty($card['expires_at']) && strtotime($card['expires_at'] . ' 23:59:59') < time();
}

/** Why a card cannot be spent, or null when it can. */
function gift_card_problem(?array $card)
{
    if ($card === null || $card['status'] === 'pending' || $card['status'] === 'failed') {
        return 'That gift card code was not found. Check it and try again.';
    }
    if ($card['status'] === 'disabled') {
        return 'That gift card has been disabled. Contact us if you think this is a mistake.';
    }
    if (gift_card_is_expired($card)) {
        return 'That gift card expired on ' . date('M j, Y', strtotime($card['expires_at'])) . '.';
    }
    if ($card['balance'] < 0.01) {
        return 'That gift card has no balance left.';
    }
    return null;
}

function gift_card_status_label(array $card)
{
    if ($card['status'] === 'pending') {
        return 'Awaiting payment';
    }
    if ($card['status'] === 'failed') {
        return 'Payment failed';
    }
    if ($card['status'] === 'disabled') {
        return 'Disabled';
    }
    if (gift_card_is_expired($card)) {
        return 'Expired';
    }
    return $card['balance'] < 0.01 ? 'Fully used' : 'Active';
}

/* ---------------------------- Activation -------------------------------- */

/**
 * Turns a paid card into a live one: gives it a code, balance and expiry.
 * Safe to call twice; returns the card.
 */
function gift_card_activate($connection, $giftCardId, $channel = null)
{
    $connection->begin_transaction();
    try {
        $card = gift_card_find_by_id($connection, $giftCardId, true);
        if ($card === null) {
            throw new RuntimeException('Gift card not found.');
        }
        if ($card['status'] === 'pending') {
            $code = gift_card_generate_code($connection);
            $id = (int) $giftCardId;
            $months = GIFT_CARD_VALID_MONTHS;
            $update = $connection->prepare(
                "UPDATE inri_gift_cards
                SET status = 'active', code = ?, balance = initial_amount, payment_channel = ?,
                    paid_at = NOW(), expires_at = DATE_ADD(CURDATE(), INTERVAL ? MONTH)
                WHERE gift_card_id = ? AND status = 'pending'"
            );
            $update->bind_param('ssii', $code, $channel, $months, $id);
            $update->execute();
            $update->close();
        }
        $connection->commit();
    } catch (Throwable $exception) {
        $connection->rollback();
        throw $exception;
    }
    return gift_card_find_by_id($connection, $giftCardId);
}

/* ---------------------------- Using at checkout ------------------------- */

/**
 * Takes $amount off a card for an order (inside the caller's transaction).
 * $status 'held' while Paystack is paying the rest, 'completed' otherwise.
 */
function gift_card_charge_for_order($connection, array $card, $orderId, $amount, $status)
{
    $amount = round((float) $amount, 2);
    $id = (int) $card['gift_card_id'];
    $update = $connection->prepare(
        "UPDATE inri_gift_cards SET balance = balance - ?
        WHERE gift_card_id = ? AND status = 'active' AND balance >= ?"
    );
    $update->bind_param('did', $amount, $id, $amount);
    $update->execute();
    $charged = $update->affected_rows === 1;
    $update->close();
    if (!$charged) {
        throw new InvalidArgumentException('Your gift card balance changed. Apply it again before paying.');
    }
    $orderId = (int) $orderId;
    $negative = -$amount;
    $insert = $connection->prepare(
        "INSERT INTO inri_gift_card_transactions (gift_card_id, order_id, amount, type, status)
        VALUES (?, ?, ?, 'redeem', ?)"
    );
    $insert->bind_param('iids', $id, $orderId, $negative, $status);
    $insert->execute();
    $insert->close();
}

/** Gives the balance back when an order's Paystack payment fails (inside a transaction). */
function gift_card_release_for_order($connection, $orderId)
{
    if (!gift_card_tables_exist($connection)) {
        return;
    }
    $orderId = (int) $orderId;
    $select = $connection->prepare(
        "SELECT transaction_id, gift_card_id, amount FROM inri_gift_card_transactions
        WHERE order_id = ? AND status = 'held' FOR UPDATE"
    );
    $select->bind_param('i', $orderId);
    $select->execute();
    $select->bind_result($transactionId, $giftCardId, $amount);
    $held = [];
    while ($select->fetch()) {
        $held[] = [(int) $transactionId, (int) $giftCardId, (float) $amount];
    }
    $select->close();
    foreach ($held as $row) {
        list($transactionId, $giftCardId, $amount) = $row;
        $refund = -$amount;
        $restore = $connection->prepare('UPDATE inri_gift_cards SET balance = balance + ? WHERE gift_card_id = ?');
        $restore->bind_param('di', $refund, $giftCardId);
        $restore->execute();
        $restore->close();
        $mark = $connection->prepare("UPDATE inri_gift_card_transactions SET status = 'reversed' WHERE transaction_id = ?");
        $mark->bind_param('i', $transactionId);
        $mark->execute();
        $mark->close();
    }
}

/** Marks held gift card amounts as spent once Paystack confirms the rest. */
function gift_card_complete_for_order($connection, $orderId)
{
    if (!gift_card_tables_exist($connection)) {
        return;
    }
    $orderId = (int) $orderId;
    $update = $connection->prepare(
        "UPDATE inri_gift_card_transactions SET status = 'completed' WHERE order_id = ? AND status = 'held'"
    );
    $update->bind_param('i', $orderId);
    $update->execute();
    $update->close();
}

/** Rate limit for code guessing: max 10 wrong codes per 15 minutes per visitor. */
function gift_card_lookup_allowed()
{
    $now = time();
    $attempts = array_values(array_filter(
        isset($_SESSION['gift_card_failed_lookups']) && is_array($_SESSION['gift_card_failed_lookups']) ? $_SESSION['gift_card_failed_lookups'] : [],
        static function ($time) use ($now) {
            return is_int($time) && $time > $now - 900;
        }
    ));
    $_SESSION['gift_card_failed_lookups'] = $attempts;
    return count($attempts) < 10;
}

function gift_card_record_failed_lookup()
{
    $_SESSION['gift_card_failed_lookups'][] = time();
}

/* ---------------------------- Emails ------------------------------------ */

function gift_card_email_html(array $card, $forPurchaser)
{
    $e = static function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };
    $amount = $card['currency'] . ' ' . number_format($card['initial_amount'], 2);
    $shopUrl = tracking_absolute_url('views/all_products.php');
    $giftUrl = tracking_absolute_url('views/gift_cards.php');
    $isGift = $card['send_to'] === 'someone';
    $from = $card['sender_name'] !== '' ? $card['sender_name'] : ($card['purchaser_name'] !== '' ? $card['purchaser_name'] : 'Someone special');

    if ($forPurchaser && $isGift) {
        $heading = 'YOUR GIFT CARD IS ON ITS WAY';
        $intro = 'Thank you for your purchase. We have emailed this ' . $e($amount) . ' gift card to <strong>'
            . $e($card['recipient_name'] !== '' ? $card['recipient_name'] : $card['recipient_email']) . '</strong> ('
            . $e($card['recipient_email']) . '). The code is below too, in case you want to pass it on yourself.';
    } elseif ($forPurchaser || !$isGift) {
        $heading = 'YOUR 1NRI GIFT CARD';
        $intro = 'Thank you for your purchase. Here is your ' . $e($amount) . ' gift card. Use the code at checkout.';
    } else {
        $heading = "YOU'VE RECEIVED A GIFT";
        $intro = '<strong>' . $e($from) . '</strong> sent you a ' . $e($amount) . ' 1NRI gift card.';
    }

    $messageBlock = $isGift && $card['message'] !== ''
        ? '<tr><td style="padding:0 32px 18px;"><div style="background:#faf9f7;padding:16px 18px;font-size:14px;line-height:1.7;color:#3a3734;font-style:italic;">“'
            . nl2br($e($card['message'])) . '”<br><span style="font-style:normal;color:#77736f;font-size:12px;">— ' . $e($from) . '</span></div></td></tr>'
        : '';
    $theme = gift_card_themes()[gift_card_theme_name($card['initial_amount'])];
    $logoUrl = tracking_absolute_url('images/inri-logo-white.png');
    $cardBlock = '<tr><td style="padding:0 32px 18px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="' . $theme['solid'] . '"'
        . ' style="background-color:' . $theme['solid'] . ';background-image:' . $theme['gradient'] . ';color:#fff;border-radius:14px;">'
        . '<tr><td style="padding:24px 24px 4px;"><img src="' . $e($logoUrl) . '" width="64" alt="1NRI" style="display:block;width:64px;height:auto;border:0;"></td>'
        . '<td align="right" style="padding:24px 24px 4px;font-size:10px;letter-spacing:4px;color:#ffffff;">GIFT CARD</td></tr>'
        . '<tr><td colspan="2" style="padding:18px 24px 14px;font-size:32px;font-weight:700;color:#ffffff;">' . $e($amount) . '</td></tr>'
        . '<tr><td colspan="2" style="padding:0 24px 6px;font-size:10px;letter-spacing:2px;color:#ffffff;opacity:0.85;">GIFT CARD CODE</td></tr>'
        . '<tr><td colspan="2" style="padding:0 24px 24px;font-family:Consolas,Menlo,monospace;font-size:22px;letter-spacing:3px;color:#ffffff;">' . $e($card['code']) . '</td></tr>'
        . '</table></td></tr>';
    $howTo = '<tr><td style="padding:0 32px 10px;font-size:13px;line-height:1.7;color:#3a3734;">'
        . '<strong>How to use it</strong><br>1. Add your pieces to the bag and go to checkout.<br>'
        . '2. Enter the code in the <strong>Gift card</strong> box and press Apply.<br>'
        . '3. The amount comes off your order. Any balance left stays on the card for next time.'
        . '</td></tr>'
        . '<tr><td style="padding:0 32px 18px;font-size:12px;color:#77736f;">Valid until '
        . $e(date('F j, Y', strtotime((string) $card['expires_at']))) . '. Check your balance any time at <a href="' . $e($giftUrl) . '" style="color:#111;">1NRI gift cards</a>.</td></tr>';

    return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $e($heading) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f2ef;font-family:Helvetica,Arial,sans-serif;color:#111;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px;color:#f4f2ef;">' . $e(strip_tags($intro)) . str_repeat('&#8204;&nbsp;', 30) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f2ef;padding:28px 12px;"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;">'
        . '<tr><td style="padding:28px 32px 8px;text-align:center;font-size:20px;letter-spacing:6px;font-weight:600;">1NRI</td></tr>'
        . '<tr><td style="padding:12px 32px 4px;text-align:center;font-size:18px;letter-spacing:2px;">' . $e($heading) . '</td></tr>'
        . '<tr><td style="padding:8px 32px 20px;text-align:center;font-size:14px;line-height:1.6;color:#4f4b47;">' . $intro . '</td></tr>'
        . $messageBlock . $cardBlock . $howTo
        . '<tr><td align="center" style="padding:4px 32px 28px;"><a href="' . $e($shopUrl) . '" style="display:inline-block;background:#111;color:#fff;text-decoration:none;padding:14px 26px;font-size:12px;letter-spacing:2px;">START SHOPPING</a></td></tr>'
        . '<tr><td style="padding:18px 32px;border-top:1px solid #eee;text-align:center;font-size:11px;color:#8a857f;">Keep this code safe: anyone with it can spend the balance.<br>Questions? Just reply to this email.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function gift_card_email_text(array $card, $forPurchaser)
{
    $amount = $card['currency'] . ' ' . number_format($card['initial_amount'], 2);
    $isGift = $card['send_to'] === 'someone';
    $from = $card['sender_name'] !== '' ? $card['sender_name'] : 'Someone special';
    if ($forPurchaser && $isGift) {
        $intro = 'Thank you for your purchase. We have emailed this ' . $amount . ' gift card to ' . $card['recipient_email'] . '.';
    } elseif ($forPurchaser || !$isGift) {
        $intro = 'Thank you for your purchase. Here is your ' . $amount . ' 1NRI gift card.';
    } else {
        $intro = $from . ' sent you a ' . $amount . ' 1NRI gift card.';
    }
    return $intro . "\r\n\r\n"
        . ($isGift && $card['message'] !== '' ? '"' . $card['message'] . '" - ' . $from . "\r\n\r\n" : '')
        . 'Gift card code: ' . $card['code'] . "\r\nAmount: " . $amount
        . "\r\nValid until: " . date('F j, Y', strtotime((string) $card['expires_at']))
        . "\r\n\r\nHow to use it: add pieces to your bag, go to checkout, enter the code in the Gift card box and press Apply."
        . "\r\nAny balance left stays on the card.\r\n\r\nShop: " . tracking_absolute_url('views/all_products.php') . "\r\n";
}

/**
 * Emails the card: to the recipient (a gift) and a receipt with the code to the buyer.
 * Returns true when the main email (recipient, or buyer for "myself") was sent.
 */
function gift_card_send_emails($connection, array $card)
{
    if ($card['status'] !== 'active' || !inri_mail_is_configured()) {
        return false;
    }
    $amount = $card['currency'] . ' ' . number_format($card['initial_amount'], 2);
    $sent = false;
    if ($card['send_to'] === 'someone') {
        $from = $card['sender_name'] !== '' ? $card['sender_name'] : 'Someone';
        $sent = inri_send_mail(
            $card['recipient_email'],
            $from . ' sent you a ' . $amount . ' 1NRI gift card',
            gift_card_email_html($card, false),
            gift_card_email_text($card, false)
        );
        if (strcasecmp($card['purchaser_email'], $card['recipient_email']) !== 0) {
            inri_send_mail(
                $card['purchaser_email'],
                'Your 1NRI gift card receipt (' . $amount . ')',
                gift_card_email_html($card, true),
                gift_card_email_text($card, true)
            );
        }
    } else {
        $sent = inri_send_mail(
            $card['recipient_email'],
            'Your ' . $amount . ' 1NRI gift card',
            gift_card_email_html($card, true),
            gift_card_email_text($card, true)
        );
    }
    if ($sent) {
        $id = (int) $card['gift_card_id'];
        $mark = $connection->prepare('UPDATE inri_gift_cards SET email_sent_at = NOW() WHERE gift_card_id = ?');
        $mark->bind_param('i', $id);
        $mark->execute();
        $mark->close();
    }
    return $sent;
}

function gift_card_callback_url()
{
    return preg_replace('~/actions/paystack_callback_action\.php\z~', '/actions/gift_card_callback_action.php', paystack_callback_url());
}
