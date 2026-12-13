<?php
/*
 * Flippable gift card (front and back) with turn buttons.
 * Set before including:
 *   $giftFlipAmount  float        amount shown on the card
 *   $giftFlipCode    string|null  real code for the back; null shows dots
 *   $giftFlipLive    bool         true on the buy page (amount and colour follow the form)
 */
$giftFlipEscape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$giftFlipAmount = (float) ($giftFlipAmount ?? 0);
$giftFlipCode = isset($giftFlipCode) && is_string($giftFlipCode) && $giftFlipCode !== '' ? $giftFlipCode : null;
$giftFlipLive = !empty($giftFlipLive);
$giftFlipTheme = gift_card_theme_name($giftFlipAmount);
$giftFlipAmountText = 'GHS ' . number_format($giftFlipAmount, 2);
$giftFlipLogo = app_url('images/inri-logo-white.png');
?>
<div class="gift-card-flip" data-gift-card-flip<?php echo $giftFlipLive ? ' data-gift-card-themes="' . $giftFlipEscape(gift_card_theme_steps_json()) . '"' : ''; ?>>
    <div class="gift-card-flip-inner" data-gift-card-flip-inner>
        <div class="gift-card-art gift-card-face gift-card-face--front gift-card-art--<?php echo $giftFlipEscape($giftFlipTheme); ?>" data-gift-card-art data-gift-card-face="front">
            <img class="gift-card-art-logo" src="<?php echo $giftFlipEscape($giftFlipLogo); ?>" alt="1NRI">
            <span class="gift-card-art-label">GIFT CARD</span>
            <strong class="gift-card-art-amount"<?php echo $giftFlipLive ? ' data-gift-card-preview' : ''; ?>><?php echo $giftFlipEscape($giftFlipAmountText); ?></strong>
        </div>
        <div class="gift-card-art gift-card-face gift-card-face--back gift-card-art--<?php echo $giftFlipEscape($giftFlipTheme); ?>" data-gift-card-art data-gift-card-face="back" aria-hidden="true">
            <img class="gift-card-back-logo" src="<?php echo $giftFlipEscape($giftFlipLogo); ?>" alt="">
            <span class="gift-card-back-stripe"></span>
            <div class="gift-card-back-bottom">
                <span class="gift-card-back-code<?php echo $giftFlipCode === null ? ' gift-card-back-code--hidden' : ''; ?>">
                    <?php echo $giftFlipCode !== null ? $giftFlipEscape($giftFlipCode) : '•••• – •••• – ••••'; ?>
                </span>
                <div class="gift-card-back-row">
                    <p>1NRI store credit. Enter the code at checkout. Valid <?php echo (int) GIFT_CARD_VALID_MONTHS; ?> months. Not exchangeable for cash.</p>
                    <strong<?php echo $giftFlipLive ? ' data-gift-card-preview' : ''; ?>><?php echo $giftFlipEscape($giftFlipAmountText); ?></strong>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="gift-card-flip-controls">
    <button class="gift-card-turn" type="button" data-gift-card-turn="-1" aria-label="Turn the card left">
        <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 12a9 9 0 1 0 3-6.7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M3 4v5h5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </button>
    <button class="gift-card-flip-toggle" type="button" data-gift-card-flip-toggle aria-pressed="false">
        <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M12 2v20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-dasharray="2 2"/><path d="M9 6H4l5 6-5 6h5z M15 6h5l-5 6 5 6h-5z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
        <span data-gift-card-flip-label>SHOW BACK</span>
    </button>
    <button class="gift-card-turn" type="button" data-gift-card-turn="1" aria-label="Turn the card right">
        <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M21 12a9 9 0 1 1-3-6.7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M21 4v5h-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </button>
</div>
