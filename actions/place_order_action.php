<?php
require_once __DIR__ . '/../core/cart_helpers.php';
require_once __DIR__ . '/../core/address_helpers.php';
require_once __DIR__ . '/../core/promo_helpers.php';
require_once __DIR__ . '/../core/delivery_helpers.php';
require_once __DIR__ . '/../core/paystack_helpers.php';
require_once __DIR__ . '/../core/gift_card_helpers.php';

cart_require_login();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(app_url('views/cart.php'));
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
$expectedToken = $_SESSION['cart_csrf_token'] ?? '';
if (!is_string($expectedToken) || $expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    cart_set_message('Your session expired. Please return to checkout and try again.', 'error');
    redirect(app_url('views/checkout.php'));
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
} catch (InvalidArgumentException $exception) {
    cart_set_message($exception->getMessage(), 'error');
    redirect(app_url('views/checkout.php'));
}

$promoCodeInput = isset($_POST['promo_code']) && is_string($_POST['promo_code'])
    ? $_POST['promo_code']
    : '';
$promoCode = promo_normalize_code($promoCodeInput);
if ($promoCode !== '' && !promo_code_is_valid_format($promoCode)) {
    cart_set_message('Enter a valid promo code or remove it before placing your order.', 'error');
    redirect(app_url('views/checkout.php'));
}
$giftCardInput = isset($_POST['gift_card_code']) && is_string($_POST['gift_card_code']) ? trim($_POST['gift_card_code']) : '';
$giftCardCode = $giftCardInput === '' ? '' : gift_card_normalise_code($giftCardInput);
if ($giftCardCode === null) {
    cart_set_message('Enter a valid gift card code or remove it before placing your order.', 'error');
    redirect(app_url('views/checkout.php'));
}
$fingerprintPayload = [
    $deliveryDetails['first_name'],
    $deliveryDetails['last_name'],
    $customerEmail,
    $deliveryDetails['phone'],
    $deliveryDetails['country'],
    $deliveryDetails['region'],
    $deliveryDetails['address'],
    $deliveryDetails['apartment'],
    $deliverySelection['zone'],
    $promoCode,
    $giftCardCode,
];
$fingerprintJson = json_encode($fingerprintPayload);
if ($fingerprintJson === false) {
    cart_set_message('Your delivery details could not be prepared. Please try again.', 'error');
    redirect(app_url('views/checkout.php'));
}
$checkoutFingerprint = hash('sha256', $fingerprintJson);
$pendingPayment = $_SESSION['inri_pending_payment'] ?? null;
if (
    is_array($pendingPayment)
    && isset($pendingPayment['reference'], $pendingPayment['authorization_url'], $pendingPayment['fingerprint'])
    && is_string($pendingPayment['authorization_url'])
    && is_string($pendingPayment['fingerprint'])
    && filter_var($pendingPayment['authorization_url'], FILTER_VALIDATE_URL) !== false
) {
    if (hash_equals($pendingPayment['fingerprint'], $checkoutFingerprint)) {
        redirect($pendingPayment['authorization_url']);
    }

    cart_set_message('A payment is already in progress. Complete or cancel it before changing your delivery details.', 'error');
    redirect(app_url('views/checkout.php'));
}

$savedAddressInput = isset($_POST['saved_address_id']) && is_string($_POST['saved_address_id'])
    ? $_POST['saved_address_id']
    : '';
$savedAddressId = $savedAddressInput === '' ? null : filter_var($savedAddressInput, FILTER_VALIDATE_INT);
if ($savedAddressInput !== '' && ($savedAddressId === false || $savedAddressId < 1 || !is_logged_in())) {
    cart_set_message('Select one of your saved addresses or enter a new one.', 'error');
    redirect(app_url('views/checkout.php'));
}
$saveAddress = is_logged_in()
    && isset($_POST['save_address'])
    && is_string($_POST['save_address'])
    && $_POST['save_address'] === '1';

