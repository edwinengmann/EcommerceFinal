<?php
require_once __DIR__ . '/../core/core.php';
require_once __DIR__ . '/../core/tracking_helpers.php';
require_once __DIR__ . '/../core/gift_card_helpers.php';

// Members only: sign in, then come back to this exact page.
require_login($_SERVER['REQUEST_URI'] ?? null);

$pageTitle = 'Payment successful — INRI';
$bodyClass = 'interior-page payment-result-page';
$referenceInput = $_GET['reference'] ?? '';
$reference = is_string($referenceInput) ? trim($referenceInput) : '';
$orderNumber = '';
$paidAmount = null;
$orderCustomerId = null;
$paymentConfirmed = false;
$trackingNumber = '';
$orderEmail = '';
$giftCardPaid = 0.00;

if ($reference !== '' && strlen($reference) <= 191) {
    try {
        $connection = (new Database())->getConnection();
        $statement = $connection->prepare(
            "SELECT o.order_id, o.order_number, o.customer_email, p.amount, o.customer_id
            FROM inri_payment p
            INNER JOIN inri_orders o ON o.order_id = p.order_id
            WHERE p.transaction_reference = ?
                AND p.payment_status = 'successful'
                AND o.payment_status = 'paid'
            LIMIT 1"
        );
        $statement->bind_param('s', $reference);
        $statement->execute();
        $statement->bind_result($paidOrderId, $orderNumber, $orderEmail, $paidAmount, $orderCustomerId);
        $paymentConfirmed = $statement->fetch();
        $statement->close();
        if ($paymentConfirmed && tracking_orders_have_gift_columns($connection)) {
            $giftLookup = $connection->prepare('SELECT gift_card_amount FROM inri_orders WHERE order_id = ?');
            $paidOrderIdValue = (int) $paidOrderId;
            $giftLookup->bind_param('i', $paidOrderIdValue);
            $giftLookup->execute();
            $giftLookup->bind_result($giftCardPaidValue);
            if ($giftLookup->fetch()) {
                $giftCardPaid = (float) $giftCardPaidValue;
            }
            $giftLookup->close();
        }
        if ($paymentConfirmed && tracking_ensure_schema($connection)) {
            $trackingNumber = (string) tracking_backfill_paid_order($connection, (int) $paidOrderId);
        }
        $connection->close();
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI payment success page lookup failed: ' . $exception->getMessage());
    }
}

$canTrackOrder = $paymentConfirmed
    && is_logged_in()
    && $orderCustomerId !== null
    && (int) $orderCustomerId === (int) $_SESSION['customer_id'];
$trackOrderUrl = $canTrackOrder
    ? app_url('views/track.php?order=' . rawurlencode($orderNumber))
    : '';
$showTrackingPrompt = $canTrackOrder
    && ($_SESSION['payment_track_prompt_reference'] ?? '') !== $reference;
if ($showTrackingPrompt) {
    $_SESSION['payment_track_prompt_reference'] = $reference;
}
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
include __DIR__ . '/layout/header.php';
?>

<main class="payment-result-main">
    <?php if ($paymentConfirmed): ?>
        <p class="eyebrow">PAYMENT CONFIRMED</p>
        <h1>THANK YOU FOR YOUR ORDER</h1>
        <p>Your payment was successful. Your order number is <strong><?php echo $escape($orderNumber); ?></strong>.</p>
        <?php if ($giftCardPaid > 0): ?>
            <p>Paid with gift card: <strong>GHS <?php echo number_format($giftCardPaid, 2); ?></strong><?php if ((float) $paidAmount > 0): ?> · Paid with Paystack: <strong>GHS <?php echo number_format((float) $paidAmount, 2); ?></strong><?php endif; ?>.</p>
        <?php else: ?>
            <p>Amount paid: <strong>GHS <?php echo number_format((float) $paidAmount, 2); ?></strong>.</p>
        <?php endif; ?>
        <?php if ($trackingNumber !== ''): ?>
            <p>Your tracking number is <strong><?php echo $escape($trackingNumber); ?></strong>. We have also emailed your order details to you from 1nriglobal@gmail.com. If you can't find it, check your Spam or Promotions folder and mark it as "Not spam".</p>
        <?php endif; ?>
        <?php if ($canTrackOrder): ?>
            <a class="cart-checkout-button" href="<?php echo $escape($trackOrderUrl); ?>">TRACK THIS ORDER</a>
        <?php else: ?>
            <a class="cart-checkout-button" href="<?php echo $escape(app_url('views/all_products.php')); ?>">CONTINUE SHOPPING</a>
        <?php endif; ?>
    <?php else: ?>
        <p class="eyebrow">PAYMENT NOT CONFIRMED</p>
        <h1>WE COULD NOT CONFIRM THIS PAYMENT</h1>
        <p>Please contact us before trying to pay again.</p>
        <a class="cart-checkout-button" href="<?php echo $escape(app_url('views/cart.php')); ?>">RETURN TO YOUR BAG</a>
    <?php endif; ?>
</main>

<?php if ($showTrackingPrompt): ?>
    <dialog class="payment-track-dialog" aria-labelledby="payment-track-title" data-payment-track-dialog>
        <div class="payment-track-dialog-content">
            <p class="eyebrow">PAYMENT CONFIRMED</p>
            <h2 id="payment-track-title">TRACK YOUR ORDER</h2>
            <p>Your payment is confirmed. You can follow your order status from your account.</p>
            <a class="cart-checkout-button" href="<?php echo $escape($trackOrderUrl); ?>">TRACK THIS ORDER</a>
            <button class="payment-track-dialog-close" type="button" data-payment-track-close>CONTINUE</button>
        </div>
    </dialog>
<?php endif; ?>

<?php include __DIR__ . '/layout/footer.php'; ?>
