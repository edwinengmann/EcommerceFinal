<?php
require_once __DIR__ . '/../core/core.php';
require_once __DIR__ . '/../core/gift_card_helpers.php';

if (isset($_GET['signin']) && !is_logged_in()) {
    // Sign in, then come straight back here to buy.
    require_login(app_url('views/gift_cards.php'));
}

$pageTitle = 'Gift cards — INRI';
$bodyClass = 'interior-page gift-card-page';
if (empty($_SESSION['gift_card_csrf_token'])) {
    $_SESSION['gift_card_csrf_token'] = bin2hex(random_bytes(32));
}
$message = $_SESSION['gift_card_message'] ?? '';
$messageType = $_SESSION['gift_card_message_type'] ?? 'error';
$form = isset($_SESSION['gift_card_form']) && is_array($_SESSION['gift_card_form']) ? $_SESSION['gift_card_form'] : [];
$balanceResult = $_SESSION['gift_card_balance_result'] ?? null;
unset($_SESSION['gift_card_message'], $_SESSION['gift_card_message_type'], $_SESSION['gift_card_form'], $_SESSION['gift_card_balance_result']);

$myCards = [];
if (is_logged_in()) {
    try {
        $connection = (new Database())->getConnection();
        if (gift_card_ensure_schema($connection)) {
            $customerId = (int) $_SESSION['customer_id'];
            $email = strtolower(trim((string) ($_SESSION['email'] ?? '')));
            $statement = $connection->prepare(
                'SELECT ' . GIFT_CARD_COLUMNS . " FROM inri_gift_cards
                WHERE status IN ('active', 'disabled') AND (purchaser_customer_id = ? OR LOWER(recipient_email) = ?)
                ORDER BY paid_at DESC, gift_card_id DESC LIMIT 30"
            );
            $statement->bind_param('is', $customerId, $email);
            $myCards = gift_card_fetch_rows($statement);
        }
        $connection->close();
    } catch (Throwable $exception) {
        error_log('INRI gift card page failed: ' . $exception->getMessage());
    }
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$value = static function ($name, $default = '') use ($form) {
    return isset($form[$name]) && is_string($form[$name]) ? $form[$name] : $default;
};
$selectedAmount = $value('amount', '500');
$sendTo = $value('send_to', 'self');
$defaultName = trim((string) ($_SESSION['first_name'] ?? '') . ' ' . (string) ($_SESSION['last_name'] ?? ''));
$token = $_SESSION['gift_card_csrf_token'];

include __DIR__ . '/layout/header.php';
?>
<main class="gift-card-main">
    <div class="gift-card-layout">
        <?php $giftFlipAmount = (float) ($selectedAmount === 'custom' ? $value('custom_amount', '0') : $selectedAmount); ?>
        <section class="gift-card-visual gift-card-visual--<?php echo $escape(gift_card_theme_name($giftFlipAmount)); ?>" aria-label="Gift card preview" data-gift-card-visual>
            <?php
            $giftFlipCode = null;
            $giftFlipLive = true;
            include __DIR__ . '/layout/gift_card_flip.php';
            ?>
        </section>

        <section class="gift-card-details">
            <p class="eyebrow">1NRI / GIFT CARDS</p>
            <h1>GIFT CARD</h1>
            <p class="gift-card-intro">Give them the choice. 1NRI gift cards are delivered by email with a code they can use on anything in the store, valid for <?php echo GIFT_CARD_VALID_MONTHS; ?> months.</p>

            <?php if ($message !== ''): ?>
                <p class="cart-feedback cart-feedback--<?php echo $escape($messageType); ?>" role="status"><?php echo $escape($message); ?></p>
            <?php endif; ?>

            <form class="gift-card-form" method="post" action="<?php echo $escape(app_url('actions/gift_card_purchase_action.php')); ?>" data-gift-card-buy-form>
                <input type="hidden" name="csrf_token" value="<?php echo $escape($token); ?>">

                <fieldset class="gift-card-amounts">
                    <legend>CHOOSE AN AMOUNT</legend>
                    <div class="gift-card-amount-list">
                        <?php foreach (gift_card_amount_options() as $option): ?>
                            <label class="gift-card-amount">
                                <input type="radio" name="amount" value="<?php echo (int) $option; ?>" data-amount="<?php echo (int) $option; ?>" <?php echo $selectedAmount === (string) $option ? 'checked' : ''; ?> required>
                                <span>GHS <?php echo number_format($option); ?></span>
                            </label>
                        <?php endforeach; ?>
                        <label class="gift-card-amount">
                            <input type="radio" name="amount" value="custom" <?php echo $selectedAmount === 'custom' ? 'checked' : ''; ?> data-gift-card-custom-toggle>
                            <span>OTHER</span>
                        </label>
                    </div>
                    <label class="gift-card-field gift-card-custom" data-gift-card-custom <?php echo $selectedAmount === 'custom' ? '' : 'hidden'; ?>>
                        <span>AMOUNT (GHS <?php echo GIFT_CARD_MIN; ?> – <?php echo number_format(GIFT_CARD_MAX); ?>)</span>
                        <input name="custom_amount" type="number" min="<?php echo GIFT_CARD_MIN; ?>" max="<?php echo GIFT_CARD_MAX; ?>" step="1" inputmode="numeric" value="<?php echo $escape($value('custom_amount')); ?>" placeholder="e.g. 750">
                    </label>
                </fieldset>

                <fieldset class="gift-card-recipient-choice">
                    <legend>WHO IS IT FOR?</legend>
                    <label class="gift-card-choice">
                        <input type="radio" name="send_to" value="self" <?php echo $sendTo === 'self' ? 'checked' : ''; ?> data-gift-card-send-to>
                        <span>FOR ME</span>
                    </label>
                    <label class="gift-card-choice">
                        <input type="radio" name="send_to" value="someone" <?php echo $sendTo === 'someone' ? 'checked' : ''; ?> data-gift-card-send-to>
                        <span>FOR SOMEONE ELSE</span>
                    </label>
                </fieldset>

                <div class="gift-card-recipient" data-gift-card-recipient <?php echo $sendTo === 'someone' ? '' : 'hidden'; ?>>
                    <div class="gift-card-row">
                        <label class="gift-card-field">
                            <span>RECIPIENT'S NAME</span>
                            <input name="recipient_name" type="text" maxlength="100" value="<?php echo $escape($value('recipient_name')); ?>" autocomplete="off">
                        </label>
                        <label class="gift-card-field">
                            <span>RECIPIENT'S EMAIL</span>
                            <input name="recipient_email" type="email" maxlength="191" value="<?php echo $escape($value('recipient_email')); ?>" autocomplete="off">
                        </label>
                    </div>
                    <label class="gift-card-field">
                        <span>FROM (YOUR NAME)</span>
                        <input name="sender_name" type="text" maxlength="100" value="<?php echo $escape($value('sender_name', $defaultName)); ?>">
                    </label>
                    <label class="gift-card-field">
                        <span>PERSONAL MESSAGE (OPTIONAL)</span>
                        <textarea name="message" rows="3" maxlength="300" placeholder="Happy birthday! Treat yourself."><?php echo $escape($value('message')); ?></textarea>
                    </label>
                </div>

                <?php if (is_logged_in()): ?>
                    <label class="gift-card-field">
                        <span>YOUR EMAIL (FOR THE RECEIPT)</span>
                        <input name="purchaser_email" type="email" maxlength="191" required value="<?php echo $escape($value('purchaser_email', (string) ($_SESSION['email'] ?? ''))); ?>">
                    </label>
                    <button class="cart-checkout-button gift-card-buy" type="submit">BUY WITH PAYSTACK</button>
                <?php else: ?>
                    <a class="cart-checkout-button gift-card-buy" href="<?php echo $escape(app_url('views/gift_cards.php?signin=1')); ?>">SIGN IN TO BUY A GIFT CARD</a>
                <?php endif; ?>
            </form>

            <details class="gift-card-info" open>
                <summary>HOW GIFT CARDS WORK</summary>
                <ul>
                    <li>The gift card is emailed straight after payment with a unique code.</li>
                    <li>Use the code at checkout in the <strong>Gift card</strong> box. If the order costs more, pay the rest with Paystack.</li>
                    <li>Any unused balance stays on the card for next time.</li>
                    <li>Valid for <?php echo GIFT_CARD_VALID_MONTHS; ?> months from purchase. Gift cards cannot be exchanged for cash.</li>
                </ul>
            </details>
        </section>
    </div>

    <section class="gift-card-balance" id="balance">
        <h2>CHECK A GIFT CARD BALANCE</h2>
        <form method="post" action="<?php echo $escape(app_url('actions/gift_card_balance_action.php')); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $escape($token); ?>">
            <label class="visually-hidden" for="gift-balance-code">Gift card code</label>
            <input id="gift-balance-code" name="code" type="text" maxlength="30" placeholder="GC-XXXX-XXXX-XXXX" autocomplete="off" required>
            <button type="submit">CHECK</button>
        </form>
        <?php if (is_array($balanceResult)): ?>
            <p class="gift-card-balance-result gift-card-balance-result--<?php echo $escape($balanceResult['type']); ?>" role="status"><?php echo $escape($balanceResult['text']); ?></p>
        <?php endif; ?>
    </section>

    <?php if (count($myCards) > 0): ?>
        <section class="gift-card-mine">
            <h2>YOUR GIFT CARDS</h2>
            <div class="admin-table-wrap">
                <table class="admin-data-table">
                    <thead><tr><th scope="col">CODE</th><th scope="col">VALUE</th><th scope="col">BALANCE</th><th scope="col">STATUS</th><th scope="col">VALID UNTIL</th></tr></thead>
                    <tbody>
                        <?php foreach ($myCards as $card): ?>
                            <?php $isRecipient = strcasecmp((string) $card['recipient_email'], (string) ($_SESSION['email'] ?? '')) === 0; ?>
                            <tr>
                                <td>
                                    <code><?php echo $escape($card['code']); ?></code>
                                    <?php if (!$isRecipient && $card['send_to'] === 'someone'): ?>
                                        <small>Sent to <?php echo $escape($card['recipient_name'] !== '' ? $card['recipient_name'] : $card['recipient_email']); ?></small>
                                    <?php elseif ($isRecipient && $card['send_to'] === 'someone'): ?>
                                        <small>From <?php echo $escape($card['sender_name'] !== '' ? $card['sender_name'] : $card['purchaser_name']); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>GHS <?php echo number_format($card['initial_amount'], 2); ?></td>
                                <td><strong>GHS <?php echo number_format($card['balance'], 2); ?></strong></td>
                                <td><?php echo $escape(gift_card_status_label($card)); ?></td>
                                <td><?php echo $card['expires_at'] ? $escape(date('M j, Y', strtotime($card['expires_at']))) : '—'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/layout/footer.php'; ?>