try {
    $secretKey = paystack_secret_key();
    $callbackUrl = paystack_callback_url();
} catch (RuntimeException $exception) {
    error_log('INRI Paystack configuration error: ' . $exception->getMessage());
    cart_set_message('Online payment is temporarily unavailable. Please try again later.', 'error');
    redirect(app_url('views/checkout.php'));
}

$connection = null;
$transactionStarted = false;
$orderId = 0;
$orderNumber = '';
$reference = '';
try {
    $connection = (new Database())->getConnection();
    if (is_logged_in()) {
        cart_migrate_guest_items($connection);
    }
    // Adds the gift card columns before the transaction (ALTER commits implicitly).
    $giftCardsReady = gift_card_ensure_schema($connection);
    if ($giftCardCode !== '' && !$giftCardsReady) {
        throw new InvalidArgumentException('Gift cards cannot be used right now. Remove the gift card and try again.');
    }

    $connection->begin_transaction();
    $transactionStarted = true;
    $cartItems = cart_get_items($connection, true, false);
    if (!cart_items_can_checkout($cartItems)) {
        throw new InvalidArgumentException('A piece or quantity is no longer available. Review your bag.');
    }

    if ($savedAddressId !== null) {
        $addressLookup = $connection->prepare(
            'SELECT address_id FROM inri_customer_addresses WHERE address_id = ? AND customer_id = ? LIMIT 1'
        );
        $customerId = (int) $_SESSION['customer_id'];
        $addressLookup->bind_param('ii', $savedAddressId, $customerId);
        $addressLookup->execute();
        $addressLookup->bind_result($ownedAddressId);
        $addressIsOwned = $addressLookup->fetch();
        $addressLookup->close();
        if (!$addressIsOwned) {
            throw new InvalidArgumentException('Select one of your saved addresses or enter a new one.');
        }
    }

    $quantitiesByProduct = [];
    foreach ($cartItems as $item) {
        $productId = $item['product_id'];
        $quantitiesByProduct[$productId] = ($quantitiesByProduct[$productId] ?? 0) + $item['quantity'];
    }

    foreach ($quantitiesByProduct as $productId => $requestedQuantity) {
        $product = cart_product_details($connection, (int) $productId, true);
        if ($product === null || $product['stock_quantity'] < $requestedQuantity) {
            throw new InvalidArgumentException('A piece or quantity is no longer available. Review your bag.');
        }
    }

    $subtotal = cart_subtotal($cartItems);
    $promo = $promoCode === '' ? null : promo_find_active($connection, $promoCode, true);
    if ($promoCode !== '' && $promo === null) {
        throw new InvalidArgumentException('That promo code is invalid or inactive. Apply a valid code before paying.');
    }
    $discount = $promo === null ? 0.00 : promo_calculate_discount($promo, $subtotal);
    $promoCodeValue = $promo === null ? null : $promo['code'];
    $totalAmount = max(0, $subtotal + $deliverySelection['fee'] - $discount);

    // Gift card: take what it can cover; Paystack is only used for the rest.
    $giftCard = null;
    $giftCardAmount = 0.00;
    if ($giftCardCode !== '') {
        $giftCard = gift_card_find_by_code($connection, $giftCardCode, true);
        $giftProblem = gift_card_problem($giftCard);
        if ($giftProblem !== null) {
            unset($_SESSION['checkout_gift_card']);
            throw new InvalidArgumentException($giftProblem);
        }
        $giftCardAmount = round(min($giftCard['balance'], $totalAmount), 2);
    }
    $amountToPay = round($totalAmount - $giftCardAmount, 2);
    $paidByGiftCard = $giftCard !== null && $amountToPay < 0.01;
    if ($paidByGiftCard) {
        $amountToPay = 0.00;
    }
    if ($totalAmount < 0.01) {
        throw new InvalidArgumentException('Paystack requires a positive amount. Remove the promo code or contact us for help.');
    }

    $customerName = trim($deliveryDetails['first_name'] . ' ' . $deliveryDetails['last_name']);
    $customerPhone = $deliveryDetails['phone'];
    $deliveryAddress = $deliveryDetails['address'];
    $deliveryApartment = $deliveryDetails['apartment'];
    $deliveryCity = '';
    $deliveryRegionValue = $deliveryDetails['region'];
    $deliveryCountry = $deliveryDetails['country'];
    $orderNumber = 'INRI-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(5)));
    $reference = 'INRI-' . strtoupper(bin2hex(random_bytes(12)));
    $customerId = is_logged_in() ? (int) $_SESSION['customer_id'] : null;

    $orderStatement = $connection->prepare(
        "INSERT INTO inri_orders (
            customer_id, order_number, customer_name, customer_email, customer_phone,
            delivery_address, delivery_apartment, delivery_zone, delivery_city, delivery_region, delivery_country,
            subtotal, delivery_fee, discount, promo_code, total_amount, currency, order_status, payment_status
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'GHS', ?, ?)"
    );
    $newOrderStatus = $paidByGiftCard ? 'processing' : 'pending';
    $newPaymentStatus = $paidByGiftCard ? 'paid' : 'pending';
    $orderStatement->bind_param(
        'i' . str_repeat('s', 10) . 'dddsdss',
        $customerId,
        $orderNumber,
        $customerName,
        $customerEmail,
        $customerPhone,
        $deliveryAddress,
        $deliveryApartment,
        $deliverySelection['zone'],
        $deliveryCity,
        $deliveryRegionValue,
        $deliveryCountry,
        $subtotal,
        $deliverySelection['fee'],
        $discount,
        $promoCodeValue,
        $totalAmount,
        $newOrderStatus,
        $newPaymentStatus
    );
    $orderStatement->execute();
    $orderStatement->close();
    $orderId = (int) $connection->insert_id;

    if ($giftCard !== null) {
        $giftCodeValue = $giftCard['code'];
        $giftUpdate = $connection->prepare('UPDATE inri_orders SET gift_card_code = ?, gift_card_amount = ? WHERE order_id = ?');
        $giftUpdate->bind_param('sdi', $giftCodeValue, $giftCardAmount, $orderId);
        $giftUpdate->execute();
        $giftUpdate->close();
        // 'held' until Paystack confirms the rest; given back if that payment fails.
        gift_card_charge_for_order($connection, $giftCard, $orderId, $giftCardAmount, $paidByGiftCard ? 'completed' : 'held');
    }

    $detailStatement = $connection->prepare(
        'INSERT INTO inri_orderdetails (
            order_id, product_id, product_name, selected_size, selected_color, unit_price, quantity, line_total
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($cartItems as $item) {
        $productId = (int) $item['product_id'];
        $productName = $item['product_name'];
        $selectedSize = $item['selected_size'];
        $selectedColor = $item['selected_color'] ?? null;
        $unitPrice = (float) $item['unit_price'];
        $quantity = (int) $item['quantity'];
        $lineTotal = (float) $item['line_total'];
        $detailStatement->bind_param(
            'iisssdid',
            $orderId,
            $productId,
            $productName,
            $selectedSize,
            $selectedColor,
            $unitPrice,
            $quantity,
            $lineTotal
        );
        $detailStatement->execute();
    }
    $detailStatement->close();

    if ($saveAddress) {
        $deliveryDetails['address_label'] = 'Saved address';
        address_save($connection, (int) $_SESSION['customer_id'], $deliveryDetails);
    }

    $stockStatement = $connection->prepare(
        "UPDATE inri_products
        SET stock_quantity = stock_quantity - ?
        WHERE product_id = ? AND stock_quantity >= ? AND status = 'active'"
    );
    foreach ($quantitiesByProduct as $productId => $requestedQuantity) {
        $productId = (int) $productId;
        $stockStatement->bind_param('iii', $requestedQuantity, $productId, $requestedQuantity);
        $stockStatement->execute();
        if ($stockStatement->affected_rows !== 1) {
            throw new InvalidArgumentException('A piece or quantity changed while checking out. Review your bag.');
        }
    }
    $stockStatement->close();

    if ($paidByGiftCard) {
        $paymentStatement = $connection->prepare(
            "INSERT INTO inri_payment (
                order_id, payment_method, transaction_reference, amount, currency, payment_status, payment_channel, paid_at
            ) VALUES (?, 'Gift card', ?, 0.00, 'GHS', 'successful', 'gift_card', NOW())"
        );
        $paymentStatement->bind_param('is', $orderId, $reference);
    } else {
        $paymentStatement = $connection->prepare(
            "INSERT INTO inri_payment (
                order_id, transaction_reference, amount, currency, payment_status
            ) VALUES (?, ?, ?, 'GHS', 'initiated')"
        );
        $paymentStatement->bind_param('isd', $orderId, $reference, $amountToPay);
    }
    $paymentStatement->execute();
    $paymentStatement->close();

    $connection->commit();
    $transactionStarted = false;

    if ($paidByGiftCard) {
        // Fully paid by gift card: no Paystack step.
        try {
            tracking_on_payment_confirmed($connection, $orderId);
            paystack_remove_order_items_from_cart($connection, $orderId, $customerId);
        } catch (Throwable $afterPaymentException) {
            error_log('INRI gift card order follow-up failed: ' . $afterPaymentException->getMessage());
        }
        unset($_SESSION['checkout_delivery_draft'], $_SESSION['checkout_promo_code'], $_SESSION['checkout_gift_card']);
        $connection->close();
        redirect(app_url('views/payment_success.php?reference=' . rawurlencode($reference)));
    }

    $authorizationUrl = paystack_initialize_transaction(
        $secretKey,
        $customerEmail,
        (int) round($amountToPay * 100),
        $reference,
        $callbackUrl,
        [
            'order_id' => $orderId,
            'order_number' => $orderNumber,
            'delivery_country' => $deliveryCountry,
            'delivery_region' => $deliveryRegionValue,
            'gift_card_amount' => $giftCardAmount,
        ]
    );

    $_SESSION['inri_pending_payment'] = [
        'reference' => $reference,
        'authorization_url' => $authorizationUrl,
        'fingerprint' => $checkoutFingerprint,
        'created_at' => time(),
    ];
    redirect($authorizationUrl);
} catch (InvalidArgumentException $exception) {
    if ($transactionStarted && $connection !== null) {
        $connection->rollback();
    }
    if ($connection !== null) {
        $connection->close();
    }
    cart_set_message($exception->getMessage(), 'error');
    redirect(app_url('views/checkout.php'));
} catch (RuntimeException $exception) {
    if ($transactionStarted && $connection !== null) {
        $connection->rollback();
    }
    if ($orderId > 0 && $connection !== null && $reference !== '') {
        try {
            paystack_mark_order_failed_and_release_stock(
                $connection,
                $orderId,
                $reference,
                json_encode(['status' => 'initialization_failed'])
            );
        } catch (mysqli_sql_exception $databaseException) {
            error_log('INRI failed Paystack order cleanup failed: ' . $databaseException->getMessage());
        }
    }
    if ($connection !== null) {
        $connection->close();
    }
    error_log('INRI Paystack initialization failed: ' . $exception->getMessage());
    cart_set_message('We could not start your Paystack payment. Your bag is still available; please try again.', 'error');
    redirect(app_url('views/checkout.php'));
} catch (mysqli_sql_exception $exception) {
    if ($transactionStarted && $connection !== null) {
        $connection->rollback();
    }
    if ($connection !== null) {
        $connection->close();
    }
    error_log('INRI order payment initialization failed: ' . $exception->getMessage());
    cart_set_message('Your order could not be prepared for payment. Please try again later.', 'error');
    redirect(app_url('views/checkout.php'));
}
