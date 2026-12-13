<?php
require_once __DIR__ . '/../core/admin_helpers.php';
require_once __DIR__ . '/../core/tracking_helpers.php';

$returnPageValue = isset($_POST['return_page']) && is_string($_POST['return_page'])
    ? $_POST['return_page']
    : '1';
$returnPage = filter_var($returnPageValue, FILTER_VALIDATE_INT);
$returnPage = $returnPage !== false && $returnPage > 0 && $returnPage <= 100000 ? $returnPage : 1;
$returnQuery = isset($_POST['return_query']) && is_string($_POST['return_query'])
    ? substr(trim($_POST['return_query']), 0, 100)
    : '';
$destination = 'views/admin/orders.php?page=' . $returnPage;
if ($returnQuery !== '') {
    $destination .= '&q=' . rawurlencode($returnQuery);
}

$orderNumber = isset($_POST['order_number']) && is_string($_POST['order_number'])
    ? trim($_POST['order_number'])
    : '';
if (
    isset($_POST['return_to'])
    && $_POST['return_to'] === 'details'
    && preg_match('/\A[A-Za-z0-9._-]{1,50}\z/', $orderNumber)
) {
    $destination = 'views/admin/order_details.php?order=' . rawurlencode($orderNumber);
}
admin_require_post($destination);
$nextStatus = isset($_POST['order_status']) && is_string($_POST['order_status'])
    ? $_POST['order_status']
    : '';

if (
    $orderNumber === ''
    || strlen($orderNumber) > 50
    || !preg_match('/\A[A-Za-z0-9._-]+\z/', $orderNumber)
    || !in_array($nextStatus, ['processing', 'shipped', 'delivered'], true)
) {
    admin_redirect_message('Choose a valid order and fulfillment status.', 'error', $destination);
}

$connection = null;
$transactionStarted = false;
try {
    $connection = (new Database())->getConnection();
    $trackingReady = tracking_ensure_schema($connection);
    $connection->begin_transaction();
    $transactionStarted = true;

    $lookup = $connection->prepare(
        'SELECT order_id, order_status, payment_status FROM inri_orders WHERE order_number = ? FOR UPDATE'
    );
    $lookup->bind_param('s', $orderNumber);
    $lookup->execute();
    $lookup->bind_result($orderId, $currentStatus, $paymentStatus);
    $orderFound = $lookup->fetch();
    $lookup->close();
    if (!$orderFound) {
        throw new InvalidArgumentException('That order could not be found.');
    }
    if ($paymentStatus !== 'paid') {
        throw new InvalidArgumentException('Only paid orders can move through fulfillment.');
    }

    $allowedTransitions = [
        'pending' => ['processing'],
        'processing' => ['shipped'],
        'shipped' => ['delivered'],
    ];
    if (!in_array($nextStatus, $allowedTransitions[$currentStatus] ?? [], true)) {
        throw new InvalidArgumentException('That fulfillment update is not available for this order.');
    }

    $update = $connection->prepare(
        'UPDATE inri_orders SET order_status = ? WHERE order_number = ? AND payment_status = \'paid\''
    );
    $update->bind_param('ss', $nextStatus, $orderNumber);
    $update->execute();
    $updated = $update->affected_rows === 1;
    $update->close();
    if (!$updated) {
        throw new InvalidArgumentException('The order status did not change. Refresh the orders list and try again.');
    }

    $eventId = null;
    if ($trackingReady) {
        $adminId = isset($_SESSION['customer_id']) ? (int) $_SESSION['customer_id'] : null;
        $eventId = tracking_add_event($connection, (int) $orderId, $nextStatus, null, null, $adminId);
    }

    $connection->commit();
    $transactionStarted = false;

    $message = 'Order fulfillment status updated.';
    if ($eventId !== null) {
        try {
            tracking_assign_number($connection, (int) $orderId);
            $message .= tracking_send_update_email($connection, (int) $orderId, $eventId)
                ? ' The customer has been emailed.'
                : ' (No email was sent; check core/mail_config.php.)';
        } catch (Throwable $exception) {
            error_log('INRI tracking email after status update failed: ' . $exception->getMessage());
        }
    }
    $connection->close();
    admin_redirect_message($message, 'success', $destination);
} catch (InvalidArgumentException $exception) {
    if ($transactionStarted && $connection instanceof mysqli) {
        $connection->rollback();
    }
    if ($connection instanceof mysqli) {
        $connection->close();
    }
    admin_redirect_message($exception->getMessage(), 'error', $destination);
} catch (mysqli_sql_exception $exception) {
    if ($transactionStarted && $connection instanceof mysqli) {
        $connection->rollback();
    }
    if ($connection instanceof mysqli) {
        $connection->close();
    }
    error_log('INRI order fulfillment update failed: ' . $exception->getMessage());
    admin_redirect_message('The order status could not be updated. Please try again later.', 'error', $destination);
}
