<?php
require_once __DIR__ . '/../core/cart_helpers.php';
require_once __DIR__ . '/../core/currency_helpers.php';
require_once __DIR__ . '/../core/address_helpers.php';
require_once __DIR__ . '/../core/delivery_helpers.php';
require_once __DIR__ . '/../core/promo_helpers.php';
require_once __DIR__ . '/../core/gift_card_helpers.php';
require_login();

$pageTitle = 'Checkout — INRI';
$bodyClass = 'interior-page checkout-page';
$currentCurrency = currency_current();
$currencyDisplay = currency_display_config($currentCurrency);
$cartItems = [];
$savedAddresses = [];
$checkoutError = false;
$checkoutDraft = isset($_SESSION['checkout_delivery_draft']) && is_array($_SESSION['checkout_delivery_draft'])
    ? $_SESSION['checkout_delivery_draft']
    : [];
$checkoutPromoCode = isset($_SESSION['checkout_promo_code']) && is_string($_SESSION['checkout_promo_code'])
    ? promo_normalize_code($_SESSION['checkout_promo_code'])
    : '';
$checkoutPromo = null;
$checkoutDiscount = 0.00;
$checkoutGiftCard = null;

try {
    $connection = (new Database())->getConnection();
    $cartItems = cart_get_items($connection);
    if (is_logged_in()) {
        $addressStatement = $connection->prepare(
            'SELECT address_id, address_label, first_name, last_name, country, region, address, apartment, phone
            FROM inri_customer_addresses
            WHERE customer_id = ?
            ORDER BY created_at DESC, address_id DESC'
        );
        $customerId = (int) $_SESSION['customer_id'];
        $addressStatement->bind_param('i', $customerId);
        $addressStatement->execute();
        $addressStatement->bind_result(
            $addressId,
            $addressLabel,
            $addressFirstName,
            $addressLastName,
            $addressCountry,
            $addressRegion,
            $addressLine,
            $addressApartment,
            $addressPhone
        );
        while ($addressStatement->fetch()) {
            $savedAddresses[] = [
                'address_id' => (int) $addressId,
                'address_label' => $addressLabel,
                'first_name' => $addressFirstName,
                'last_name' => $addressLastName,
                'country' => $addressCountry,
                'region' => $addressRegion,
                'address' => $addressLine,
                'apartment' => $addressApartment,
                'phone' => $addressPhone,
            ];
        }
        $addressStatement->close();
    }
    if ($checkoutPromoCode !== '' && promo_code_is_valid_format($checkoutPromoCode)) {
        $checkoutPromo = promo_find_active($connection, $checkoutPromoCode);
        if ($checkoutPromo !== null) {
            $checkoutDiscount = promo_calculate_discount($checkoutPromo, cart_subtotal($cartItems));
        } else {
            $checkoutPromoCode = '';
            unset($_SESSION['checkout_promo_code']);
        }
    }
    if (!empty($_SESSION['checkout_gift_card']) && gift_card_ensure_schema($connection)) {
        $checkoutGiftCard = gift_card_find_by_code($connection, $_SESSION['checkout_gift_card']);
        if (gift_card_problem($checkoutGiftCard) !== null) {
            $checkoutGiftCard = null;
            unset($_SESSION['checkout_gift_card']);
        }
    }
} catch (mysqli_sql_exception $exception) {
    error_log('INRI checkout page failed: ' . $exception->getMessage());
    http_response_code(503);
    $checkoutError = true;
}

if (!$checkoutError && count($cartItems) === 0) {
    redirect(app_url('views/cart.php'));
}

$canCheckout = !$checkoutError && cart_items_can_checkout($cartItems);
$checkoutSubtotal = cart_subtotal($cartItems);
$cartMessage = $_SESSION['cart_message'] ?? '';
$cartMessageType = $_SESSION['cart_message_type'] ?? 'success';
unset($_SESSION['cart_message'], $_SESSION['cart_message_type']);
$cartCsrfToken = cart_csrf_token();
$customerFirstName = is_string($_SESSION['first_name'] ?? null) ? $_SESSION['first_name'] : '';
$customerLastName = is_string($_SESSION['last_name'] ?? null) ? $_SESSION['last_name'] : '';
$customerEmail = is_string($_SESSION['email'] ?? null) ? $_SESSION['email'] : '';
$customerPhone = is_string($_SESSION['phone'] ?? null) ? $_SESSION['phone'] : '';
$deliveryFirstName = is_string($checkoutDraft['first_name'] ?? null)
    ? $checkoutDraft['first_name']
    : $customerFirstName;
