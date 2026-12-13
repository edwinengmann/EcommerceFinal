<?php
require_once __DIR__ . '/../core/google_auth_helpers.php';

$mode = google_auth_mode();
if ($mode === 'off') {
    $_SESSION['auth_message'] = 'Google sign-in is not switched on yet. Please sign in with your email and password for now.';
    $_SESSION['auth_message_type'] = 'error';
    redirect(auth_login_url());
}

if ($mode === 'redirect') {
    // Normal flow: Google's account chooser, then back to google_callback_action.php.
    $_SESSION['google_oauth'] = [
        'state' => bin2hex(random_bytes(24)),
        'nonce' => bin2hex(random_bytes(24)),
        'created_at' => time(),
    ];
    redirect(google_authorization_url($_SESSION['google_oauth']['state'], $_SESSION['google_oauth']['nonce']));
}

// Device flow: show a code to enter at google.com/device.
try {
    $device = google_device_start();
} catch (RuntimeException $exception) {
    error_log('INRI Google device sign-in could not start: ' . $exception->getMessage());
    $_SESSION['auth_message'] = 'Google sign-in is not available right now. Please sign in with your email and password.';
    $_SESSION['auth_message_type'] = 'error';
    redirect(auth_login_url());
}
$_SESSION['google_device'] = $device;
if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}
redirect(app_url('views/google_device.php'));
