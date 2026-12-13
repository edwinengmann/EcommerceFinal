<?php
require_once __DIR__ . '/../core/cart_helpers.php';

cart_require_login();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(app_url('views/all_products.php'));
}

$productIdValue = isset($_POST['product_id']) && is_string($_POST['product_id'])
    ? $_POST['product_id']
    : '';
$productId = filter_var($productIdValue, FILTER_VALIDATE_INT);
$returnUrl = $productId !== false && $productId > 0
    ? app_url('views/single_product.php?id=' . $productId)
    : app_url('views/all_products.php');
$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
$expectedToken = $_SESSION['cart_csrf_token'] ?? '';

if (!is_string($expectedToken) || $expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    cart_finish_action('Your session expired. Please try adding the piece again.', 'error', $returnUrl);
}

$sizeValue = isset($_POST['selected_size']) && is_string($_POST['selected_size'])
    ? trim($_POST['selected_size'])
    : '';
$selectedSize = $sizeValue === '' ? null : $sizeValue;
$colorValue = isset($_POST['selected_color']) && is_string($_POST['selected_color'])
    ? trim($_POST['selected_color'])
    : '';
$selectedColor = $colorValue === '' ? null : substr($colorValue, 0, 60);
$quantityValue = isset($_POST['quantity']) && is_string($_POST['quantity'])
    ? $_POST['quantity']
    : '';
$quantity = filter_var($quantityValue, FILTER_VALIDATE_INT);

if ($productId === false || $productId < 1 || $quantity === false || $quantity < 1 || $quantity > 99) {
    cart_finish_action('Choose a valid quantity and try again.', 'error', $returnUrl);
}

$connection = null;
$transactionStarted = false;
try {
    $connection = (new Database())->getConnection();
    if (is_logged_in()) {
        cart_migrate_guest_items($connection);
    }

    $connection->begin_transaction();
    $transactionStarted = true;
    $product = cart_product_details($connection, $productId, true);
    if (!cart_product_is_sellable($product, $selectedSize, $quantity, $selectedColor)) {
        $connection->rollback();
        $transactionStarted = false;
        $problem = 'This piece, size, or quantity is not currently available.';
        if ($product !== null && !cart_size_is_valid($product['size'], $selectedSize)) {
            $problem = $selectedSize === null ? 'Please choose a size.' : 'That size is not available for this piece.';
        } elseif ($product !== null && !cart_color_is_valid($product['color'] ?? '', $selectedColor)) {
            $problem = $selectedColor === null ? 'Please choose a colour.' : 'That colour is not available for this piece.';
        }
        cart_finish_action($problem, 'error', $returnUrl);
    }

    if (is_logged_in()) {
        $customerId = (int) $_SESSION['customer_id'];
        $findStatement = $connection->prepare(
            'SELECT cart_id, quantity, selected_size, selected_color FROM inri_cart
            WHERE customer_id = ? AND product_id = ?
            ORDER BY cart_id FOR UPDATE'
        );
        $findStatement->bind_param('ii', $customerId, $productId);
        $findStatement->execute();
        $findStatement->bind_result($foundCartId, $foundQuantity, $foundSize, $foundColor);
        $existingProductQuantity = 0;
        $cartId = null;
        $existingQuantity = 0;
        while ($findStatement->fetch()) {
            $existingProductQuantity += (int) $foundQuantity;
            if (
                $cartId === null
                && $foundSize === $selectedSize
                && $foundColor === $selectedColor
            ) {
                $cartId = (int) $foundCartId;
                $existingQuantity = (int) $foundQuantity;
            }
        }
        $findStatement->close();

        $newQuantity = $existingQuantity + $quantity;
        if ($existingProductQuantity + $quantity > $product['stock_quantity']) {
            $connection->rollback();
            $transactionStarted = false;
            cart_finish_action('That quantity is not currently available.', 'error', $returnUrl);
        }

        if ($cartId !== null) {
            $updateStatement = $connection->prepare(
                'UPDATE inri_cart SET quantity = ? WHERE cart_id = ? AND customer_id = ?'
            );
            $updateStatement->bind_param('iii', $newQuantity, $cartId, $customerId);
            $updateStatement->execute();
            $updateStatement->close();
        } else {
            $insertStatement = $connection->prepare(
                'INSERT INTO inri_cart (customer_id, product_id, quantity, selected_size, selected_color)
                VALUES (?, ?, ?, ?, ?)'
            );
            $insertStatement->bind_param('iiiss', $customerId, $productId, $quantity, $selectedSize, $selectedColor);
            $insertStatement->execute();
            $insertStatement->close();
        }
    } else {
        $guestCart = cart_guest_items();
        $lineKey = cart_guest_key($productId, $selectedSize, $selectedColor);
        $existingQuantity = isset($guestCart[$lineKey]) ? (int) $guestCart[$lineKey]['quantity'] : 0;
        $existingProductQuantity = 0;
        foreach ($guestCart as $guestItem) {
            if ($guestItem['product_id'] === $productId) {
                $existingProductQuantity += $guestItem['quantity'];
            }
        }
        $newQuantity = $existingQuantity + $quantity;
        if ($existingProductQuantity + $quantity > $product['stock_quantity']) {
            $connection->rollback();
            $transactionStarted = false;
            cart_finish_action('That quantity is not currently available.', 'error', $returnUrl);
        }

        $guestCart[$lineKey] = [
            'product_id' => $productId,
            'selected_size' => $selectedSize,
            'selected_color' => $selectedColor,
            'quantity' => $newQuantity,
        ];
    }

    $connection->commit();
    $transactionStarted = false;
    if (!is_logged_in()) {
        $_SESSION['inri_guest_cart'] = $guestCart;
    }
    cart_finish_action('Piece added to your bag.', 'success', app_url('views/cart.php'));
} catch (mysqli_sql_exception $exception) {
    if ($transactionStarted && $connection !== null) {
        $connection->rollback();
    }
    error_log('INRI add-to-cart failed: ' . $exception->getMessage());
    cart_finish_action('Your bag is temporarily unavailable. Please try again later.', 'error', $returnUrl);
}