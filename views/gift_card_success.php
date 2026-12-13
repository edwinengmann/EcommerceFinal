<?php
require_once __DIR__ . '/../core/core.php';
require_once __DIR__ . '/../core/gift_card_helpers.php';

// Members only: sign in, then come back to this exact page.
require_login($_SERVER['REQUEST_URI'] ?? null);

$pageTitle = 'Gift card ready — INRI';
$bodyClass = 'interior-page payment-result-page';
$reference = isset($_GET['reference']) && is_string($_GET['reference']) ? trim($_GET['reference']) : '';
$card = null;
// Only the buyer (signed in, same browser or same account) sees the code here.
if ($reference !== '' && strlen($reference) <= 191) {
    try {
        $connection = (new Database())->getConnection();
        if (gift_card_ensure_schema($connection)) {
            $found = gift_card_find_by_reference($connection, $reference);
            $ownsIt = $found !== null && (
                ($_SESSION['gift_card_last_reference'] ?? '') === $reference
                || (is_logged_in() && $found['purchaser_customer_id'] === (int) $_SESSION['customer_id'])
            );
            if ($ownsIt && $found['status'] === 'active') {
                $card = $found;
            }
        }
        $connection->close();
    } catch (Throwable $exception) {
        error_log('INRI gift card success page failed: ' . $exception->getMessage());
    }
}
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
include __DIR__ . '/layout/header.php';
?>
<main class="payment-result-main gift-card-success">
    <?php if ($card !== null): ?>
        <p class="eyebrow">PAYMENT CONFIRMED</p>
        <h1><?php echo $card['send_to'] === 'someone' ? 'YOUR GIFT IS ON ITS WAY' : 'YOUR GIFT CARD IS READY'; ?></h1>
        <div class="gift-card-result-visual">
            <?php
            $giftFlipAmount = $card['initial_amount'];
            $giftFlipCode = $card['code'];
            $giftFlipLive = false;
            include __DIR__ . '/layout/gift_card_flip.php';
            ?>
        </div>
        <p>Gift card code: <strong class="gift-card-code-text"><?php echo $escape($card['code']); ?></strong></p>
        <?php if ($card['send_to'] === 'someone'): ?>
            <p>We have emailed the gift card to <strong><?php echo $escape($card['recipient_name']); ?></strong> (<?php echo $escape($card['recipient_email']); ?>), and sent your receipt with the code to <?php echo $escape($card['purchaser_email']); ?>.</p>
        <?php else: ?>
            <p>We have emailed your gift card and code to <strong><?php echo $escape($card['purchaser_email']); ?></strong>. Use the code at checkout.</p>
        <?php endif; ?>
        <p>Valid until <strong><?php echo $escape(date('F j, Y', strtotime($card['expires_at']))); ?></strong>. Can't find the email? Check Spam or Promotions.</p>
        <a class="cart-checkout-button" href="<?php echo $escape(app_url('views/all_products.php')); ?>">START SHOPPING</a>
    <?php else: ?>
        <p class="eyebrow">GIFT CARD</p>
        <h1>WE COULD NOT SHOW THIS GIFT CARD</h1>
        <p>If you have just paid, check your email for the gift card code, or see "Your gift cards" on the gift card page.</p>
        <a class="cart-checkout-button" href="<?php echo $escape(app_url('views/gift_cards.php')); ?>">GIFT CARDS</a>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/layout/footer.php'; ?>
