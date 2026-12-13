<?php
require_once __DIR__ . '/../core/cart_helpers.php';
require_once __DIR__ . '/../core/address_helpers.php';
require_once __DIR__ . '/../core/promo_helpers.php';
require_once __DIR__ . '/../core/delivery_helpers.php';

cart_require_login();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(app_url('views/checkout.php'));
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
$expectedToken = $_SESSION['cart_csrf_token'] ?? '';
if (!is_string($expectedToken) || $expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    cart_finish_action('Your session expired. Reload checkout and try again.', 'error', app_url('views/checkout.php'));
}
checkout_remember_typed_details();

$customerEmail = isset($_POST['customer_email']) && is_string($_POST['customer_email'])
    ? trim($_POST['customer_email'])
    : '';
try {
    $deliveryDetails = address_read_input($_POST);
    if (!filter_var($customerEmail, FILTER_VALIDATE_EMAIL) || strlen($customerEmail) > 191) {
        throw new InvalidArgumentException('Enter a valid email address.');
    }

    $deliveryZoneInput = isset($_POST['delivery_zone']) && is_string($_POST['delivery_zone'])
        ? trim($_POST['delivery_zone'])
        : '';
    $deliverySelection = delivery_selection_from_input(
        $deliveryDetails['country'],
        (string) ($deliveryDetails['region'] ?? ''),
        $deliveryZoneInput
    );

    $phoneParts = address_phone_parts($deliveryDetails['phone']);
    $checkoutDraft = [
        'first_name' => $deliveryDetails['first_name'],
        'last_name' => $deliveryDetails['last_name'],
        'customer_email' => $customerEmail,
        'country' => $deliveryDetails['country'],
        'region' => $deliveryDetails['region'],
        'address' => $deliveryDetails['address'],
        'apartment' => $deliveryDetails['apartment'],
        'phone_country_code' => $phoneParts['prefix'],
        'phone_number' => $phoneParts['number'],
        'delivery_zone' => $deliverySelection['zone'],
    ];

    $promoCodeInput = isset($_POST['promo_code']) && is_string($_POST['promo_code'])
        ? promo_normalize_code($_POST['promo_code'])
        : '';
    $checkoutPromoCode = promo_code_is_valid_format($promoCodeInput) ? $promoCodeInput : '';

    $saveAddress = is_logged_in()
        && isset($_POST['save_address'])
        && is_string($_POST['save_address'])
        && $_POST['save_address'] === '1';
    if ($saveAddress) {
        $deliveryDetails['address_label'] = 'Saved address';
        $connection = (new Database())->getConnection();
        address_save($connection, (int) $_SESSION['customer_id'], $deliveryDetails);
        $connection->close();
    }

    $_SESSION['checkout_delivery_draft'] = $checkoutDraft;
    $_SESSION['checkout_promo_code'] = $checkoutPromoCode;
    cart_finish_action(
        'Delivery details saved.',
        'success',
        app_url('views/checkout.php'),
        ['delivery_fee' => $deliverySelection['fee']]
    );
} catch (InvalidArgumentException $exception) {
    cart_finish_action($exception->getMessage(), 'error', app_url('views/checkout.php'));
} catch (mysqli_sql_exception $exception) {
    error_log('INRI checkout delivery save failed: ' . $exception->getMessage());
    cart_finish_action('Your delivery details could not be saved. Please try again.', 'error', app_url('views/checkout.php'));
}
