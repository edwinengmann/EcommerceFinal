// AI DECLARATION
// My Contribution: 65%
// AI Contribution: 35%


<?php
require_once __DIR__ . '/../../core/core.php';
require_once __DIR__ . '/../../core/paystack_helpers.php';
require_admin();

$pageTitle = 'Admin dashboard — INRI';
$bodyClass = 'interior-page admin-page';
$adminSection = 'analysis';
$analysis = [
    'customers' => 0,
    'products' => 0,
    'active_products' => 0,
    'orders' => 0,
    'to_fulfill' => 0,
    'revenue_by_currency' => [],
    'recent_orders' => [],
    'paid_orders' => 0,
    'awaiting_payment' => 0,
    'failed_payments' => 0,
    'revenue_today' => 0.0,
    'revenue_month' => 0.0,
    'payment_channels' => [],
];
$paystackConfigured = paystack_is_configured();
$paystackTestMode = paystack_is_test_mode();
$dashboardError = false;

try {
    $connection = (new Database())->getConnection();

    $customerResult = $connection->query("SELECT COUNT(*) AS total FROM inri_customer WHERE role = 'customer'");
    $analysis['customers'] = (int) $customerResult->fetch_assoc()['total'];
    $customerResult->free();

    $productResult = $connection->query(
        "SELECT COUNT(*) AS total, SUM(status = 'active') AS active FROM inri_products"
    );
    $productStats = $productResult->fetch_assoc();
    $analysis['products'] = (int) $productStats['total'];
    $analysis['active_products'] = (int) $productStats['active'];
    $productResult->free();

    $orderSummary = $connection->query(
        "SELECT currency, COUNT(*) AS order_count,
            SUM(CASE WHEN order_status IN ('pending', 'processing') THEN 1 ELSE 0 END) AS to_fulfill,
            COALESCE(SUM(CASE WHEN payment_status = 'paid' THEN total_amount ELSE 0 END), 0) AS paid_revenue
        FROM inri_orders
        GROUP BY currency
        ORDER BY currency"
    );
    while ($summary = $orderSummary->fetch_assoc()) {
        $analysis['orders'] += (int) $summary['order_count'];
        $analysis['to_fulfill'] += (int) $summary['to_fulfill'];
        $analysis['revenue_by_currency'][] = [
            'currency' => $summary['currency'],
            'revenue' => (float) $summary['paid_revenue'],
        ];
    }
    $orderSummary->free();

    $paymentSummary = $connection->query(
        "SELECT
            SUM(payment_status = 'paid') AS paid_orders,
            SUM(payment_status = 'pending' AND order_status = 'pending') AS awaiting_payment,
            SUM(payment_status = 'failed') AS failed_payments
        FROM inri_orders"
    );
    $paymentStats = $paymentSummary->fetch_assoc();
    $analysis['paid_orders'] = (int) $paymentStats['paid_orders'];
    $analysis['awaiting_payment'] = (int) $paymentStats['awaiting_payment'];
    $analysis['failed_payments'] = (int) $paymentStats['failed_payments'];
    $paymentSummary->free();

    $periodRevenue = $connection->query(
        "SELECT
            COALESCE(SUM(CASE WHEN paid_at >= CURDATE() THEN amount ELSE 0 END), 0) AS revenue_today,
            COALESCE(SUM(CASE WHEN paid_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN amount ELSE 0 END), 0) AS revenue_month
        FROM inri_payment
        WHERE payment_status = 'successful' AND currency = 'GHS'"
    );
    $periodStats = $periodRevenue->fetch_assoc();
    $analysis['revenue_today'] = (float) $periodStats['revenue_today'];
    $analysis['revenue_month'] = (float) $periodStats['revenue_month'];
    $periodRevenue->free();

    $channelResult = $connection->query(
        "SELECT COALESCE(NULLIF(payment_channel, ''), 'other') AS channel, COUNT(*) AS payment_count,
            SUM(amount) AS total_amount, currency
        FROM inri_payment
        WHERE payment_status = 'successful'
        GROUP BY channel, currency
        ORDER BY total_amount DESC"
    );
    while ($channel = $channelResult->fetch_assoc()) {
        $analysis['payment_channels'][] = $channel;
    }
    $channelResult->free();

    $recentOrderResult = $connection->query(
        'SELECT order_number, customer_name, total_amount, currency, order_status, payment_status, created_at
        FROM inri_orders
        ORDER BY created_at DESC
        LIMIT 10'
    );
    while ($order = $recentOrderResult->fetch_assoc()) {
        $analysis['recent_orders'][] = $order;
    }
    $recentOrderResult->free();
} catch (mysqli_sql_exception $exception) {
    error_log('INRI admin analysis failed: ' . $exception->getMessage());
    http_response_code(503);
    $dashboardError = true;
}

$adminMessage = $_SESSION['admin_message'] ?? '';
$adminMessageType = $_SESSION['admin_message_type'] ?? 'error';
unset($_SESSION['admin_message'], $_SESSION['admin_message_type']);
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

include __DIR__ . '/../layout/header.php';
?>

