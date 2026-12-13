<?php
require_once __DIR__ . '/../core/google_auth_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function google_poll_respond(array $response)
{
    echo json_encode($response);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    google_poll_respond(['status' => 'error', 'message' => 'Use POST.']);
}
$token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
if (empty($_SESSION['auth_csrf_token']) || !hash_equals($_SESSION['auth_csrf_token'], $token)) {
    google_poll_respond(['status' => 'error', 'message' => 'Your session expired. Please start again.']);
}
$device = isset($_SESSION['google_device']) && is_array($_SESSION['google_device']) ? $_SESSION['google_device'] : null;
if ($device === null || google_auth_mode() !== 'device') {
    google_poll_respond(['status' => 'error', 'message' => 'This Google sign-in has ended. Please start again.']);
}
if (time() > (int) $device['expires_at']) {
    unset($_SESSION['google_device']);
    google_poll_respond(['status' => 'error', 'message' => 'The code expired. Please start again.']);
}
// Never ask Google faster than it allows, even if the page asks too often.
$now = time();
if (isset($device['last_poll']) && $now - (int) $device['last_poll'] < (int) $device['interval']) {
    google_poll_respond(['status' => 'pending', 'interval' => (int) $device['interval']]);
}
$_SESSION['google_device']['last_poll'] = $now;

try {
    $result = google_device_poll($device['device_code']);
} catch (RuntimeException $exception) {
    error_log('INRI Google device sign-in failed: ' . $exception->getMessage());
    unset($_SESSION['google_device']);
    google_poll_respond(['status' => 'error', 'message' => 'Google sign-in did not complete. Please try again.']);
}

if ($result['status'] === 'pending' || $result['status'] === 'slow_down') {
    if ($result['status'] === 'slow_down') {
        $_SESSION['google_device']['interval'] = (int) $device['interval'] + 5;
    }
    google_poll_respond(['status' => 'pending', 'interval' => (int) $_SESSION['google_device']['interval']]);
}
unset($_SESSION['google_device']);
if ($result['status'] === 'denied') {
    google_poll_respond(['status' => 'error', 'message' => 'Google sign-in was cancelled.']);
}
if ($result['status'] === 'expired') {
    google_poll_respond(['status' => 'error', 'message' => 'The code expired. Please start again.']);
}

try {
    $signIn = google_complete_sign_in($result['user']);
} catch (mysqli_sql_exception $exception) {
    error_log('INRI Google sign-in database step failed: ' . $exception->getMessage());
    google_poll_respond(['status' => 'error', 'message' => 'Sign-in is temporarily unavailable. Please try again later.']);
}
if (!$signIn['ok']) {
    google_poll_respond(['status' => 'error', 'message' => $signIn['message']]);
}
google_poll_respond(['status' => 'done', 'redirect' => $signIn['redirect']]);
