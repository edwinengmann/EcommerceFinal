<?php
require_once __DIR__ . '/../core/google_auth_helpers.php';

function google_login_fail($message)
{
    $_SESSION['auth_message'] = $message;
    $_SESSION['auth_message_type'] = 'error';
    redirect(auth_login_url());
}

// The state value proves this reply belongs to a sign-in started in this browser.
$pending = isset($_SESSION['google_oauth']) && is_array($_SESSION['google_oauth']) ? $_SESSION['google_oauth'] : null;
unset($_SESSION['google_oauth']);
$state = isset($_GET['state']) && is_string($_GET['state']) ? $_GET['state'] : '';
if (
    $pending === null
    || !is_string($pending['state'] ?? null)
    || $state === ''
    || !hash_equals($pending['state'], $state)
    || time() - (int) ($pending['created_at'] ?? 0) > 600
) {
    google_login_fail('That Google sign-in has expired. Please try again.');
}
if (isset($_GET['error'])) {
    google_login_fail($_GET['error'] === 'access_denied' ? 'Google sign-in was cancelled.' : 'Google sign-in did not complete. Please try again.');
}
$code = isset($_GET['code']) && is_string($_GET['code']) ? $_GET['code'] : '';
if ($code === '' || strlen($code) > 2048 || google_auth_mode() !== 'redirect') {
    google_login_fail('Google sign-in did not complete. Please try again.');
}

try {
    $googleUser = google_fetch_user($code, (string) $pending['nonce']);
} catch (RuntimeException $exception) {
    error_log('INRI Google sign-in failed: ' . $exception->getMessage());
    google_login_fail('Google sign-in did not complete. Please try again, or use your email and password.');
}

try {
    $result = google_complete_sign_in($googleUser);
} catch (mysqli_sql_exception $exception) {
    error_log('INRI Google sign-in database step failed: ' . $exception->getMessage());
    google_login_fail('Sign-in is temporarily unavailable. Please try again later.');
}
if (!$result['ok']) {
    google_login_fail($result['message']);
}
redirect($result['redirect']);
