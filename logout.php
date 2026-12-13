<?php
require_once __DIR__ . '/core/core.php';

// Set when a browser tab that was not signed into (for example a "Track your order"
// link opened from an email) had to sign in again: after signing in, the customer
// goes straight back to that page instead of the shop.
$returnTo = isset($_GET['return']) && is_string($_GET['return'])
    ? auth_safe_local_return_url($_GET['return'])
    : null;

if ($returnTo !== null) {
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['auth_message'] = 'Please sign in to continue.';
    $_SESSION['auth_message_type'] = 'error';
    require_login($returnTo);
}

$_SESSION = [];
session_destroy();
redirect(app_url('index.php'));
