<?php
/*
 * Sends the next small batch of a newsletter campaign. Called repeatedly by
 * the admin newsletter page while it is open; answers in JSON.
 */
require_once __DIR__ . '/../core/newsletter_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$reply = static function (array $data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

if (!is_admin()) {
    $reply(['ok' => false, 'message' => 'Please sign in as an admin again.'], 403);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $reply(['ok' => false, 'message' => 'Use the Send button on the newsletter page.'], 405);
}
$token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
if (empty($_SESSION['auth_csrf_token']) || !hash_equals($_SESSION['auth_csrf_token'], $token)) {
    $reply(['ok' => false, 'message' => 'Your session expired. Reload the page.'], 403);
}
// Let the session go so the rest of the site stays usable while emails send.
session_write_close();
@set_time_limit(120);

$campaignId = isset($_POST['campaign_id']) ? (int) $_POST['campaign_id'] : 0;
try {
    $connection = (new Database())->getConnection();
    if (!newsletter_ensure_schema($connection)) {
        throw new RuntimeException('Newsletter tables are not available.');
    }
    $result = newsletter_send_batch($connection, $campaignId);
    $connection->close();
    $reply(['ok' => true] + $result);
} catch (InvalidArgumentException $exception) {
    $reply(['ok' => false, 'message' => $exception->getMessage()], 400);
} catch (Throwable $exception) {
    error_log('INRI newsletter batch failed: ' . $exception->getMessage());
    $reply(['ok' => false, 'message' => 'Sending paused because of an error. Press Continue sending to try again.'], 500);
}
