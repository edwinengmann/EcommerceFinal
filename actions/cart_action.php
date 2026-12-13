// AI DECLARATION
// My Contribution: 65%
// AI Contribution: 35%


<?php
require_once __DIR__ . '/../core/cart_helpers.php';

cart_require_login();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(app_url('views/cart.php'));
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
$expectedToken = $_SESSION['cart_csrf_token'] ?? '';
if (!is_string($expectedToken) || $expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    cart_finish_action('Your session expired. Please refresh your bag and try again.', 'error', app_url('views/cart.php'));
}

$action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
$removeLine = isset($_POST['remove_line']) && is_string($_POST['remove_line'])
    ? $_POST['remove_line']
    : '';
$isRemoval = $removeLine !== '';
if (!$isRemoval && !in_array($action, ['update', 'checkout'], true)) {
    cart_finish_action('That bag action is not valid.', 'error', app_url('views/cart.php'));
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
    $currentItems = cart_get_items($connection, true, false);
    $itemsByIdentity = [];
    foreach ($currentItems as $item) {
        $itemsByIdentity[$item['line_identity']] = $item;
    }

    if ($isRemoval) {
        if (!isset($itemsByIdentity[$removeLine])) {
            $connection->rollback();
            $transactionStarted = false;
            cart_finish_action('That piece is no longer in your bag.', 'error', app_url('views/cart.php'));
        }

        $itemToRemove = $itemsByIdentity[$removeLine];
        if (is_logged_in()) {
            $customerId = (int) $_SESSION['customer_id'];
            $deleteStatement = $connection->prepare(
                'DELETE FROM inri_cart WHERE cart_id = ? AND customer_id = ?'
            );
            $deleteStatement->bind_param('ii', $itemToRemove['cart_id'], $customerId);
            $deleteStatement->execute();
            $deleteStatement->close();
        } else {
            $guestCart = cart_guest_items();
            unset($guestCart[$itemToRemove['line_key']]);
        }

        $connection->commit();
        $transactionStarted = false;
        if (!is_logged_in()) {
            $_SESSION['inri_guest_cart'] = $guestCart;
        }
        $remainingItems = array_values(array_filter(
            $currentItems,
            static function ($item) use ($removeLine) {
                return $item['line_identity'] !== $removeLine;
            }
        ));
        cart_finish_action('Piece removed from your bag.', 'success', app_url('views/cart.php'), [
            'removedLine' => $removeLine,
            'itemCount' => count($remainingItems),
            'subtotal' => cart_subtotal($remainingItems),
        ]);
    }

    $submittedItems = isset($_POST['items']) && is_array($_POST['items']) ? $_POST['items'] : [];
    if (count($submittedItems) !== count($currentItems)) {
        $connection->rollback();
        $transactionStarted = false;
        cart_finish_action('Your bag changed. Refresh it before continuing.', 'error', app_url('views/cart.php'));
    }

    $quantitiesByIdentity = [];
    foreach ($submittedItems as $submittedItem) {
        if (!is_array($submittedItem) || !isset($submittedItem['identity'], $submittedItem['quantity'])) {
            $connection->rollback();
            $transactionStarted = false;
            cart_finish_action('One or more quantities could not be updated.', 'error', app_url('views/cart.php'));
        }

        $identity = is_string($submittedItem['identity']) ? $submittedItem['identity'] : '';
        $quantityValue = is_string($submittedItem['quantity']) ? $submittedItem['quantity'] : '';
        $quantity = filter_var($quantityValue, FILTER_VALIDATE_INT);
        if (
            $identity === ''
            || !isset($itemsByIdentity[$identity])
            || isset($quantitiesByIdentity[$identity])
            || $quantity === false
            || $quantity < 1
            || $quantity > 999
        ) {
            $connection->rollback();
            $transactionStarted = false;
            cart_finish_action('Choose a valid quantity for each piece.', 'error', app_url('views/cart.php'));
        }
        $quantitiesByIdentity[$identity] = $quantity;
    }

    if (count($quantitiesByIdentity) !== count($currentItems)) {
        $connection->rollback();
        $transactionStarted = false;
        cart_finish_action('Your bag changed. Refresh it before continuing.', 'error', app_url('views/cart.php'));
    }

    $updatedItems = [];
    $quantitiesByProduct = [];
    $stockByProduct = [];
    foreach ($currentItems as $item) {
        $quantity = $quantitiesByIdentity[$item['line_identity']];
        if (!cart_product_is_sellable($item, $item['selected_size'], $quantity, $item['selected_color'] ?? null)) {
            $connection->rollback();
            $transactionStarted = false;
            cart_finish_action('A piece, size, colour, or quantity is no longer available. Review your bag.', 'error', app_url('views/cart.php'));
        }

        $item['quantity'] = $quantity;
        $item['line_total'] = $item['unit_price'] * $quantity;
        $item['is_available'] = true;
        $updatedItems[] = $item;
        $productId = $item['product_id'];
        $quantitiesByProduct[$productId] = ($quantitiesByProduct[$productId] ?? 0) + $quantity;
        $stockByProduct[$productId] = $item['stock_quantity'];
    }

    foreach ($quantitiesByProduct as $productId => $totalQuantity) {
        if ($totalQuantity > $stockByProduct[$productId]) {
            $connection->rollback();
            $transactionStarted = false;
            cart_finish_action('The requested quantity is not currently available. Review your bag.', 'error', app_url('views/cart.php'));
        }
    }

    if ($action === 'checkout' && !cart_items_can_checkout($updatedItems)) {
        $connection->rollback();
        $transactionStarted = false;
        cart_finish_action('Review unavailable pieces and quantities before checkout.', 'error', app_url('views/cart.php'));
    }

    if (is_logged_in()) {
        $customerId = (int) $_SESSION['customer_id'];
        $updateStatement = $connection->prepare(
            'UPDATE inri_cart SET quantity = ? WHERE cart_id = ? AND customer_id = ?'
        );
        foreach ($updatedItems as $item) {
            $updateStatement->bind_param('iii', $item['quantity'], $item['cart_id'], $customerId);
            $updateStatement->execute();
        }
        $updateStatement->close();
    } else {
        $guestCart = cart_guest_items();
        foreach ($updatedItems as $item) {
            $guestCart[$item['line_key']]['quantity'] = $item['quantity'];
        }
    }

    $connection->commit();
    $transactionStarted = false;
    if (!is_logged_in()) {
        $_SESSION['inri_guest_cart'] = $guestCart;
    }

    if ($action === 'checkout') {
        redirect(app_url('views/checkout.php'));
    }

    $updatedQuantities = [];
    foreach ($updatedItems as $item) {
        $updatedQuantities[$item['line_identity']] = $item['quantity'];
    }
    cart_finish_action('Your bag has been updated.', 'success', app_url('views/cart.php'), [
        'quantities' => $updatedQuantities,
        'itemCount' => count($updatedItems),
        'subtotal' => cart_subtotal($updatedItems),
    ]);
} catch (mysqli_sql_exception $exception) {
    if ($transactionStarted && $connection !== null) {
        $connection->rollback();
    }
    error_log('INRI cart update failed: ' . $exception->getMessage());
    cart_finish_action('Your bag could not be updated. Please try again later.', 'error', app_url('views/cart.php'));
}