$deliveryLastName = is_string($checkoutDraft['last_name'] ?? null)
    ? $checkoutDraft['last_name']
    : $customerLastName;
$deliveryEmail = is_string($checkoutDraft['customer_email'] ?? null)
    ? $checkoutDraft['customer_email']
    : $customerEmail;
$deliveryCountry = is_string($checkoutDraft['country'] ?? null)
    && array_key_exists($checkoutDraft['country'], delivery_country_options())
    ? $checkoutDraft['country']
    : 'Ghana';
$deliveryRegion = is_string($checkoutDraft['region'] ?? null)
    ? $checkoutDraft['region']
    : '';
$deliveryAddress = is_string($checkoutDraft['address'] ?? null) ? $checkoutDraft['address'] : '';
$deliveryApartment = is_string($checkoutDraft['apartment'] ?? null) ? $checkoutDraft['apartment'] : '';
$phoneParts = isset($checkoutDraft['phone_country_code'], $checkoutDraft['phone_number'])
    && is_string($checkoutDraft['phone_country_code'])
    && is_string($checkoutDraft['phone_number'])
    ? ['prefix' => $checkoutDraft['phone_country_code'], 'number' => $checkoutDraft['phone_number']]
    : address_phone_parts($customerPhone);
$deliveryZone = is_string($checkoutDraft['delivery_zone'] ?? null)
    && delivery_zone_applies($deliveryCountry, $deliveryRegion)
    && isset(delivery_zone_options()[$checkoutDraft['delivery_zone']])
    ? $checkoutDraft['delivery_zone']
    : '';
$initialDeliveryFee = $deliveryZone !== ''
    ? (float) delivery_zone_options()[$deliveryZone]['fee']
    : 0.00;
$initialOrderTotal = max(0, $checkoutSubtotal - $checkoutDiscount) + $initialDeliveryFee;
$giftCardBalance = $checkoutGiftCard !== null ? (float) $checkoutGiftCard['balance'] : 0.00;
$initialGiftCardAmount = min($giftCardBalance, $initialOrderTotal);
$initialTotal = round($initialOrderTotal - $initialGiftCardAmount, 2);
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

include __DIR__ . '/layout/header.php';
?>

