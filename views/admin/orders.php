<?php
require_once __DIR__ . '/../../core/core.php';
require_once __DIR__ . '/../../core/tracking_helpers.php';
require_admin();

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

$pageTitle = 'Orders — INRI Admin';
$bodyClass = 'interior-page admin-page';
$adminSection = 'orders';
$searchQuery = isset($_GET['q']) && is_string($_GET['q']) ? substr(trim($_GET['q']), 0, 100) : '';
$pageInput = isset($_GET['page']) && is_string($_GET['page']) ? $_GET['page'] : '1';
$requestedPage = filter_var($pageInput, FILTER_VALIDATE_INT);
$currentPage = $requestedPage !== false && $requestedPage > 0 ? $requestedPage : 1;
$pageSize = 25;
$orderCount = 0;
$ordersToFulfill = 0;
$orders = [];
$loadError = false;

try {
    $connection = (new Database())->getConnection();
    $trackingReady = tracking_ensure_schema($connection);
    $trackingColumn = $trackingReady ? 'o.tracking_number' : 'NULL';
    $trackingSearch = $trackingReady ? ' OR o.tracking_number LIKE ?' : '';

    if ($searchQuery !== '') {
        $countStatement = $connection->prepare(
            'SELECT COUNT(*) FROM inri_orders o
            WHERE o.order_number LIKE ? OR o.customer_name LIKE ? OR o.customer_email LIKE ?
            OR EXISTS (SELECT 1 FROM inri_payment ref WHERE ref.order_id = o.order_id AND ref.transaction_reference LIKE ?)'
            . $trackingSearch
        );
        $term = '%' . $searchQuery . '%';
        if ($trackingReady) {
            $countStatement->bind_param('sssss', $term, $term, $term, $term, $term);
        } else {
            $countStatement->bind_param('ssss', $term, $term, $term, $term);
        }
    } else {
        $countStatement = $connection->prepare('SELECT COUNT(*) FROM inri_orders');
    }

    $countStatement->execute();
    $countStatement->bind_result($orderCount);
    $countStatement->fetch();
    $countStatement->close();
    $orderCount = (int) $orderCount;
    $pageCount = max(1, (int) ceil($orderCount / $pageSize));
    $currentPage = min($currentPage, $pageCount);
    $offset = ($currentPage - 1) * $pageSize;

    $fulfillmentResult = $connection->query(
        "SELECT COUNT(*) AS total FROM inri_orders WHERE order_status IN ('pending', 'processing')"
    );
    $ordersToFulfill = (int) $fulfillmentResult->fetch_assoc()['total'];
    $fulfillmentResult->free();

    $orderSql = "SELECT o.order_id, o.order_number, o.customer_name, o.customer_email, o.customer_phone,
            o.delivery_address, o.delivery_apartment, o.delivery_zone, o.delivery_city, o.delivery_region, o.delivery_country,
            o.delivery_fee, o.total_amount, o.discount, o.promo_code, o.currency, o.order_status, o.payment_status, o.created_at,
            pay.transaction_reference, pay.payment_channel, pay.paid_at, {$trackingColumn} AS tracking_number
        FROM inri_orders o
        LEFT JOIN inri_payment pay ON pay.payment_id = (
            SELECT latest.payment_id FROM inri_payment latest
            WHERE latest.order_id = o.order_id
            ORDER BY (latest.payment_status = 'successful') DESC, latest.payment_id DESC
            LIMIT 1
        )";
    if ($searchQuery !== '') {
        $orderSql .= ' WHERE o.order_number LIKE ? OR o.customer_name LIKE ? OR o.customer_email LIKE ?
            OR EXISTS (SELECT 1 FROM inri_payment ref WHERE ref.order_id = o.order_id AND ref.transaction_reference LIKE ?)'
            . $trackingSearch;
        $orderSql .= ' ORDER BY o.created_at DESC LIMIT ? OFFSET ?';
        $orderStatement = $connection->prepare($orderSql);
        if ($trackingReady) {
            $orderStatement->bind_param('sssssii', $term, $term, $term, $term, $term, $pageSize, $offset);
        } else {
            $orderStatement->bind_param('ssssii', $term, $term, $term, $term, $pageSize, $offset);
        }
    } else {
        $orderSql .= ' ORDER BY o.created_at DESC LIMIT ? OFFSET ?';
        $orderStatement = $connection->prepare($orderSql);
        $orderStatement->bind_param('ii', $pageSize, $offset);
    }

    $orderStatement->execute();
    $orderStatement->bind_result(
        $orderId,
        $orderNumber,
        $customerName,
        $customerEmail,
        $customerPhone,
        $deliveryAddress,
        $deliveryApartment,
        $deliveryZone,
        $deliveryCity,
        $deliveryRegion,
        $deliveryCountry,
        $deliveryFee,
        $totalAmount,
        $discount,
        $promoCode,
        $currency,
        $orderStatus,
        $paymentStatus,
        $createdAt,
        $paymentReference,
        $paymentChannel,
        $paidAt,
        $trackingNumber
    );
    while ($orderStatement->fetch()) {
        $orders[] = [
            'order_id' => (int) $orderId,
            'order_number' => $orderNumber,
            'customer_name' => $customerName,
            'customer_email' => $customerEmail,
            'customer_phone' => $customerPhone,
            'delivery_address' => $deliveryAddress,
            'delivery_apartment' => $deliveryApartment,
            'delivery_zone' => $deliveryZone,
            'delivery_city' => $deliveryCity,
            'delivery_region' => $deliveryRegion,
            'delivery_country' => $deliveryCountry,
            'delivery_fee' => (float) $deliveryFee,
            'total_amount' => (float) $totalAmount,
            'discount' => (float) $discount,
            'promo_code' => $promoCode,
            'currency' => $currency,
            'order_status' => $orderStatus,
            'payment_status' => $paymentStatus,
            'created_at' => $createdAt,
            'payment_reference' => $paymentReference,
            'payment_channel' => $paymentChannel,
            'paid_at' => $paidAt,
            'tracking_number' => $trackingNumber,
            'items' => [],
            'item_count' => 0,
        ];
    }
    $orderStatement->close();

    $orderIndexById = [];
    foreach ($orders as $index => $order) {
        $orderIndexById[$order['order_id']] = $index;
    }
    if (count($orderIndexById) > 0) {
        $orderIds = array_keys($orderIndexById);
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $itemStatement = $connection->prepare(
            "SELECT d.order_id, d.product_id, d.product_name, d.sku, d.selected_size, d.selected_color, d.unit_price, d.quantity, d.line_total,
                COALESCE((
                    SELECT media.image_path
                    FROM inri_images media
                    WHERE media.image_section = 'product' AND media.owner_id = d.product_id
                    ORDER BY media.is_cover DESC, media.sort_order ASC, media.image_id ASC
                    LIMIT 1
                ), p.product_image) AS product_image
            FROM inri_orderdetails d
            LEFT JOIN inri_products p ON p.product_id = d.product_id
            WHERE d.order_id IN ($placeholders)
            ORDER BY d.orderdetail_id"
        );
        $itemStatement->bind_param(str_repeat('i', count($orderIds)), ...$orderIds);
        $itemStatement->execute();
        $itemStatement->bind_result(
            $itemOrderId,
            $itemProductId,
            $itemName,
            $itemSku,
            $itemSize,
            $itemColor,
            $itemUnitPrice,
            $itemQuantity,
            $itemLineTotal,
            $itemImage
        );
        while ($itemStatement->fetch()) {
            $index = $orderIndexById[(int) $itemOrderId];
            $orders[$index]['items'][] = [
                'product_id' => $itemProductId === null ? null : (int) $itemProductId,
                'product_name' => $itemName,
                'sku' => $itemSku,
                'selected_size' => $itemSize,
                'selected_color' => $itemColor,
                'unit_price' => (float) $itemUnitPrice,
                'quantity' => (int) $itemQuantity,
                'line_total' => (float) $itemLineTotal,
                'product_image' => $itemImage,
            ];
            $orders[$index]['item_count'] += (int) $itemQuantity;
        }
        $itemStatement->close();
    }
} catch (mysqli_sql_exception $exception) {
    error_log('INRI admin order list failed: ' . $exception->getMessage());
    http_response_code(503);
    $loadError = true;
    $pageCount = 1;
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$adminMessage = $_SESSION['admin_message'] ?? '';
$adminMessageType = $_SESSION['admin_message_type'] ?? 'error';
unset($_SESSION['admin_message'], $_SESSION['admin_message_type']);
$pageUrl = static function ($page) use ($searchQuery) {
    $path = 'views/admin/orders.php?page=' . (int) $page;
    if ($searchQuery !== '') {
        $path .= '&q=' . rawurlencode($searchQuery);
    }
    return app_url($path);
};

include __DIR__ . '/../layout/header.php';
?>

<main class="admin-main">
    <header class="admin-heading">
        <p class="eyebrow">INRI / ADMINISTRATION</p>
        <h1>ORDERS</h1>
        <p>Review purchases, payment status, and delivery details.</p>
    </header>

    <?php include __DIR__ . '/admin_navigation.php'; ?>

    <?php if ($adminMessage !== ''): ?>
        <p class="admin-message admin-message--<?php echo $escape($adminMessageType); ?>" role="status"><?php echo $escape($adminMessage); ?></p>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="admin-message admin-message--error" role="alert">Orders could not be loaded. Check the database connection.</div>
    <?php else: ?>
        <section class="admin-order-toolbar" aria-label="Order list overview">
            <div class="admin-customer-count">
                <span>ORDERS FOUND</span>
                <strong><?php echo number_format($orderCount); ?></strong>
            </div>
            <div class="admin-customer-count">
                <span>TO FULFILL</span>
                <strong><?php echo number_format($ordersToFulfill); ?></strong>
            </div>
            <form class="admin-customer-search" method="get" action="<?php echo $escape(app_url('views/admin/orders.php')); ?>">
                <label class="visually-hidden" for="order-search">Search orders</label>
                <input id="order-search" name="q" type="search" maxlength="100" value="<?php echo $escape($searchQuery); ?>" placeholder="SEARCH ORDER, CUSTOMER, PAYMENT REF OR TRACKING NO.">
                <button type="submit">SEARCH</button>
            </form>
        </section>

        <?php if (count($orders) === 0): ?>
            <p class="admin-empty">
                <?php echo $searchQuery === '' ? 'No orders have been placed yet.' : 'No orders match that search.'; ?>
            </p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-data-table admin-orders-table">
                    <thead>
                        <tr>
                            <th scope="col">ORDER</th>
                            <th scope="col">CUSTOMER</th>
                            <th scope="col">TOTAL</th>
                            <th scope="col">ORDER STATUS</th>
                            <th scope="col">PAYMENT</th>
                            <th scope="col">FULFILLMENT</th>
                            <th scope="col">DELIVERY</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orders as $order): ?>
                            <?php
                            $orderTimestamp = strtotime($order['created_at']);
                            $orderDate = $orderTimestamp === false ? '' : date('M j, Y', $orderTimestamp);
                            $deliveryLocation = array_filter([
                                $order['delivery_city'],
                                $order['delivery_region'],
                                $order['delivery_country'],
                            ], static function ($part) {
                                return $part !== null && $part !== '';
                            });
                            $nextStatuses = [
                                'pending' => ['processing'],
                                'processing' => ['shipped'],
                                'shipped' => ['delivered'],
                            ][$order['order_status']] ?? [];
                            ?>
                            <tr>
                                <td>
                                    <a class="admin-order-number-link" href="<?php echo $escape(app_url('views/admin/order_details.php?order=' . rawurlencode($order['order_number']))); ?>">
                                        <strong><?php echo $escape($order['order_number']); ?></strong>
                                        <small>VIEW FULL DETAILS →</small>
                                    </a>
                                    <?php if (!empty($order['tracking_number'])): ?>
                                        <small>Tracking: <?php echo $escape($order['tracking_number']); ?></small>
                                    <?php endif; ?>
                                    <small><?php echo $escape($orderDate); ?></small>
                                </td>
                                <td>
                                    <strong><?php echo $escape($order['customer_name']); ?></strong>
                                    <small><?php echo $escape($order['customer_email']); ?></small>
                                    <small><?php echo $escape($order['customer_phone'] ?: 'No phone provided'); ?></small>
                                </td>
                                <td>
                                    <?php echo $escape($order['currency']); ?> <?php echo number_format($order['total_amount'], 2); ?>
                                    <?php if ($order['promo_code'] !== null && $order['promo_code'] !== ''): ?>
                                        <small><?php echo $escape($order['promo_code']); ?> · <?php echo $escape($order['currency']); ?> <?php echo number_format($order['discount'], 2); ?> off</small>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo $escape(ucfirst($order['order_status'])); ?></td>
                                <td>
                                    <span class="admin-payment-status admin-payment-status--<?php echo $escape($order['payment_status']); ?>"><?php echo $escape(strtoupper($order['payment_status'])); ?></span>
                                    <?php if ($order['payment_reference'] !== null && $order['payment_reference'] !== ''): ?>
                                        <small>Ref: <?php echo $escape($order['payment_reference']); ?></small>
                                    <?php endif; ?>
                                    <?php if ($order['payment_channel'] !== null && $order['payment_channel'] !== ''): ?>
                                        <small>Paystack · <?php echo $escape(str_replace('_', ' ', $order['payment_channel'])); ?></small>
                                    <?php endif; ?>
                                    <?php if ($order['paid_at'] !== null): ?>
                                        <?php $paidTimestamp = strtotime($order['paid_at']); ?>
                                        <small>Paid <?php echo $escape($paidTimestamp === false ? '' : date('M j, Y g:i A', $paidTimestamp)); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($order['payment_status'] === 'paid' && count($nextStatuses) > 0): ?>
                                        <form class="admin-order-status-form" method="post" action="<?php echo $escape(app_url('actions/update_order_status_action.php')); ?>">
                                            <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                                            <input type="hidden" name="order_number" value="<?php echo $escape($order['order_number']); ?>">
                                            <input type="hidden" name="return_page" value="<?php echo $currentPage; ?>">
                                            <input type="hidden" name="return_query" value="<?php echo $escape($searchQuery); ?>">
                                            <label class="visually-hidden" for="order-status-<?php echo $order['order_id']; ?>">Next status for <?php echo $escape($order['order_number']); ?></label>
                                            <select id="order-status-<?php echo $order['order_id']; ?>" name="order_status" required>
                                                <?php foreach ($nextStatuses as $nextStatus): ?>
                                                    <option value="<?php echo $escape($nextStatus); ?>"><?php echo $escape(ucfirst($nextStatus)); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit">UPDATE</button>
                                        </form>
                                    <?php else: ?>
                                        <small><?php echo $order['order_status'] === 'delivered' ? 'COMPLETE' : 'NOT AVAILABLE'; ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <details class="admin-delivery-details">
                                        <summary>VIEW ADDRESS</summary>
                                        <address>
                                            <?php echo nl2br($escape($order['delivery_address'])); ?>
                                            <?php if ($order['delivery_apartment'] !== null && $order['delivery_apartment'] !== ''): ?>
                                                <br><?php echo $escape($order['delivery_apartment']); ?>
                                            <?php endif; ?>
                                            <?php if (count($deliveryLocation) > 0): ?>
                                                <br><?php echo $escape(implode(', ', $deliveryLocation)); ?>
                                            <?php endif; ?>
                                            <?php if ($order['delivery_zone'] !== null && $order['delivery_zone'] !== ''): ?>
                                                <br><?php echo $escape($order['delivery_zone']); ?> · GHS <?php echo number_format($order['delivery_fee'], 2); ?>
                                            <?php else: ?>
                                                <br>International · DHL shipping paid separately
                                            <?php endif; ?>
                                        </address>
                                    </details>
                                </td>
                            </tr>
                            <tr class="admin-order-items-row">
                                <td colspan="7">
                                    <?php if (count($order['items']) === 0): ?>
                                        <small>No item details were recorded for this order.</small>
                                    <?php else: ?>
                                        <p class="admin-order-items-heading">
                                            ITEMS ORDERED · <?php echo number_format($order['item_count']); ?> <?php echo $order['item_count'] === 1 ? 'PIECE' : 'PIECES'; ?>
                                        </p>
                                        <ul class="admin-order-items">
                                            <?php foreach ($order['items'] as $item): ?>
                                                <?php $itemImagePath = trim((string) $item['product_image']); ?>
                                                <li>
                                                    <span class="admin-order-item-image">
                                                        <?php if ($itemImagePath !== ''): ?>
                                                            <img src="<?php echo $escape(app_url($itemImagePath)); ?>" alt="<?php echo $escape($item['product_name']); ?>" loading="lazy">
                                                        <?php endif; ?>
                                                    </span>
                                                    <span class="admin-order-item-copy">
                                                        <strong><?php echo $escape($item['product_name']); ?></strong>
                                                        <?php if ($item['selected_size'] !== null && $item['selected_size'] !== ''): ?>
                                                            <small>Size: <?php echo $escape($item['selected_size']); ?></small>
                                                        <?php endif; ?>
                                                        <?php if ($item['selected_color'] !== null && $item['selected_color'] !== ''): ?>
                                                            <small>Colour: <?php echo $escape($item['selected_color']); ?></small>
                                                        <?php endif; ?>
                                                        <?php if ($item['sku'] !== null && $item['sku'] !== ''): ?>
                                                            <small>SKU: <?php echo $escape($item['sku']); ?></small>
                                                        <?php endif; ?>
                                                    </span>
                                                    <span class="admin-order-item-qty">× <?php echo (int) $item['quantity']; ?></span>
                                                    <span class="admin-order-item-price">
                                                        <strong><?php echo $escape($order['currency']); ?> <?php echo number_format($item['line_total'], 2); ?></strong>
                                                        <small><?php echo $escape($order['currency']); ?> <?php echo number_format($item['unit_price'], 2); ?> each</small>
                                                    </span>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <nav class="admin-pagination" aria-label="Order list pages">
                <span>PAGE <?php echo $currentPage; ?> OF <?php echo $pageCount; ?></span>
                <div>
                    <?php if ($currentPage > 1): ?>
                        <a href="<?php echo $escape($pageUrl($currentPage - 1)); ?>">PREVIOUS</a>
                    <?php endif; ?>
                    <?php if ($currentPage < $pageCount): ?>
                        <a href="<?php echo $escape($pageUrl($currentPage + 1)); ?>">NEXT</a>
                    <?php endif; ?>
                </div>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>
