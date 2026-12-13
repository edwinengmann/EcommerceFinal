<?php
require_once __DIR__ . '/../core/gift_card_helpers.php';

$back = app_url('views/gift_cards.php') . '#balance';
require_login(app_url('views/gift_cards.php'));
$result = static function ($text, $type) use ($back) {
    $_SESSION['gift_card_balance_result'] = ['text' => $text, 'type' => $type];
    redirect($back);
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect($back);
}
$token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
if (empty($_SESSION['gift_card_csrf_token']) || !hash_equals($_SESSION['gift_card_csrf_token'], $token)) {
    $result('Your session expired. Please try again.', 'error');
}
$lookupIp = security_client_ip();
if (!gift_card_lookup_allowed() || security_limit_reached('gift_lookup_ip', $lookupIp, 30, 900)) {
    $result('Too many attempts. Please wait 15 minutes and try again.', 'error');
}
$code = gift_card_normalise_code(isset($_POST['code']) && is_string($_POST['code']) ? $_POST['code'] : '');
if ($code === null) {
    gift_card_record_failed_lookup();
    security_limit_hit('gift_lookup_ip', $lookupIp);
    $result('Enter a gift card code like GC-XXXX-XXXX-XXXX.', 'error');
}
try {
    $connection = (new Database())->getConnection();
    $card = gift_card_ensure_schema($connection) ? gift_card_find_by_code($connection, $code) : null;
    $connection->close();
} catch (Throwable $exception) {
    error_log('INRI gift card balance check failed: ' . $exception->getMessage());
    $result('Balances cannot be checked right now. Please try again later.', 'error');
}
if ($card === null || in_array($card['status'], ['pending', 'failed'], true)) {
    gift_card_record_failed_lookup();
    security_limit_hit('gift_lookup_ip', $lookupIp);
    $result('That gift card code was not found. Check it and try again.', 'error');
}
$expiry = $card['expires_at'] ? ' Valid until ' . date('M j, Y', strtotime($card['expires_at'])) . '.' : '';
$label = gift_card_status_label($card);
if ($label === 'Active') {
    $result($code . ' has GHS ' . number_format($card['balance'], 2) . ' left to spend.' . $expiry, 'success');
}
$result($code . ': ' . $label . '. Balance GHS ' . number_format($card['balance'], 2) . '.' . $expiry, 'error');
