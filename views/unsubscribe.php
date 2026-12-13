<?php
require_once __DIR__ . '/../core/newsletter_helpers.php';

$token = '';
if (isset($_GET['token']) && is_string($_GET['token'])) {
    $token = $_GET['token'];
} elseif (isset($_POST['token']) && is_string($_POST['token'])) {
    $token = $_POST['token'];
}
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
// Gmail's one-click "Unsubscribe" button posts List-Unsubscribe=One-Click.
$isOneClick = $isPost && isset($_POST['List-Unsubscribe']) && $_POST['List-Unsubscribe'] === 'One-Click';

$state = 'invalid';
$subscriber = null;
try {
    $connection = (new Database())->getConnection();
    if (newsletter_ensure_schema($connection)) {
        $subscriber = newsletter_find_by_token($connection, $token);
        if ($subscriber !== null) {
            if ($isPost && (isset($_POST['action']) ? $_POST['action'] === 'resubscribe' : false)) {
                newsletter_subscribe($connection, $subscriber['email'], null, 'resubscribe');
                newsletter_remember_subscribed($subscriber['email']);
                $state = 'resubscribed';
            } elseif ($isPost) {
                newsletter_unsubscribe_id($connection, $subscriber['subscriber_id']);
                if (!$isOneClick) {
                    newsletter_forget_subscribed();
                }
                $state = 'unsubscribed';
            } else {
                $state = $subscriber['status'] === 'subscribed' ? 'confirm' : 'unsubscribed';
            }
        }
    }
    $connection->close();
} catch (Throwable $exception) {
    error_log('INRI unsubscribe failed: ' . $exception->getMessage());
    $state = 'error';
}

if ($isOneClick) {
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code($state === 'unsubscribed' ? 200 : 400);
    echo $state === 'unsubscribed' ? 'Unsubscribed.' : 'Unsubscribe link not recognised.';
    exit;
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$maskedEmail = '';
if ($subscriber !== null) {
    $parts = explode('@', $subscriber['email'], 2);
    $maskedEmail = substr($parts[0], 0, 2) . str_repeat('•', max(1, strlen($parts[0]) - 2)) . '@' . ($parts[1] ?? '');
}

$pageTitle = 'Newsletter — INRI';
$bodyClass = 'interior-page';
include __DIR__ . '/layout/header.php';
?>
<main class="newsletter-manage">
    <p class="eyebrow">1NRI / NEWSLETTER</p>
    <?php if ($state === 'confirm'): ?>
        <h1>UNSUBSCRIBE?</h1>
        <p>Stop newsletter emails to <strong><?php echo $escape($maskedEmail); ?></strong>? You will still receive emails about your orders.</p>
        <form method="post" action="<?php echo $escape(app_url('views/unsubscribe.php')); ?>">
            <input type="hidden" name="token" value="<?php echo $escape($token); ?>">
            <button class="cart-checkout-button" type="submit">UNSUBSCRIBE</button>
        </form>
    <?php elseif ($state === 'unsubscribed'): ?>
        <h1>YOU'VE BEEN UNSUBSCRIBED</h1>
        <p><strong><?php echo $escape($maskedEmail); ?></strong> will no longer receive the 1NRI newsletter. Order emails are not affected.</p>
        <form method="post" action="<?php echo $escape(app_url('views/unsubscribe.php')); ?>">
            <input type="hidden" name="token" value="<?php echo $escape($token); ?>">
            <input type="hidden" name="action" value="resubscribe">
            <button class="newsletter-manage-link" type="submit">Changed your mind? Subscribe again</button>
        </form>
    <?php elseif ($state === 'resubscribed'): ?>
        <h1>WELCOME BACK</h1>
        <p><strong><?php echo $escape($maskedEmail); ?></strong> is subscribed to the 1NRI newsletter again.</p>
    <?php elseif ($state === 'error'): ?>
        <h1>SOMETHING WENT WRONG</h1>
        <p>We could not update your newsletter settings right now. Please try the link again later.</p>
    <?php else: ?>
        <h1>LINK NOT RECOGNISED</h1>
        <p>This unsubscribe link is incomplete or has expired. Use the link at the bottom of the latest newsletter email.</p>
    <?php endif; ?>
    <a class="newsletter-manage-home" href="<?php echo $escape(app_url('index.php')); ?>">← BACK TO 1NRI</a>
</main>
<?php include __DIR__ . '/layout/footer.php'; ?>
