<?php
require_once __DIR__ . '/../core/wishlist_helpers.php';

$returnTo = isset($_POST['return_to']) && is_string($_POST['return_to'])
    ? $_POST['return_to']
    : 'shop';
$productIdValue = isset($_POST['product_id']) && is_string($_POST['product_id'])
    ? $_POST['product_id']
    : '';
$productId = filter_var($productIdValue, FILTER_VALIDATE_INT);
$action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
$returnPath = 'views/all_products.php';
if ($returnTo === 'wishlist') {
    $returnPath = 'views/wishlist.php';
} elseif ($returnTo === 'product' && $productId !== false && $productId > 0) {
    $returnPath = 'views/single_product.php?id=' . $productId;
}
$returnUrl = app_url($returnPath);
$finishAction = static function ($message, $type = 'success') use ($returnUrl, &$productId) {
    if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'ok' => $type !== 'error',
            'message' => $message,
            'type' => $type,
            'isInWishlist' => $productId !== false && in_array($productId, wishlist_product_ids(), true),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    wishlist_set_message($message, $type);
    redirect($returnUrl);
};

if (!is_logged_in()) {
    $message = 'Please sign in or create an account to use your wishlist.';
    if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'ok' => false,
            'message' => $message,
            'type' => 'error',
            'isInWishlist' => false,
            'loginUrl' => app_url('views/login.php'),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $_SESSION['auth_message'] = $message;
    $_SESSION['auth_message_type'] = 'error';
    redirect(app_url('views/login.php'));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(app_url('views/all_products.php'));
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
$expectedToken = $_SESSION['wishlist_csrf_token'] ?? '';
if (!is_string($expectedToken) || $expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    $finishAction('Your session expired. Please try again.', 'error');
}

if ($productId === false || $productId < 1 || !in_array($action, ['add', 'remove'], true)) {
    $finishAction('That wishlist action is not valid.', 'error');
}

if ($action === 'add') {
    try {
        $database = new Database();
        $statement = $database->getConnection()->prepare(
            "SELECT p.product_id
            FROM inri_products p
            INNER JOIN inri_categories c ON c.category_id = p.category_id
            WHERE p.product_id = ? AND p.status = 'active' AND c.status = 'active'
            LIMIT 1"
        );
        $statement->bind_param('i', $productId);
        $statement->execute();
        $statement->bind_result($availableProductId);
        $productIsAvailable = $statement->fetch();
        $statement->close();

        if (!$productIsAvailable) {
            $finishAction('This piece is no longer available to save.', 'error');
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI wishlist lookup failed: ' . $exception->getMessage());
        $finishAction('Your wishlist is temporarily unavailable. Please try again later.', 'error');
    }
}

$productIds = wishlist_product_ids();
if ($action === 'add') {
    if (in_array($productId, $productIds, true)) {
        $finishAction('This piece is already in your wishlist.');
    } else {
        $productIds[] = $productId;
        wishlist_store_product_ids($productIds);
        $finishAction('Piece added to your wishlist.');
    }
} else {
    $remainingIds = array_values(array_filter(
        $productIds,
        static function ($savedProductId) use ($productId) {
            return $savedProductId !== $productId;
        }
    ));
    wishlist_store_product_ids($remainingIds);
    $finishAction('Piece removed from your wishlist.');
}
