<?php
require_once __DIR__ . '/../core/newsletter_helpers.php';

$returnUrl = app_url('index.php') . '#newsletter';
$finish = static function ($message, $type, $keepEmail = '') use ($returnUrl) {
    $_SESSION['newsletter_message'] = $message;
    $_SESSION['newsletter_message_type'] = $type;
    $_SESSION['newsletter_email'] = $keepEmail;
    redirect($returnUrl);
};

// Members only: visitors must sign in before they can subscribe.
// (The "Sign in to subscribe" button on the home page links here too.)
if (!is_logged_in()) {
    require_login(app_url('index.php'));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect($returnUrl);
}

$email = isset($_POST['newsletter_email']) && is_string($_POST['newsletter_email']) ? trim($_POST['newsletter_email']) : '';
$token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
if (empty($_SESSION['newsletter_csrf_token']) || !hash_equals($_SESSION['newsletter_csrf_token'], $token)) {
    $finish('Your session expired. Please try again.', 'error', substr($email, 0, 191));
}

// Hidden field that people never see; bots that fill it are ignored quietly.
if (isset($_POST['website']) && is_string($_POST['website']) && trim($_POST['website']) !== '') {
    $finish("You're subscribed!", 'success');
}

// At most 5 sign-up attempts per visitor every 10 minutes.
$now = time();
$attempts = array_values(array_filter(
    isset($_SESSION['newsletter_attempts']) && is_array($_SESSION['newsletter_attempts']) ? $_SESSION['newsletter_attempts'] : [],
    static function ($time) use ($now) {
        return is_int($time) && $time > $now - 600;
    }
));
if (count($attempts) >= 5) {
    $finish('Too many attempts. Please wait a few minutes and try again.', 'error', substr($email, 0, 191));
}
$attempts[] = $now;
$_SESSION['newsletter_attempts'] = $attempts;

if (newsletter_normalise_email($email) === null) {
    $finish('Please enter a valid email address.', 'error', substr($email, 0, 191));
}

try {
    $connection = (new Database())->getConnection();
    if (!newsletter_ensure_schema($connection)) {
        throw new RuntimeException('Newsletter tables are not available.');
    }
    // Each new sign-up sends a welcome email from the shop's Gmail. Cap it per
    // visitor address so nobody can use the form to spam lots of inboxes.
    $subscribeIp = security_client_ip();
    if (security_limit_reached('newsletter_ip', $subscribeIp, 10, 3600, $connection)) {
        $finish('Too many sign-ups from your connection. Please try again in an hour.', 'error', substr($email, 0, 191));
    }
    $customerId = is_logged_in() ? (int) $_SESSION['customer_id'] : null;
    $result = newsletter_subscribe($connection, $email, $customerId, 'homepage');

    if ($result !== 'existing') {
        security_limit_hit('newsletter_ip', $subscribeIp, $connection);
        // Welcome email with an unsubscribe link (a failure here does not undo the sign-up).
        $find = $connection->prepare('SELECT unsubscribe_token FROM inri_newsletter_subscribers WHERE email = ? LIMIT 1');
        $normalised = newsletter_normalise_email($email);
        $find->bind_param('s', $normalised);
        $find->execute();
        $find->bind_result($unsubscribeToken);
        if ($find->fetch()) {
            $find->close();
            try {
                newsletter_send_welcome($normalised, $unsubscribeToken);
            } catch (Throwable $mailException) {
                error_log('INRI newsletter welcome email failed: ' . $mailException->getMessage());
            }
        } else {
            $find->close();
        }
    }
    $connection->close();
    newsletter_remember_subscribed(newsletter_normalise_email($email));
    // Same message for new and existing subscribers, so nobody can check who is subscribed.
    $finish("You're subscribed! You'll be the first to hear about new collections, pop-ups and offers.", 'success');
} catch (InvalidArgumentException $exception) {
    $finish($exception->getMessage(), 'error', substr($email, 0, 191));
} catch (Throwable $exception) {
    error_log('INRI newsletter sign-up failed: ' . $exception->getMessage());
    $finish('We could not add you right now. Please try again later.', 'error', substr($email, 0, 191));
}
