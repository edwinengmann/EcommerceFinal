<?php
require_once __DIR__ . '/core/core.php';
require_once __DIR__ . '/core/newsletter_helpers.php';

$pageTitle = 'INRI — Contemporary fashion';
$bodyClass = 'home-page';
$newsletterMessage = $_SESSION['newsletter_message'] ?? '';
$newsletterStatus = $_SESSION['newsletter_message_type'] ?? '';
$newsletterEmail = $_SESSION['newsletter_email'] ?? '';
unset($_SESSION['newsletter_message'], $_SESSION['newsletter_message_type'], $_SESSION['newsletter_email']);
if (empty($_SESSION['newsletter_csrf_token'])) {
    $_SESSION['newsletter_csrf_token'] = bin2hex(random_bytes(32));
}
if ($newsletterEmail === '' && is_logged_in() && isset($_SESSION['email'])) {
    $newsletterEmail = (string) $_SESSION['email'];
}
$newsletterSubscribed = false;
try {
    $newsletterConnection = (new Database())->getConnection();
    $newsletterSubscribed = newsletter_ensure_schema($newsletterConnection)
        ? newsletter_visitor_is_subscribed($newsletterConnection)
        : newsletter_visitor_is_subscribed();
    $newsletterConnection->close();
} catch (Throwable $exception) {
    error_log('INRI newsletter status check failed: ' . $exception->getMessage());
    $newsletterSubscribed = newsletter_visitor_is_subscribed();
}

include __DIR__ . '/views/layout/header.php';
?>

<main>
    <section class="hero" aria-label="INRI fashion campaign">
        <img
            class="hero-image"
            src="<?php echo htmlspecialchars(app_url('images/inri-campaign.jpg'), ENT_QUOTES, 'UTF-8'); ?>"
            alt="INRI campaign portrait in a black top and ivory trousers"
            fetchpriority="high"
        >
        <div class="hero-shade" aria-hidden="true"></div>
        <a class="hero-shop-link" href="<?php echo htmlspecialchars(app_url(is_logged_in() ? 'views/all_products.php' : 'views/login.php'), ENT_QUOTES, 'UTF-8'); ?>">
            SHOP
        </a>
    </section>

    <section class="newsletter" id="newsletter" aria-labelledby="newsletter-title">
        <div class="newsletter-content">
            <p class="eyebrow">STAY IN THE KNOW</p>
            <h1 id="newsletter-title">JOIN OUR NEWSLETTER</h1>
            <p class="newsletter-copy">Be first to discover new collections, exclusive updates and offers.</p>
            <?php if ($newsletterSubscribed): ?>
                <div class="newsletter-subscribed" role="status">
                    <span class="newsletter-subscribed-mark" aria-hidden="true">✓</span>
                    <strong>YOU'RE SUBSCRIBED</strong>
                    <p>You'll be the first to hear about new collections, pop-ups and offers.</p>
                </div>
            <?php elseif (!is_logged_in()): ?>
                <a class="newsletter-signin" href="<?php echo htmlspecialchars(app_url('actions/newsletter_subscribe_action.php'), ENT_QUOTES, 'UTF-8'); ?>">SIGN IN TO SUBSCRIBE</a>
                <p class="newsletter-consent">You need an INRI account to join the newsletter.</p>
            <?php else: ?>
                <form class="newsletter-form" method="post" action="<?php echo htmlspecialchars(app_url('actions/newsletter_subscribe_action.php'), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['newsletter_csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="visually-hidden" aria-hidden="true">
                        <label for="newsletter-website">Leave this empty</label>
                        <input id="newsletter-website" name="website" type="text" tabindex="-1" autocomplete="off">
                    </div>
                    <label class="visually-hidden" for="newsletter-email">Email address</label>
                    <input
                        id="newsletter-email"
                        name="newsletter_email"
                        type="email"
                        autocomplete="email"
                        placeholder="EMAIL ADDRESS"
                        maxlength="191"
                        value="<?php echo htmlspecialchars($newsletterEmail, ENT_QUOTES, 'UTF-8'); ?>"
                        required
                    >
                    <button type="submit">SUBSCRIBE</button>
                </form>
                <p class="newsletter-consent">By subscribing you agree to receive emails from 1NRI Worldwide. You can unsubscribe at any time.</p>
            <?php endif; ?>
            <?php if ($newsletterMessage !== '' && !($newsletterSubscribed && $newsletterStatus === 'success')): ?>
                <p class="form-message form-message--<?php echo htmlspecialchars($newsletterStatus, ENT_QUOTES, 'UTF-8'); ?>" role="status">
                    <?php echo htmlspecialchars($newsletterMessage, ENT_QUOTES, 'UTF-8'); ?>
                </p>
            <?php endif; ?>
        </div>
    </section>
</main>

<?php include __DIR__ . '/views/layout/footer.php'; ?>