<main class="checkout-main">
    <header class="cart-heading">
        <p class="eyebrow">INRI / SECURE YOUR SELECTION</p>
        <h1>CHECKOUT</h1>
    </header>

    <?php if ($cartMessage !== ''): ?>
        <p class="cart-feedback cart-feedback--<?php echo $escape($cartMessageType); ?>" role="status"><?php echo $escape($cartMessage); ?></p>
    <?php endif; ?>

    <?php if ($checkoutError): ?>
        <section class="cart-empty" role="alert">
            <h2>CHECKOUT IS UNAVAILABLE</h2>
            <p>Please try again later.</p>
        </section>
    <?php elseif (!$canCheckout): ?>
        <section class="cart-empty">
            <h2>REVIEW YOUR BAG</h2>
            <p>Some pieces or quantities are no longer available. Update your bag before continuing.</p>
            <a class="cart-secondary-link" href="<?php echo $escape(app_url('views/cart.php')); ?>">RETURN TO BAG</a>
        </section>
    <?php else: ?>
        <div class="checkout-layout">
            <section class="checkout-details">
                <h2>DELIVERY</h2>
                <p class="checkout-note">Complete your delivery details and save changes before paying securely with Paystack.</p>
                <?php if (count($savedAddresses) > 0): ?>
                    <label class="saved-address-picker">
                        SELECT A SAVED ADDRESS
                        <select name="saved_address_id" form="checkout-delivery-form" data-saved-address-select>
                            <option value="">Enter a new delivery address</option>
                            <?php foreach ($savedAddresses as $savedAddress): ?>
                                <option
                                    value="<?php echo (int) $savedAddress['address_id']; ?>"
                                    data-first-name="<?php echo $escape($savedAddress['first_name']); ?>"
                                    data-last-name="<?php echo $escape($savedAddress['last_name']); ?>"
                                    data-country="<?php echo $escape($savedAddress['country']); ?>"
                                    data-region="<?php echo $escape($savedAddress['region']); ?>"
                                    data-address="<?php echo $escape($savedAddress['address']); ?>"
                                    data-apartment="<?php echo $escape($savedAddress['apartment']); ?>"
                                    data-phone="<?php echo $escape($savedAddress['phone']); ?>"
                                ><?php echo $escape($savedAddress['address_label'] . ' — ' . $savedAddress['address'] . ', ' . $savedAddress['country']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>

                <form class="checkout-form" id="checkout-delivery-form" method="post" action="<?php echo $escape(app_url('actions/place_order_action.php')); ?>" data-save-action="<?php echo $escape(app_url('actions/save_checkout_action.php')); ?>" data-region-form>
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($cartCsrfToken); ?>">
                    <input type="hidden" name="promo_code" value="<?php echo $escape($checkoutPromoCode); ?>" data-applied-promo-code>
                    <input type="hidden" name="gift_card_code" value="<?php echo $escape($checkoutGiftCard !== null ? $checkoutGiftCard['code'] : ''); ?>" data-applied-gift-card>
                    <div class="checkout-form-row">
                        <label>
                            FIRST NAME
                            <input name="first_name" type="text" maxlength="100" value="<?php echo $escape($deliveryFirstName); ?>" autocomplete="given-name" required>
                        </label>
                        <label>
                            LAST NAME
                            <input name="last_name" type="text" maxlength="100" value="<?php echo $escape($deliveryLastName); ?>" autocomplete="family-name" required>
                        </label>
                    </div>
                    <label>
                        EMAIL ADDRESS
                        <input name="customer_email" type="email" maxlength="191" value="<?php echo $escape($deliveryEmail); ?>" autocomplete="email" required>
                    </label>
                    <label>
                        COUNTRY
                        <select name="country" autocomplete="country-name" required data-delivery-country>
                            <option value="">SELECT A COUNTRY</option>
                            <?php foreach (delivery_country_options() as $countryValue => $countryLabel): ?>
                                <option value="<?php echo $escape($countryValue); ?>" <?php echo $countryValue === $deliveryCountry ? 'selected' : ''; ?>><?php echo $escape($countryLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label data-region-label>
                        <span data-region-label-text><?php echo $deliveryCountry === 'Ghana' ? 'REGION (OPTIONAL)' : 'STATE / PROVINCE / REGION (REQUIRED)'; ?></span>
                        <select name="region" autocomplete="address-level1" data-region-ghana <?php echo $deliveryCountry === 'Ghana' ? '' : 'hidden disabled'; ?>>
                            <option value="">SELECT A REGION (OPTIONAL)</option>
                            <?php foreach (delivery_ghana_regions() as $regionValue => $regionLabel): ?>
                                <option value="<?php echo $escape($regionValue); ?>" <?php echo $regionValue === $deliveryRegion ? 'selected' : ''; ?>><?php echo $escape($regionLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input
                            name="region"
                            type="text"
                            maxlength="100"
                            autocomplete="address-level1"
                            value="<?php echo $escape($deliveryRegion); ?>"
                            data-region-international
                            <?php echo $deliveryCountry === 'Ghana' ? 'hidden disabled' : 'required'; ?>
                        >
                    </label>
                    <label>
                        ADDRESS
                        <textarea name="address" rows="2" maxlength="4000" autocomplete="street-address" required><?php echo $escape($deliveryAddress); ?></textarea>
                    </label>
                    <label>
                        APARTMENT, SUITE, ETC. (OPTIONAL)
                        <input name="apartment" type="text" maxlength="200" value="<?php echo $escape($deliveryApartment); ?>" autocomplete="address-line2">
                    </label>
                    <div class="checkout-phone-field">
                        <span>PHONE NUMBER</span>
                        <div class="checkout-phone-row">
                            <select name="phone_country_code" aria-label="Phone country code" autocomplete="tel-country-code" required>
                                <?php foreach (delivery_phone_prefix_options() as $prefix => $prefixLabel): ?>
                                    <option value="<?php echo $escape($prefix); ?>" <?php echo $prefix === $phoneParts['prefix'] ? 'selected' : ''; ?>><?php echo $escape($prefixLabel); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input name="phone_number" type="tel" maxlength="25" value="<?php echo $escape($phoneParts['number']); ?>" autocomplete="tel-national" placeholder="712345678" aria-label="Phone number" required>
                        </div>
                    </div>
                    <?php if (is_logged_in()): ?>
                        <label class="checkout-save-address">
                            <input type="checkbox" name="save_address" value="1">
                            <span>SAVE THIS ADDRESS FOR FUTURE PURCHASES</span>
                        </label>
                    <?php endif; ?>
                    <p class="checkout-dhl-note" data-dhl-shipping-note hidden>
                        International shipping costs are arranged with DHL and paid separately from your order.
                    </p>
                    <p class="checkout-regional-note" data-gh-regional-shipping-note hidden>
                        Ghana delivery outside Greater Accra takes up to 3 working days. We will contact you, and the delivery fee is charged separately upon delivery.
                    </p>
                    <p class="checkout-regional-note" data-gh-region-missing-note hidden>
                        Select a region to see the delivery estimate. If no Greater Accra zone is selected, the delivery fee is charged separately upon delivery.
                    </p>
                    <p class="checkout-save-feedback" data-delivery-save-feedback role="status" hidden></p>
                    <button
                        class="checkout-save-button"
                        type="submit"
                        name="checkout_action"
                        value="save_changes"
                        formaction="<?php echo $escape(app_url('actions/save_checkout_action.php')); ?>"
                        formmethod="post"
                        data-save-checkout
                    >SAVE CHANGES</button>
                </form>
            </section>

            <aside
                class="checkout-summary"
                aria-label="Order summary"
                data-checkout-currency-rate="<?php echo $escape($currencyDisplay['rate']); ?>"
                data-checkout-currency-prefix="<?php echo $escape($currencyDisplay['prefix']); ?>"
                data-checkout-currency-suffix="<?php echo $escape($currencyDisplay['suffix']); ?>"
            >
                <h2>YOUR ORDER</h2>
                <?php foreach ($cartItems as $item): ?>
                    <?php
                    $imagePath = trim((string) $item['product_image']);
                    $imageUrl = '';
                    if ($imagePath !== '') {
                        if (preg_match('~^(https?:)?//~i', $imagePath)) {
                            $imageUrl = $imagePath;
                        } else {
                            $imagePath = ltrim($imagePath, '/');
                            if (strpos($imagePath, 'images/') !== 0) {
                                $imagePath = 'images/' . $imagePath;
                            }
                            $imageUrl = app_url($imagePath);
                        }
                    }
                    ?>
                    <div class="checkout-item">
                        <div class="checkout-item-image">
                            <?php if ($imageUrl !== ''): ?>
                                <img src="<?php echo $escape($imageUrl); ?>" alt="" loading="lazy">
                            <?php else: ?>
                                <span aria-hidden="true">INRI</span>
                            <?php endif; ?>
                        </div>
                        <div>
                            <h3><?php echo $escape($item['product_name']); ?></h3>
                            <?php if (($item['selected_color'] ?? null) !== null): ?>
                                <p>COLOUR: <?php echo $escape($item['selected_color']); ?></p>
                            <?php endif; ?>
                            <?php if ($item['selected_size'] !== null): ?>
                                <p>SIZE: <?php echo $escape($item['selected_size']); ?></p>
                            <?php endif; ?>
                            <p>QUANTITY: <?php echo (int) $item['quantity']; ?></p>
                        </div>
                        <div class="checkout-item-pricing">
                            <?php if ($item['is_on_sale']): ?>
                                <?php $originalLineTotal = $item['original_unit_price'] * (int) $item['quantity']; ?>
                                <del class="checkout-item-original currency-price" data-currency-amount="<?php echo $escape(number_format((float) $originalLineTotal, 2, '.', '')); ?>"><?php echo $escape(currency_format($originalLineTotal, $currentCurrency)); ?></del>
                            <?php endif; ?>
                            <strong class="currency-price" data-currency-amount="<?php echo $escape(number_format((float) $item['line_total'], 2, '.', '')); ?>"><?php echo $escape(currency_format($item['line_total'], $currentCurrency)); ?></strong>
                            <?php if ($item['is_on_sale']): ?>
                                <span class="product-sale-label">ON SALE</span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                <form class="checkout-promo-form" method="post" action="<?php echo $escape(app_url('actions/apply_promo_action.php')); ?>" data-promo-form>
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($cartCsrfToken); ?>">
                    <input type="hidden" name="delivery_country" value="<?php echo $escape($deliveryCountry); ?>" data-promo-country>
                    <input type="hidden" name="delivery_region" value="<?php echo $escape($deliveryRegion); ?>" data-promo-region>
                    <input type="hidden" name="delivery_zone" value="" data-promo-zone>
                    <label class="visually-hidden" for="checkout-promo-code">Promo code</label>
                    <input id="checkout-promo-code" name="promo_code" type="text" maxlength="50" value="<?php echo $escape($checkoutPromoCode); ?>" autocomplete="off" placeholder="Enter promo code" required>
                    <button type="submit">APPLY</button>
                </form>
                <p class="checkout-promo-feedback" data-promo-feedback role="status" <?php echo $checkoutPromo !== null ? '' : 'hidden'; ?>><?php echo $checkoutPromo !== null ? 'Promo code applied. Your order discount is ' . $escape(currency_format($checkoutDiscount, $currentCurrency)) . '.' : ''; ?></p>
                <form class="checkout-promo-form checkout-gift-form" method="post" action="<?php echo $escape(app_url('actions/apply_gift_card_action.php')); ?>" data-gift-card-form>
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($cartCsrfToken); ?>">
                    <label class="visually-hidden" for="checkout-gift-card">Gift card code</label>
                    <input id="checkout-gift-card" name="gift_card_code" type="text" maxlength="30" value="<?php echo $escape($checkoutGiftCard !== null ? $checkoutGiftCard['code'] : ''); ?>" autocomplete="off" placeholder="Gift card code" required>
                    <button type="submit">APPLY</button>
                </form>
                <p class="checkout-promo-feedback checkout-promo-feedback--success" data-gift-card-feedback role="status" <?php echo $checkoutGiftCard !== null ? '' : 'hidden'; ?>><?php echo $checkoutGiftCard !== null ? 'Gift card applied. Balance available: ' . $escape(currency_format($giftCardBalance, $currentCurrency)) . '.' : ''; ?></p>
                <fieldset class="checkout-zones" data-checkout-zones <?php echo delivery_zone_applies($deliveryCountry, $deliveryRegion) ? '' : 'hidden'; ?>>
                    <legend>DELIVERY ZONE</legend>
                    <p>Choose the zone that includes your Ghana delivery address.</p>
                    <div class="checkout-zone-list">
                        <?php foreach (delivery_zone_options() as $zoneName => $zone): ?>
                            <label class="checkout-zone-option">
                                <input
                                    type="radio"
                                    name="delivery_zone"
                                    value="<?php echo $escape($zoneName); ?>"
                                    form="checkout-delivery-form"
                                    data-zone-fee="<?php echo $escape(number_format((float) $zone['fee'], 2, '.', '')); ?>"
                                    <?php echo $zoneName === $deliveryZone ? 'checked' : ''; ?>
                                    <?php echo delivery_zone_applies($deliveryCountry, $deliveryRegion) ? 'required' : ''; ?>
                                >
                                <span class="checkout-zone-copy">
                                    <strong><?php echo $escape($zoneName); ?></strong>
                                    <span><?php echo $escape($zone['areas']); ?></span>
                                </span>
                                <strong class="checkout-zone-price currency-price" data-currency-amount="<?php echo $escape(number_format((float) $zone['fee'], 2, '.', '')); ?>"><?php echo $escape(currency_format($zone['fee'], $currentCurrency)); ?></strong>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
                <div class="checkout-summary-row">
                    <span>SUBTOTAL</span>
                    <strong class="currency-price" data-currency-amount="<?php echo $escape(number_format((float) $checkoutSubtotal, 2, '.', '')); ?>" data-checkout-subtotal><?php echo $escape(currency_format($checkoutSubtotal, $currentCurrency)); ?></strong>
                </div>
                <div class="checkout-summary-row checkout-discount-row" data-checkout-discount-row <?php echo $checkoutDiscount > 0 ? '' : 'hidden'; ?>>
                    <span>DISCOUNT</span>
                    <strong class="currency-price" data-currency-amount="<?php echo $escape(number_format($checkoutDiscount, 2, '.', '')); ?>" data-checkout-discount><?php echo $escape(currency_format($checkoutDiscount, $currentCurrency)); ?></strong>
                </div>
                <div class="checkout-summary-row">
                    <span>SHIPPING</span>
                    <strong data-checkout-shipping data-currency-amount="<?php echo $escape(number_format($initialDeliveryFee, 2, '.', '')); ?>"><?php
                        echo $initialDeliveryFee > 0
                            ? $escape(currency_format($initialDeliveryFee, $currentCurrency))
                            : ($deliveryCountry !== 'Ghana'
                                ? 'DHL · PAID SEPARATELY'
                                : (delivery_zone_applies($deliveryCountry, $deliveryRegion)
                                    ? 'SELECT DELIVERY ZONE'
                                    : ($deliveryRegion === ''
                                        ? 'DELIVERY FEE TO BE CONFIRMED'
                                        : 'PAID ON DELIVERY')));
                    ?></strong>
                </div>
                <div class="checkout-summary-row checkout-gift-row" data-checkout-gift-row data-gift-card-balance="<?php echo $escape(number_format($giftCardBalance, 2, '.', '')); ?>" <?php echo $checkoutGiftCard !== null ? '' : 'hidden'; ?>>
                    <span>
                        GIFT CARD <small data-gift-card-code-label><?php echo $escape($checkoutGiftCard !== null ? $checkoutGiftCard['code'] : ''); ?></small>
                        <form method="post" action="<?php echo $escape(app_url('actions/apply_gift_card_action.php')); ?>" class="checkout-gift-remove" data-gift-card-remove>
                            <input type="hidden" name="csrf_token" value="<?php echo $escape($cartCsrfToken); ?>">
                            <input type="hidden" name="intent" value="remove">
                            <button type="submit">REMOVE</button>
                        </form>
                    </span>
                    <strong data-checkout-gift data-currency-amount="<?php echo $escape(number_format($initialGiftCardAmount, 2, '.', '')); ?>">− <?php echo $escape(currency_format($initialGiftCardAmount, $currentCurrency)); ?></strong>
                </div>
                <div class="checkout-total">
                    <span data-checkout-total-label><?php echo $checkoutGiftCard !== null ? 'LEFT TO PAY' : 'ORDER TOTAL'; ?></span>
                    <strong class="currency-price" data-currency-amount="<?php echo $escape(number_format($initialTotal, 2, '.', '')); ?>" data-checkout-total><?php echo $escape(currency_format($initialTotal, $currentCurrency)); ?></strong>
                </div>
                <p class="checkout-note checkout-dhl-summary-note" data-dhl-summary-note hidden>International shipping is handled by DHL and paid separately.</p>
                <p class="checkout-note checkout-regional-summary-note" data-gh-regional-summary-note hidden>Delivery outside Greater Accra takes up to 3 working days. The delivery fee is charged separately upon delivery.</p>
                <p class="checkout-note checkout-regional-summary-note" data-gh-region-missing-summary-note hidden>Select a region to see the delivery estimate. If no Greater Accra zone is selected, the delivery fee is charged separately upon delivery.</p>
                <p class="checkout-note checkout-delivery-estimate" data-delivery-estimate hidden></p>
                <p class="checkout-note checkout-gift-covered" data-gift-card-covered <?php echo $checkoutGiftCard !== null && $initialTotal < 0.01 ? '' : 'hidden'; ?>>Your gift card covers this order, so no Paystack payment is needed.</p>
                <button class="cart-checkout-button" type="submit" form="checkout-delivery-form">PLACE ORDER</button>
                <a class="cart-secondary-link" href="<?php echo $escape(app_url('views/cart.php')); ?>">EDIT YOUR BAG</a>
            </aside>
        </div>
    <?php endif; ?>
</main>

<div class="delivery-notice" data-delivery-notice hidden>
    <div class="delivery-notice-backdrop" data-delivery-notice-cancel></div>
    <section class="delivery-notice-dialog" role="dialog" aria-modal="true" aria-labelledby="delivery-notice-title" aria-describedby="delivery-notice-message">
        <p class="eyebrow">BEFORE YOU PAY</p>
        <h2 id="delivery-notice-title" data-delivery-notice-title>DELIVERY TIME</h2>
        <p id="delivery-notice-message" data-delivery-notice-message></p>
        <div class="delivery-notice-actions">
            <button type="button" class="delivery-notice-confirm" data-delivery-notice-confirm>CONTINUE TO PAYMENT</button>
            <button type="button" class="delivery-notice-cancel" data-delivery-notice-cancel>GO BACK</button>
        </div>
    </section>
</div>
<script src="<?php echo $escape(app_url('js/delivery_notice.js') . '?v=' . filemtime(__DIR__ . '/../js/delivery_notice.js')); ?>" defer></script>

<?php include __DIR__ . '/layout/footer.php'; ?>