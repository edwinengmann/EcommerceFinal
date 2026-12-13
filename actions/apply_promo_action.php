<?php
require_once __DIR__ . '/../core/cart_helpers.php';
require_once __DIR__ . '/../core/currency_helpers.php';
require_once __DIR__ . '/../core/promo_helpers.php';
require_once __DIR__ . '/../core/address_helpers.php';
require_once __DIR__ . '/../core/delivery_helpers.php';

cart_require_login();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    cart_finish_action('Apply a promo code from checkout.', 'error', app_url('views/checkout.php'));
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
$expectedToken = $_SESSION['cart_csrf_token'] ?? '';
if (!is_string($expectedToken) || $expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    cart_finish_action(
        'Your session expired. Reload checkout and try again.',
        'error',
        app_url('views/checkout.php')
    );
}

$codeInput = isset($_POST['promo_code']) && is_string($_POST['promo_code'])
    ? $_POST['promo_code']
    : '';
$code = promo_normalize_code($codeInput);
if (!promo_code_is_valid_format($code)) {
    cart_finish_action('Enter a valid promo code.', 'error', app_url('views/checkout.php'));
}
$deliveryCountry = isset($_POST['delivery_country']) && is_string($_POST['delivery_country'])
    ? trim($_POST['delivery_country'])
    : '';
$deliveryZoneCode = isset($_POST['delivery_zone']) && is_string($_POST['delivery_zone'])
    ? trim($_POST['delivery_zone'])
    : '';
$deliveryRegion = isset($_POST['delivery_region']) && is_string($_POST['delivery_region'])
    ? trim($_POST['delivery_region'])
    : '';
if (!array_key_exists($deliveryCountry, delivery_country_options())) {
    cart_finish_action('Choose a valid delivery country.', 'error', app_url('views/checkout.php'));
}
$deliveryZones = delivery_zone_options();
if (
    $deliveryCountry === 'Ghana'
    && $deliveryRegion !== ''
    && !array_key_exists($deliveryRegion, delivery_ghana_regions())
) {
    cart_finish_action('Choose a valid Ghana region.', 'error', app_url('views/checkout.php'));
}
if ($deliveryZoneCode !== '' && (!delivery_zone_applies($deliveryCountry, $deliveryRegion) || !isset($deliveryZones[$deliveryZoneCode]))) {
    cart_finish_action('Choose a valid delivery zone.', 'error', app_url('views/checkout.php'));
}
$deliveryFee = delivery_zone_applies($deliveryCountry, $deliveryRegion) && $deliveryZoneCode !== ''
    ? (float) $deliveryZones[$deliveryZoneCode]['fee']
    : 0.00;

try {
    $connection = (new Database())->getConnection();
    $cartItems = cart_get_items($connection);
    if (!cart_items_can_checkout($cartItems)) {
        cart_finish_action(
            'Your bag has changed. Review it before applying a promo code.',
            'error',
            app_url('views/cart.php')
        );
    }

    $promo = promo_find_active($connection, $code);
    if ($promo === null) {
        cart_finish_action(
            'That promo code is invalid or inactive.',
            'error',
            app_url('views/checkout.php')
        );
    }

    $subtotal = cart_subtotal($cartItems);
    $discount = promo_calculate_discount($promo, $subtotal);
    $total = max(0, $subtotal - $discount) + $deliveryFee;
    $currency = currency_current();
    cart_finish_action(
        'Promo code applied. Your order discount is ' . currency_format($discount, $currency) . '.',
        'success',
        app_url('views/checkout.php'),
        [
            'promo_code' => $promo['code'],
            'discount' => $discount,
            'discount_display' => currency_format($discount, $currency),
            'delivery_fee' => $deliveryFee,
            'delivery_fee_display' => $deliveryFee > 0
                ? currency_format($deliveryFee, $currency)
                : ($deliveryCountry !== 'Ghana'
                    ? 'Handled separately by DHL'
                    : (delivery_zone_applies($deliveryCountry, $deliveryRegion)
                        ? 'Select a delivery zone'
                        : 'Charged separately on delivery')),
            'total' => $total,
            'total_display' => currency_format($total, $currency),
        ]
    );
} catch (mysqli_sql_exception $exception) {
    error_log('INRI promo validation failed: ' . $exception->getMessage());
    cart_finish_action(
        'Promo codes are temporarily unavailable. Please try again later.',
        'error',
        app_url('views/checkout.php')
    );
}
