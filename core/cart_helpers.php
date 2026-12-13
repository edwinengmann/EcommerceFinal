<?php
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/product_helpers.php';

function cart_csrf_token()
{
    if (
        !isset($_SESSION['cart_csrf_token'])
        || !is_string($_SESSION['cart_csrf_token'])
        || $_SESSION['cart_csrf_token'] === ''
    ) {
        $_SESSION['cart_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['cart_csrf_token'];
}

function cart_set_message($message, $type = 'success')
{
    $_SESSION['cart_message'] = $message;
    $_SESSION['cart_message_type'] = $type;
}

function cart_finish_action($message, $type, $redirectUrl, array $data = [])
{
    if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(array_merge([
            'ok' => $type !== 'error',
            'message' => $message,
            'type' => $type,
        ], $data), JSON_UNESCAPED_UNICODE);
        exit;
    }

    cart_set_message($message, $type);
    redirect($redirectUrl);
}

function cart_require_login()
{
    if (is_logged_in()) {
        return;
    }

    $message = 'Please sign in or create an account to continue.';
    if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'ok' => false,
            'type' => 'error',
            'message' => $message,
            'loginUrl' => app_url('views/login.php'),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $_SESSION['auth_message'] = $message;
    $_SESSION['auth_message_type'] = 'error';
    redirect(app_url('views/login.php'));
}

function cart_guest_items()
{
    if (!isset($_SESSION['inri_guest_cart']) || !is_array($_SESSION['inri_guest_cart'])) {
        $_SESSION['inri_guest_cart'] = [];
    }

    $items = [];
    foreach ($_SESSION['inri_guest_cart'] as $key => $item) {
        if (!is_array($item)) {
            continue;
        }

        $productId = isset($item['product_id']) ? filter_var((string) $item['product_id'], FILTER_VALIDATE_INT) : false;
        $quantity = isset($item['quantity']) ? filter_var((string) $item['quantity'], FILTER_VALIDATE_INT) : false;
        $selectedSize = isset($item['selected_size']) && is_string($item['selected_size'])
            ? trim($item['selected_size'])
            : '';
        $selectedColor = isset($item['selected_color']) && is_string($item['selected_color'])
            ? trim($item['selected_color'])
            : '';

        if ($productId === false || $productId < 1 || $quantity === false || $quantity < 1 || $quantity > 999) {
            continue;
        }

        $selectedSize = $selectedSize === '' ? null : $selectedSize;
        $selectedColor = $selectedColor === '' ? null : $selectedColor;
        $normalizedKey = cart_guest_key($productId, $selectedSize, $selectedColor);
        $items[$normalizedKey] = [
            'product_id' => $productId,
            'selected_size' => $selectedSize,
            'selected_color' => $selectedColor,
            'quantity' => $quantity,
        ];
    }

    $_SESSION['inri_guest_cart'] = $items;
    return $items;
}

function cart_guest_key($productId, $selectedSize, $selectedColor = null)
{
    return (int) $productId . ':' . ($selectedSize === null ? '' : (string) $selectedSize)
        . ':' . ($selectedColor === null ? '' : (string) $selectedColor);
}

function cart_product_details($connection, $productId, $forUpdate = false)
{
    $sql = "SELECT p.product_id, p.product_name, p.product_description, p.price, p.sale_price,
            COALESCE((
                SELECT media.image_path
                FROM inri_images media
                WHERE media.image_section = 'product' AND media.owner_id = p.product_id
                ORDER BY media.is_cover DESC, media.sort_order ASC, media.image_id ASC
                LIMIT 1
            ), p.product_image) AS product_image,
            p.size, p.color, p.stock_quantity, p.status, c.status
        FROM inri_products p
        LEFT JOIN inri_categories c ON c.category_id = p.category_id
        WHERE p.product_id = ?
        LIMIT 1";
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $statement = $connection->prepare($sql);
    $statement->bind_param('i', $productId);
    $statement->execute();
    $statement->bind_result(
        $foundProductId,
        $productName,
        $productDescription,
        $price,
        $salePrice,
        $productImage,
        $productSizes,
        $productColors,
        $stockQuantity,
        $productStatus,
        $categoryStatus
    );
    $found = $statement->fetch();
    $statement->close();

    if (!$found) {
        return null;
    }

    return [
        'product_id' => (int) $foundProductId,
        'product_name' => $productName,
        'product_description' => $productDescription,
        'price' => (float) $price,
        'sale_price' => $salePrice === null ? null : (float) $salePrice,
        'product_image' => $productImage,
        'size' => $productSizes,
        'color' => $productColors,
        'stock_quantity' => (int) $stockQuantity,
        'product_status' => $productStatus,
        'category_status' => $categoryStatus,
    ];
}

function cart_color_is_valid($availableColors, $selectedColor)
{
    $colors = product_color_names($availableColors);
    if (count($colors) === 0) {
        return $selectedColor === null;
    }

    return $selectedColor !== null && in_array($selectedColor, $colors, true);
}

function cart_size_is_valid($availableSizes, $selectedSize)
{
    $sizes = array_values(array_filter(array_map('trim', explode(',', (string) $availableSizes))));
    if (count($sizes) === 0) {
        return $selectedSize === null;
    }

    return $selectedSize !== null && in_array($selectedSize, $sizes, true);
}

function cart_product_is_sellable($product, $selectedSize, $quantity, $selectedColor = null)
{
    return $product !== null
        && $product['product_status'] === 'active'
        && $product['category_status'] === 'active'
        && $product['stock_quantity'] > 0
        && $quantity > 0
        && $quantity <= $product['stock_quantity']
        && cart_size_is_valid($product['size'], $selectedSize)
        && cart_color_is_valid($product['color'] ?? '', $selectedColor);
}

function cart_migrate_guest_items($connection)
{
    if (!is_logged_in()) {
        return;
    }

    $guestItems = cart_guest_items();
    if (count($guestItems) === 0) {
        return;
    }

    $customerId = (int) $_SESSION['customer_id'];
    $connection->begin_transaction();

    try {
        foreach ($guestItems as $item) {
            $selectedSize = $item['selected_size'];
            $selectedColor = $item['selected_color'] ?? null;
            $findStatement = $connection->prepare(
                'SELECT cart_id, quantity FROM inri_cart
                WHERE customer_id = ? AND product_id = ? AND selected_size <=> ? AND selected_color <=> ?
                ORDER BY cart_id LIMIT 1'
            );
            $findStatement->bind_param('iiss', $customerId, $item['product_id'], $selectedSize, $selectedColor);
            $findStatement->execute();
            $findStatement->bind_result($cartId, $existingQuantity);
            $alreadyInCart = $findStatement->fetch();
            $findStatement->close();

            if ($alreadyInCart) {
                $mergedQuantity = min(999, (int) $existingQuantity + $item['quantity']);
                $updateStatement = $connection->prepare(
                    'UPDATE inri_cart SET quantity = ? WHERE cart_id = ? AND customer_id = ?'
                );
                $updateStatement->bind_param('iii', $mergedQuantity, $cartId, $customerId);
                $updateStatement->execute();
                $updateStatement->close();
            } else {
                $insertStatement = $connection->prepare(
                    'INSERT INTO inri_cart (customer_id, product_id, quantity, selected_size, selected_color)
                    VALUES (?, ?, ?, ?, ?)'
                );
                $insertStatement->bind_param(
                    'iiiss',
                    $customerId,
                    $item['product_id'],
                    $item['quantity'],
                    $selectedSize,
                    $selectedColor
                );
                $insertStatement->execute();
                $insertStatement->close();
            }
        }

        $connection->commit();
        unset($_SESSION['inri_guest_cart']);
    } catch (mysqli_sql_exception $exception) {
        $connection->rollback();
        throw $exception;
    }
}

function cart_build_item($product, $quantity, $selectedSize, $cartId = null, $lineKey = null, $selectedColor = null)
{
    $isOnSale = product_is_on_sale($product['price'], $product['sale_price']);
    $unitPrice = product_effective_price($product['price'], $product['sale_price']);
    $isAvailable = cart_product_is_sellable($product, $selectedSize, $quantity, $selectedColor);
    if ($product['product_status'] !== 'active' || $product['category_status'] !== 'active') {
        $availabilityMessage = 'This piece is currently unavailable.';
    } elseif ($product['stock_quantity'] < 1 || $quantity > $product['stock_quantity']) {
        $availabilityMessage = 'The requested quantity is not currently available.';
        $isAvailable = false;
    } elseif (!cart_size_is_valid($product['size'], $selectedSize)) {
        $availabilityMessage = 'This size is no longer available.';
        $isAvailable = false;
    } elseif (!cart_color_is_valid($product['color'] ?? '', $selectedColor)) {
        $availabilityMessage = $selectedColor === null
            ? 'Please remove this piece and add it again with a colour.'
            : 'This colour is no longer available.';
        $isAvailable = false;
    } else {
        $availabilityMessage = '';
    }

    return [
        'cart_id' => $cartId === null ? null : (int) $cartId,
        'line_key' => $lineKey,
        'line_identity' => $cartId === null ? 'guest:' . $lineKey : 'db:' . (int) $cartId,
        'product_id' => $product['product_id'],
        'product_name' => $product['product_name'],
        'product_description' => $product['product_description'],
        'product_image' => $product['product_image'],
        'selected_size' => $selectedSize,
        'selected_color' => $selectedColor,
        'quantity' => (int) $quantity,
        'unit_price' => $unitPrice,
        'original_unit_price' => (float) $product['price'],
        'is_on_sale' => $isOnSale,
        'line_total' => $unitPrice * (int) $quantity,
        'stock_quantity' => $product['stock_quantity'],
        'size' => $product['size'],
        'color' => $product['color'] ?? '',
        'product_status' => $product['product_status'],
        'category_status' => $product['category_status'],
        'is_available' => $isAvailable,
        'availability_message' => $availabilityMessage,
    ];
}

function cart_get_items($connection = null, $forUpdate = false, $migrateGuestItems = true)
{
    $items = [];

    if (!is_logged_in()) {
        $guestCart = cart_guest_items();
        if (count($guestCart) > 0 && $connection === null) {
            $connection = (new Database())->getConnection();
        }

        foreach ($guestCart as $lineKey => $guestItem) {
            $product = cart_product_details($connection, $guestItem['product_id'], $forUpdate);
            if ($product === null) {
                $product = [
                    'product_id' => $guestItem['product_id'],
                    'product_name' => 'Unavailable piece',
                    'product_description' => '',
                    'price' => 0,
                    'sale_price' => null,
                    'product_image' => '',
                    'size' => '',
                    'stock_quantity' => 0,
                    'color' => '',
                    'product_status' => 'inactive',
                    'category_status' => 'inactive',
                ];
            }
            $items[] = cart_build_item(
                $product,
                $guestItem['quantity'],
                $guestItem['selected_size'],
                null,
                $lineKey,
                $guestItem['selected_color'] ?? null
            );
        }
        return $items;
    }

    if ($connection === null) {
        $connection = (new Database())->getConnection();
    }
    if ($migrateGuestItems) {
        cart_migrate_guest_items($connection);
    }

    $sql = "SELECT ic.cart_id, ic.product_id, ic.quantity, ic.selected_size, ic.selected_color,
            p.product_name, p.product_description, p.price, p.sale_price,
            COALESCE((
                SELECT media.image_path
                FROM inri_images media
                WHERE media.image_section = 'product' AND media.owner_id = p.product_id
                ORDER BY media.is_cover DESC, media.sort_order ASC, media.image_id ASC
                LIMIT 1
            ), p.product_image) AS product_image,
            p.size, p.color, p.stock_quantity, p.status, c.status
        FROM inri_cart ic
        INNER JOIN inri_products p ON p.product_id = ic.product_id
        LEFT JOIN inri_categories c ON c.category_id = p.category_id
        WHERE ic.customer_id = ?
        ORDER BY ic.added_at DESC, ic.cart_id DESC";
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $customerId = (int) $_SESSION['customer_id'];
    $statement = $connection->prepare($sql);
    $statement->bind_param('i', $customerId);
    $statement->execute();
    $statement->bind_result(
        $cartId,
        $productId,
        $quantity,
        $selectedSize,
        $selectedColor,
        $productName,
        $productDescription,
        $price,
        $salePrice,
        $productImage,
        $productSizes,
        $productColors,
        $stockQuantity,
        $productStatus,
        $categoryStatus
    );

    while ($statement->fetch()) {
        $product = [
            'product_id' => (int) $productId,
            'product_name' => $productName,
            'product_description' => $productDescription,
            'price' => (float) $price,
            'sale_price' => $salePrice === null ? null : (float) $salePrice,
            'product_image' => $productImage,
            'size' => $productSizes,
            'color' => $productColors,
            'stock_quantity' => (int) $stockQuantity,
            'product_status' => $productStatus,
            'category_status' => $categoryStatus,
        ];
        $items[] = cart_build_item($product, (int) $quantity, $selectedSize, (int) $cartId, null, $selectedColor);
    }
    $statement->close();

    return $items;
}

function cart_items_can_checkout($items)
{
    if (count($items) === 0) {
        return false;
    }

    $quantitiesByProduct = [];
    $stockByProduct = [];
    foreach ($items as $item) {
        if (!$item['is_available']) {
            return false;
        }
        $productId = $item['product_id'];
        $quantitiesByProduct[$productId] = ($quantitiesByProduct[$productId] ?? 0) + $item['quantity'];
        $stockByProduct[$productId] = $item['stock_quantity'];
    }

    foreach ($quantitiesByProduct as $productId => $quantity) {
        if ($quantity > $stockByProduct[$productId]) {
            return false;
        }
    }

    return true;
}

function cart_subtotal($items)
{
    $subtotal = 0;
    foreach ($items as $item) {
        $subtotal += $item['line_total'];
    }
    return $subtotal;
}

/**
 * Remembers what the customer typed at checkout, so a validation error
 * only asks them to fix the wrong field instead of re-entering everything.
 */
function checkout_remember_typed_details()
{
    $read = static function ($name, $maxLength) {
        return isset($_POST[$name]) && is_string($_POST[$name])
            ? substr(trim($_POST[$name]), 0, $maxLength)
            : '';
    };
    $_SESSION['checkout_delivery_draft'] = [
        'first_name' => $read('first_name', 100),
        'last_name' => $read('last_name', 100),
        'customer_email' => $read('customer_email', 191),
        'country' => $read('country', 100),
        'region' => $read('region', 100),
        'address' => $read('address', 500),
        'apartment' => $read('apartment', 200),
        'phone_country_code' => $read('phone_country_code', 8),
        'phone_number' => $read('phone_number', 30),
        'delivery_zone' => $read('delivery_zone', 20),
    ];
    $promo = $read('promo_code', 50);
    if ($promo !== '') {
        $_SESSION['checkout_promo_code'] = $promo;
    }
}

/** Takes the pieces of a paid order out of the bag (account or guest). */
function paystack_remove_order_items_from_cart($connection, $orderId, $customerId)
{
    $details = $connection->prepare(
        'SELECT product_id, selected_size, selected_color, quantity FROM inri_orderdetails WHERE order_id = ?'
    );
    $details->bind_param('i', $orderId);
    $details->execute();
    $details->bind_result($productId, $selectedSize, $selectedColor, $quantity);
    $orderItems = [];
    while ($details->fetch()) {
        $orderItems[] = [
            'product_id' => (int) $productId,
            'selected_size' => $selectedSize,
            'selected_color' => $selectedColor,
            'quantity' => (int) $quantity,
        ];
    }
    $details->close();

    if ($customerId !== null) {
        foreach ($orderItems as $item) {
            $cartLookup = $connection->prepare(
                'SELECT cart_id, quantity FROM inri_cart
                WHERE customer_id = ? AND product_id = ? AND selected_size <=> ? AND selected_color <=> ?
                ORDER BY cart_id LIMIT 1'
            );
            $customerId = (int) $customerId;
            $productId = $item['product_id'];
            $selectedSize = $item['selected_size'];
            $selectedColor = $item['selected_color'];
            $cartLookup->bind_param('iiss', $customerId, $productId, $selectedSize, $selectedColor);
            $cartLookup->execute();
            $cartLookup->bind_result($cartId, $cartQuantity);
            $found = $cartLookup->fetch();
            $cartLookup->close();
            if (!$found) {
                continue;
            }

            if ((int) $cartQuantity > $item['quantity']) {
                $newQuantity = (int) $cartQuantity - $item['quantity'];
                $update = $connection->prepare(
                    'UPDATE inri_cart SET quantity = ? WHERE cart_id = ? AND customer_id = ?'
                );
                $update->bind_param('iii', $newQuantity, $cartId, $customerId);
                $update->execute();
                $update->close();
            } else {
                $delete = $connection->prepare(
                    'DELETE FROM inri_cart WHERE cart_id = ? AND customer_id = ?'
                );
                $delete->bind_param('ii', $cartId, $customerId);
                $delete->execute();
                $delete->close();
            }
        }
        return;
    }

    $guestCart = cart_guest_items();
    foreach ($orderItems as $item) {
        $lineKey = cart_guest_key($item['product_id'], $item['selected_size'], $item['selected_color']);
        if (!isset($guestCart[$lineKey])) {
            continue;
        }
        $remainingQuantity = (int) $guestCart[$lineKey]['quantity'] - $item['quantity'];
        if ($remainingQuantity > 0) {
            $guestCart[$lineKey]['quantity'] = $remainingQuantity;
        } else {
            unset($guestCart[$lineKey]);
        }
    }
    $_SESSION['inri_guest_cart'] = $guestCart;
}