<main class="admin-main">
    <header class="admin-heading">
        <p class="eyebrow">INRI / ADMINISTRATION</p>
        <h1>ADMIN DASHBOARD</h1>
        <p>Review store activity and manage customers and products.</p>
    </header>

    <?php include __DIR__ . '/admin_navigation.php'; ?>

    <?php if ($adminMessage !== ''): ?>
        <p class="admin-message admin-message--<?php echo $escape($adminMessageType); ?>" role="status">
            <?php echo $escape($adminMessage); ?>
        </p>
    <?php endif; ?>

    <?php if ($dashboardError): ?>
        <div class="admin-message admin-message--error" role="alert">Store analysis could not be loaded. Check the database connection.</div>
    <?php else: ?>
        <section class="admin-stats" aria-label="Store analysis">
            <article><span>TOTAL CUSTOMERS</span><strong><?php echo number_format($analysis['customers']); ?></strong></article>
            <article><span>ACTIVE PRODUCTS</span><strong><?php echo number_format($analysis['active_products']); ?> / <?php echo number_format($analysis['products']); ?></strong></article>
            <article><span>TOTAL ORDERS</span><strong><?php echo number_format($analysis['orders']); ?></strong></article>
            <article><span>TO FULFILL</span><strong><?php echo number_format($analysis['to_fulfill']); ?></strong></article>
        </section>

        <section class="admin-analysis-panel admin-paystack-panel">
            <div class="admin-paystack-heading">
                <h2>PAYSTACK PAYMENTS</h2>
                <?php if (!$paystackConfigured): ?>
                    <span class="admin-paystack-mode admin-paystack-mode--off">NOT CONNECTED</span>
                <?php elseif ($paystackTestMode): ?>
                    <span class="admin-paystack-mode admin-paystack-mode--test">TEST MODE</span>
                <?php else: ?>
                    <span class="admin-paystack-mode admin-paystack-mode--live">LIVE</span>
                <?php endif; ?>
            </div>
            <?php if (!$paystackConfigured): ?>
                <p class="admin-empty">Add your Paystack secret key in core/paystack_config.php to start accepting payments.</p>
            <?php endif; ?>
            <div class="admin-revenue-list">
                <article><span>PAID ORDERS</span><strong><?php echo number_format($analysis['paid_orders']); ?></strong></article>
                <article><span>AWAITING PAYMENT</span><strong><?php echo number_format($analysis['awaiting_payment']); ?></strong></article>
                <article><span>FAILED / CANCELLED</span><strong><?php echo number_format($analysis['failed_payments']); ?></strong></article>
                <article><span>PAID TODAY (GHS)</span><strong><?php echo number_format($analysis['revenue_today'], 2); ?></strong></article>
                <article><span>PAID THIS MONTH (GHS)</span><strong><?php echo number_format($analysis['revenue_month'], 2); ?></strong></article>
            </div>
            <?php if (count($analysis['payment_channels']) > 0): ?>
                <h2 class="admin-paystack-subheading">PAYMENTS BY METHOD</h2>
                <div class="admin-revenue-list">
                    <?php foreach ($analysis['payment_channels'] as $channel): ?>
                        <article>
                            <span><?php echo $escape(strtoupper(str_replace('_', ' ', $channel['channel']))); ?> · <?php echo number_format((int) $channel['payment_count']); ?> <?php echo (int) $channel['payment_count'] === 1 ? 'PAYMENT' : 'PAYMENTS'; ?></span>
                            <strong><?php echo $escape($channel['currency']); ?> <?php echo number_format((float) $channel['total_amount'], 2); ?></strong>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="admin-analysis-panel">
            <h2>PAID REVENUE BY CURRENCY</h2>
            <?php if (count($analysis['revenue_by_currency']) === 0): ?>
                <p class="admin-empty">Revenue will appear here when orders are placed.</p>
            <?php else: ?>
                <div class="admin-revenue-list">
                    <?php foreach ($analysis['revenue_by_currency'] as $revenue): ?>
                        <article>
                            <span><?php echo $escape($revenue['currency']); ?></span>
                            <strong><?php echo number_format($revenue['revenue'], 2); ?></strong>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="admin-section">
            <div class="admin-section-heading">
                <h2>RECENT ORDERS</h2>
                <a class="admin-back-link" href="<?php echo $escape(app_url('views/admin/orders.php')); ?>">ALL ORDERS</a>
            </div>
            <?php if (count($analysis['recent_orders']) === 0): ?>
                <p class="admin-empty">No orders have been placed yet.</p>
            <?php else: ?>
                <div class="admin-table-wrap">
                    <table class="admin-data-table">
                        <thead>
                            <tr>
                                <th scope="col">ORDER</th>
                                <th scope="col">CUSTOMER</th>
                                <th scope="col">TOTAL</th>
                                <th scope="col">STATUS</th>
                                <th scope="col">PAYMENT</th>
                                <th scope="col">DATE</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($analysis['recent_orders'] as $order): ?>
                                <?php
                                $orderTimestamp = strtotime($order['created_at']);
                                $orderDate = $orderTimestamp === false ? '' : date('M j, Y', $orderTimestamp);
                                ?>
                                <tr>
                                    <td><a class="admin-order-number-link" href="<?php echo $escape(app_url('views/admin/order_details.php?order=' . rawurlencode($order['order_number']))); ?>"><?php echo $escape($order['order_number']); ?></a></td>
                                    <td><?php echo $escape($order['customer_name']); ?></td>
                                    <td><?php echo $escape($order['currency']); ?> <?php echo number_format((float) $order['total_amount'], 2); ?></td>
                                    <td><?php echo $escape(ucfirst($order['order_status'])); ?></td>
                                    <td><span class="admin-payment-status admin-payment-status--<?php echo $escape($order['payment_status']); ?>"><?php echo $escape(strtoupper($order['payment_status'])); ?></span></td>
                                    <td><?php echo $escape($orderDate); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="admin-newsletter-notice">
        <h2>NEWSLETTER CAMPAIGNS</h2>
        <p>Write campaigns and send them to everyone who subscribed on the website.</p>
        <a class="admin-button admin-button--light" href="<?php echo htmlspecialchars(app_url('views/admin/newsletter.php'), ENT_QUOTES, 'UTF-8'); ?>">OPEN NEWSLETTER</a>
    </section>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>
