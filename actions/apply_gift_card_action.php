<?php
require_once __DIR__ . '/../core/cart_helpers.php';
require_once __DIR__ . '/../core/currency_helpers.php';
require_once __DIR__ . '/../core/gift_card_helpers.php';

cart_require_login();
$checkoutUrl = app_url('views/checkout.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    cart_finish_action('Apply a gift card from checkout.', 'error', $checkoutUrl);
}
$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
$expectedToken = $_SESSION['cart_csrf_token'] ?? '';
if (!is_string($expectedToken) || $expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    cart_finish_action('Your session expired. Reload checkout and try again.', 'error', $checkoutUrl);
}

if (isset($_POST['intent']) && $_POST['intent'] === 'remove') {
    unset($_SESSION['checkout_gift_card']);
    cart_finish_action('Gift card removed.', 'success', $checkoutUrl, ['gift_card_code' => '', 'balance' => 0]);
}

if (!gift_card_lookup_allowed()) {
    cart_finish_action('Too many attempts. Please wait 15 minutes and try again.', 'error', $checkoutUrl);
}
$code = gift_card_normalise_code(isset($_POST['gift_card_code']) && is_string($_POST['gift_card_code']) ? $_POST['gift_card_code'] : '');
if ($code === null) {
    gift_card_record_failed_lookup();
    cart_finish_action('Enter a gift card code like GC-XXXX-XXXX-XXXX.', 'error', $checkoutUrl);
}

try {
    $connection = (new Database())->getConnection();
    if (!gift_card_ensure_schema($connection)) {
        throw new RuntimeException('Gift cards are not available.');
    }
    $card = gift_card_find_by_code($connection, $code);
    $connection->close();
} catch (Throwable $exception) {
    error_log('INRI gift card apply failed: ' . $exception->getMessage());
    cart_finish_action('Gift cards cannot be used right now. Please try again later.', 'error', $checkoutUrl);
}

$problem = gift_card_problem($card);
if ($problem !== null) {
    if ($card === null) {
        gift_card_record_failed_lookup();
    }
    unset($_SESSION['checkout_gift_card']);
    cart_finish_action($problem, 'error', $checkoutUrl);
}

$_SESSION['checkout_gift_card'] = $card['code'];
$currency = currency_current();
cart_finish_action(
    'Gift card applied. Balance available: ' . currency_format($card['balance'], $currency) . '.',
    'success',
    $checkoutUrl,
    [
        'gift_card_code' => $card['code'],
        'balance' => $card['balance'],
        'balance_display' => currency_format($card['balance'], $currency),
    ]
);
