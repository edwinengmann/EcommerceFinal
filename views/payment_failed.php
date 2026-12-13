<?php
require_once __DIR__ . '/../core/core.php';

// Members only: sign in, then come back to this exact page.
require_login($_SERVER['REQUEST_URI'] ?? null);

$pageTitle = 'Payment status — INRI';
$bodyClass = 'interior-page payment-result-page';
$message = $_SESSION['payment_failure'] ?? '';
unset($_SESSION['payment_failure']);
$referenceInput = $_GET['reference'] ?? '';
$reference = is_string($referenceInput) && preg_match('/\A[A-Za-z0-9._-]{1,191}\z/', $referenceInput)
    ? $referenceInput
    : '';
if (!is_string($message) || $message === '') {
    $message = 'Your payment has not been confirmed. You can return to checkout and try again.';
}
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
include __DIR__ . '/layout/header.php';
?>

<main class="payment-result-main">
    <p class="eyebrow">PAYMENT STATUS</p>
    <h1>PAYMENT NOT COMPLETED</h1>
    <p role="status"><?php echo $escape($message); ?></p>
    <?php if ($reference !== ''): ?>
        <a class="cart-secondary-link" href="<?php echo $escape(app_url('actions/paystack_callback_action.php?reference=' . rawurlencode($reference))); ?>">RETRY PAYMENT STATUS CHECK</a>
    <?php endif; ?>
    <a class="cart-checkout-button" href="<?php echo $escape(app_url('views/checkout.php')); ?>">RETURN TO CHECKOUT</a>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
