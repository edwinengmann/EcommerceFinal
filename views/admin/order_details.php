<?php
require_once __DIR__ . '/../../core/core.php';
require_once __DIR__ . '/../../core/tracking_helpers.php';
require_admin();

/**
 * Returns every row of an executed prepared statement as associative arrays,
 * without relying on mysqlnd's get_result().
 */
function admin_order_fetch_rows($statement)
{
    $metadata = $statement->result_metadata();
    if ($metadata === false) {
        return [];
    }
    $row = [];
    $bindings = [];
    foreach ($metadata->fetch_fields() as $field) {
        $row[$field->name] = null;
        $bindings[] = &$row[$field->name];
    }
    $metadata->free();
    $statement->bind_result(...$bindings);
    $rows = [];
    while ($statement->fetch()) {
        $copy = [];
        foreach ($row as $key => $value) {
            $copy[$key] = $value;
        }
        $rows[] = $copy;
    }
    return $rows;
}

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

$pageTitle = 'Order details — INRI';
$bodyClass = 'interior-page admin-page';
$adminSection = 'orders';
$orderNumberInput = isset($_GET['order']) && is_string($_GET['order']) ? trim($_GET['order']) : '';
$order = null;
$items = [];
$payments = [];
$account = null;
$promo = null;
$trackingEvents = [];
$trackingReady = false;
$loadError = false;

if ($orderNumberInput !== '' && preg_match('/\A[A-Za-z0-9._-]{1,50}\z/', $orderNumberInput)) {
    try {
        $connection = (new Database())->getConnection();
        $trackingReady = tracking_ensure_schema($connection);

        $orderStatement = $connection->prepare(
            'SELECT order_id, customer_id, order_number, customer_name, customer_email, customer_phone,
                delivery_address, delivery_apartment, delivery_zone, delivery_city, delivery_region, delivery_country,
                subtotal, delivery_fee, discount, promo_code, total_amount, currency,
                order_status, payment_status, created_at, updated_at
            FROM inri_orders WHERE order_number = ? LIMIT 1'
        );
        $orderStatement->bind_param('s', $orderNumberInput);
        $orderStatement->execute();
        $order = admin_order_fetch_rows($orderStatement)[0] ?? null;
        $orderStatement->close();

        if ($order !== null) {
            $orderId = (int) $order['order_id'];

            if ($trackingReady) {
                if ($order['payment_status'] === 'paid') {
                    tracking_backfill_paid_order($connection, $orderId);
                }
                $trackingStatement = $connection->prepare(
                    'SELECT tracking_number, courier_name, courier_tracking_number, courier_tracking_url, estimated_delivery
                    FROM inri_orders WHERE order_id = ?'
                );
                $trackingStatement->bind_param('i', $orderId);
                $trackingStatement->execute();
                $order = array_merge($order, admin_order_fetch_rows($trackingStatement)[0] ?? []);
                $trackingStatement->close();
                $trackingEvents = tracking_events($connection, $orderId);
            }

            $order['gift_card_code'] = null;
            $order['gift_card_amount'] = 0;
            if (tracking_orders_have_gift_columns($connection)) {
                $giftStatement = $connection->prepare('SELECT gift_card_code, gift_card_amount FROM inri_orders WHERE order_id = ?');
                $giftStatement->bind_param('i', $orderId);
                $giftStatement->execute();
                $order = array_merge($order, admin_order_fetch_rows($giftStatement)[0] ?? []);
                $giftStatement->close();
            }

            $itemStatement = $connection->prepare(
                "SELECT d.product_id, d.product_name, d.sku, d.selected_size, d.selected_color,
                    d.unit_price, d.quantity, d.line_total, p.stock_quantity,
                    COALESCE((
                        SELECT media.image_path
                        FROM inri_images media
                        WHERE media.image_section = 'product' AND media.owner_id = d.product_id
                        ORDER BY media.is_cover DESC, media.sort_order ASC, media.image_id ASC
                        LIMIT 1
                    ), p.product_image) AS product_image
                FROM inri_orderdetails d
                LEFT JOIN inri_products p ON p.product_id = d.product_id
                WHERE d.order_id = ?
                ORDER BY d.orderdetail_id"
            );
            $itemStatement->bind_param('i', $orderId);
            $itemStatement->execute();
            $items = admin_order_fetch_rows($itemStatement);
            $itemStatement->close();

            $paymentStatement = $connection->prepare(
                'SELECT payment_method, transaction_reference, amount, currency, payment_status,
                    payment_channel, gateway_response, paid_at, created_at
                FROM inri_payment WHERE order_id = ? ORDER BY payment_id DESC'
            );
            $paymentStatement->bind_param('i', $orderId);
            $paymentStatement->execute();
            foreach (admin_order_fetch_rows($paymentStatement) as $row) {
                $gateway = json_decode((string) $row['gateway_response'], true);
                $row['gateway_message'] = is_array($gateway) && isset($gateway['gateway_response']) && is_string($gateway['gateway_response'])
                    ? $gateway['gateway_response']
                    : '';
                $row['transaction_id'] = is_array($gateway) && isset($gateway['transaction_id']) && is_scalar($gateway['transaction_id'])
                    ? (string) $gateway['transaction_id']
                    : '';
                $payments[] = $row;
            }
            $paymentStatement->close();

            if ($order['customer_id'] !== null) {
                $customerId = (int) $order['customer_id'];
                $accountStatement = $connection->prepare(
                    "SELECT c.first_name, c.last_name, c.email, c.phone, c.created_at,
                        (SELECT COUNT(*) FROM inri_orders o WHERE o.customer_id = c.customer_id) AS order_count,
                        (SELECT COALESCE(SUM(o.total_amount), 0) FROM inri_orders o
                            WHERE o.customer_id = c.customer_id AND o.payment_status = 'paid') AS paid_total
                    FROM inri_customer c WHERE c.customer_id = ? LIMIT 1"
                );
                $accountStatement->bind_param('i', $customerId);
                $accountStatement->execute();
                $account = admin_order_fetch_rows($accountStatement)[0] ?? null;
                $accountStatement->close();
            }

            if ($order['promo_code'] !== null && $order['promo_code'] !== '') {
                $promoStatement = $connection->prepare(
                    'SELECT discount_type, discount_value, is_active FROM inri_promo_codes WHERE code = ? LIMIT 1'
                );
                $promoStatement->bind_param('s', $order['promo_code']);
                $promoStatement->execute();
                $promo = admin_order_fetch_rows($promoStatement)[0] ?? null;
                $promoStatement->close();
            }
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI admin order details failed: ' . $exception->getMessage());
        http_response_code(503);
        $loadError = true;
    }
}

if (!$loadError && $order === null) {
    http_response_code(404);
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$formatDateTime = static function ($value) {
    if ($value === null || $value === '') {
        return '';
    }
    $timestamp = strtotime((string) $value);
    return $timestamp === false ? '' : date('M j, Y · g:i A', $timestamp);
};
$adminMessage = $_SESSION['admin_message'] ?? '';
$adminMessageType = $_SESSION['admin_message_type'] ?? 'error';
unset($_SESSION['admin_message'], $_SESSION['admin_message_type']);

include __DIR__ . '/../layout/header.php';
?>

<main class="admin-main">
    <header class="admin-heading">
        <p class="eyebrow">INRI / ORDERS</p>
        <h1><?php echo $order !== null ? $escape($order['order_number']) : 'ORDER DETAILS'; ?></h1>
        <?php if ($order !== null): ?>
            <p>Placed <?php echo $escape($formatDateTime($order['created_at'])); ?></p>
        <?php endif; ?>
    </header>

    <?php include __DIR__ . '/admin_navigation.php'; ?>

    <p class="admin-order-detail-back">
        <a class="admin-back-link" href="<?php echo $escape(app_url('views/admin/orders.php')); ?>">← BACK TO ALL ORDERS</a>
        <?php if ($order !== null): ?>
            <button type="button" class="admin-back-link admin-print-button" onclick="window.print()">PRINT ORDER</button>
        <?php endif; ?>
    </p>

    <?php if ($adminMessage !== ''): ?>
        <p class="admin-message admin-message--<?php echo $escape($adminMessageType); ?>" role="status"><?php echo $escape($adminMessage); ?></p>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="admin-message admin-message--error" role="alert">This order could not be loaded. Check the database connection.</div>
    <?php elseif ($order === null): ?>
        <p class="admin-empty">That order could not be found.</p>
    <?php else: ?>
        <?php
        $currency = $order['currency'];
        $isGhana = strcasecmp((string) $order['delivery_country'], 'Ghana') === 0;
        $nextStatuses = [
            'pending' => ['processing'],
            'processing' => ['shipped'],
            'shipped' => ['delivered'],
        ][$order['order_status']] ?? [];
        $pieceCount = array_sum(array_map(static function ($item) {
            return (int) $item['quantity'];
        }, $items));
        $locationParts = array_filter([
            $order['delivery_city'],
            $order['delivery_region'],
            $order['delivery_country'],
        ], static function ($part) {
            return $part !== null && $part !== '';
        });
        $mapQuery = trim($order['delivery_address'] . ', ' . implode(', ', $locationParts));
        $phoneDigits = preg_replace('/[^0-9+]/', '', (string) $order['customer_phone']);
        ?>

        <section class="admin-order-detail-status">
            <article>
                <span>ORDER STATUS</span>
                <strong><?php echo $escape(strtoupper($order['order_status'])); ?></strong>
            </article>
            <article>
                <span>PAYMENT</span>
                <strong><span class="admin-payment-status admin-payment-status--<?php echo $escape($order['payment_status']); ?>"><?php echo $escape(strtoupper($order['payment_status'])); ?></span></strong>
            </article>
            <article>
                <span>ORDER TOTAL</span>
                <strong><?php echo $escape($currency); ?> <?php echo number_format((float) $order['total_amount'], 2); ?></strong>
            </article>
            <article>
                <span>ITEMS</span>
                <strong><?php echo number_format($pieceCount); ?> <?php echo $pieceCount === 1 ? 'PIECE' : 'PIECES'; ?></strong>
            </article>
            <article class="admin-order-detail-fulfill">
                <span>FULFILLMENT</span>
                <?php if ($order['payment_status'] === 'paid' && count($nextStatuses) > 0): ?>
                    <form class="admin-order-status-form" method="post" action="<?php echo $escape(app_url('actions/update_order_status_action.php')); ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                        <input type="hidden" name="order_number" value="<?php echo $escape($order['order_number']); ?>">
                        <input type="hidden" name="return_to" value="details">
                        <label class="visually-hidden" for="detail-order-status">Next status</label>
                        <select id="detail-order-status" name="order_status" required>
                            <?php foreach ($nextStatuses as $nextStatus): ?>
                                <option value="<?php echo $escape($nextStatus); ?>"><?php echo $escape(ucfirst($nextStatus)); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit">UPDATE</button>
                    </form>
                <?php else: ?>
                    <strong><?php echo $order['order_status'] === 'delivered' ? 'COMPLETE' : 'NOT AVAILABLE'; ?></strong>
                <?php endif; ?>
            </article>
        </section>

        <section class="admin-panel admin-order-detail-card admin-tracking-panel" id="tracking">
            <div class="admin-tracking-heading">
                <h2>ORDER TRACKING</h2>
                <?php if (!empty($order['tracking_number'])): ?>
                    <p class="admin-tracking-number">
                        <span>TRACKING NUMBER</span>
                        <strong><?php echo $escape($order['tracking_number']); ?></strong>
                        <a class="admin-back-link" href="<?php echo $escape(app_url(tracking_page_url($order['tracking_number'], $order['customer_email']))); ?>" target="_blank" rel="noopener">VIEW CUSTOMER TRACKING PAGE ↗</a>
                    </p>
                <?php endif; ?>
            </div>

            <?php if (!$trackingReady): ?>
                <p class="admin-message admin-message--error">Tracking could not be set up in the database. Run <code>database/order_tracking_migration.sql</code> in phpMyAdmin.</p>
            <?php elseif ($order['payment_status'] !== 'paid'): ?>
                <p class="admin-empty">Tracking starts once the order is paid.</p>
            <?php else: ?>
                <?php
                $trackingRank = tracking_current_rank($order['order_status'], $trackingEvents);
                $latestStage = 'confirmed';
                foreach ($trackingEvents as $trackingEvent) {
                    if ($trackingEvent['stage'] !== 'update') {
                        $latestStage = $trackingEvent['stage'];
                        break;
                    }
                }
                $stageKeys = array_keys(tracking_stages());
                // Suggest the stage right after the latest one posted.
                $suggestedStage = $stageKeys[min(array_search($latestStage, $stageKeys, true) + 1, array_search('delivered', $stageKeys, true))];
                ?>
                <ol class="track-progress track-progress--compact" aria-label="Delivery progress">
                    <?php foreach (tracking_progress_steps() as $rank => $label): ?>
                        <li class="<?php echo $rank < $trackingRank ? 'is-done' : ($rank === $trackingRank ? 'is-current' : ''); ?>">
                            <span class="track-progress-dot" aria-hidden="true"><?php echo $rank <= $trackingRank ? '✓' : $rank; ?></span>
                            <span class="track-progress-label"><?php echo $escape($label); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>

                <div class="admin-tracking-grid" data-draft-scope="<?php echo $escape('inri-tracking-draft-' . $order['order_number']); ?>" data-last-result="<?php echo $escape($adminMessage !== '' ? $adminMessageType : ''); ?>">
                    <form data-keep-draft="update" class="admin-form admin-tracking-form" method="post" action="<?php echo $escape(app_url('actions/update_tracking_action.php')); ?>">
                        <h3>POST A TRACKING UPDATE</h3>
                        <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                        <input type="hidden" name="order_number" value="<?php echo $escape($order['order_number']); ?>">
                        <input type="hidden" name="intent" value="add_event">
                        <label class="admin-field">
                            <span>STAGE</span>
                            <select name="stage" required>
                                <?php foreach (tracking_stages() as $stageKey => $stage): ?>
                                    <?php if ($stageKey === 'confirmed') { continue; } ?>
                                    <option value="<?php echo $escape($stageKey); ?>" <?php echo $stageKey === $suggestedStage ? 'selected' : ''; ?>><?php echo $escape($stage['label']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="admin-field">
                            <span>LOCATION (OPTIONAL)</span>
                            <input name="location" type="text" maxlength="150" placeholder="e.g. Accra dispatch hub, Kotoka Airport, East Legon">
                        </label>
                        <label class="admin-field">
                            <span>CUSTOM TITLE (OPTIONAL)</span>
                            <input name="title" type="text" maxlength="150" placeholder="Leave empty to use the stage name">
                        </label>
                        <label class="admin-field">
                            <span>NOTE TO CUSTOMER (OPTIONAL)</span>
                            <textarea name="note" rows="3" maxlength="2000" placeholder="e.g. Rider Kofi (024 000 0000) will call before arriving."></textarea>
                        </label>
                        <label class="admin-checkbox">
                            <input type="checkbox" name="notify_customer" value="1" checked>
                            <span>EMAIL THIS UPDATE TO THE CUSTOMER</span>
                        </label>
                        <button class="admin-button" type="submit">POST UPDATE</button>
                    </form>

                    <form data-keep-draft="courier" data-ajax-courier class="admin-form admin-tracking-form" method="post" action="<?php echo $escape(app_url('actions/update_tracking_action.php')); ?>">
                        <h3>COURIER &amp; DELIVERY DATE</h3>
                        <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                        <input type="hidden" name="order_number" value="<?php echo $escape($order['order_number']); ?>">
                        <input type="hidden" name="intent" value="courier">
                        <?php
                        $currentCourier = (string) ($order['courier_name'] ?? '');
                        $currentCourierKind = tracking_courier_kind($currentCourier);
                        $courierChoices = tracking_couriers();
                        ?>
                        <label class="admin-field">
                            <span>COURIER</span>
                            <select name="courier_name" data-courier-select>
                                <option value="" <?php echo $currentCourier === '' ? 'selected' : ''; ?>>Not assigned yet</option>
                                <optgroup label="Anywhere in Ghana">
                                    <?php foreach ($courierChoices as $courierOption => $courierKind): ?>
                                        <?php if ($courierKind === 'rider'): ?>
                                            <option value="<?php echo $escape($courierOption); ?>" data-kind="rider" <?php echo $currentCourier === $courierOption ? 'selected' : ''; ?>><?php echo $escape($courierOption); ?></option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </optgroup>
                                <optgroup label="DHL">
                                    <option value="DHL Express" data-kind="dhl" <?php echo $currentCourier === 'DHL Express' ? 'selected' : ''; ?>>DHL Express</option>
                                </optgroup>
                                <?php if ($currentCourier !== '' && !isset($courierChoices[$currentCourier])): ?>
                                    <option value="<?php echo $escape($currentCourier); ?>" data-kind="<?php echo $escape($currentCourierKind); ?>" selected><?php echo $escape($currentCourier); ?> (saved earlier)</option>
                                <?php endif; ?>
                            </select>
                        </label>
                        <label class="admin-field">
                            <span data-courier-contact-label><?php echo $escape(strtoupper(tracking_courier_contact_label($currentCourier))); ?></span>
                            <input name="courier_tracking_number" type="tel" maxlength="30" autocomplete="off" value="<?php echo $escape($order['courier_tracking_number'] ?? ''); ?>" placeholder="e.g. 024 123 4567" data-courier-contact>
                            <small data-courier-contact-help>The customer sees this number on their tracking page and in update emails, and can tap it to call.</small>
                        </label>
                        <p class="admin-courier-dhl-note" data-courier-dhl-note <?php echo $currentCourierKind === 'dhl' ? '' : 'hidden'; ?>>
                            Customers will get a pop-up on their tracking page saying: “<?php echo $escape(tracking_dhl_notice()); ?>”
                        </p>
                        <label class="admin-field">
                            <span>ESTIMATED DELIVERY DATE</span>
                            <input name="estimated_delivery" type="date" value="<?php echo $escape($order['estimated_delivery'] ?? ''); ?>">
                            <small>Leave empty to show the standard estimate (Ghana: up to 3 working days, international: about 7).</small>
                        </label>
                        <button class="admin-button admin-button--light" type="submit">SAVE DELIVERY DETAILS</button>
                        <p class="admin-save-status" data-courier-save-status role="status" aria-live="polite" hidden></p>
                    </form>
                </div>

                <h3 class="admin-tracking-history-title">TRACKING HISTORY</h3>
                <?php if (count($trackingEvents) === 0): ?>
                    <p class="admin-empty">No tracking updates yet. This order was paid before tracking was added — post its current stage above.</p>
                <?php else: ?>
                    <ol class="track-timeline track-timeline--admin">
                        <?php foreach ($trackingEvents as $index => $event): ?>
                            <li class="<?php echo $index === 0 ? 'is-latest' : ''; ?>">
                                <time datetime="<?php echo $escape($event['created_at']); ?>"><?php echo $escape($formatDateTime($event['created_at'])); ?></time>
                                <strong><?php echo $escape($event['title']); ?></strong>
                                <?php if ($event['location']): ?>
                                    <span class="track-timeline-location"><?php echo $escape($event['location']); ?></span>
                                <?php endif; ?>
                                <?php if ($event['note']): ?>
                                    <p><?php echo nl2br($escape($event['note'])); ?></p>
                                <?php endif; ?>
                                <small class="admin-tracking-email-state">
                                    <?php echo $event['email_sent'] === 1 ? '✉ Customer emailed' : ($event['email_sent'] === 0 ? '✉ Email not sent' : 'No email'); ?>
                                </small>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>

                <form class="admin-tracking-resend" method="post" action="<?php echo $escape(app_url('actions/update_tracking_action.php')); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                    <input type="hidden" name="order_number" value="<?php echo $escape($order['order_number']); ?>">
                    <input type="hidden" name="intent" value="resend_confirmation">
                    <button class="admin-back-link" type="submit">RESEND ORDER CONFIRMATION EMAIL</button>
                    <?php if (!inri_mail_is_configured()): ?>
                        <small>Emails are switched off until a sender address is set in <code>core/mail_config.php</code>.</small>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </section>

        <div class="admin-order-detail-grid">
            <section class="admin-panel admin-order-detail-card">
                <h2>CUSTOMER</h2>
                <dl>
                    <dt>Name</dt>
                    <dd><?php echo $escape($order['customer_name']); ?></dd>
                    <dt>Email</dt>
                    <dd><a href="mailto:<?php echo $escape($order['customer_email']); ?>"><?php echo $escape($order['customer_email']); ?></a></dd>
                    <dt>Phone</dt>
                    <dd>
                        <?php if ($phoneDigits !== ''): ?>
                            <a href="tel:<?php echo $escape($phoneDigits); ?>"><?php echo $escape($order['customer_phone']); ?></a>
                        <?php else: ?>
                            Not provided
                        <?php endif; ?>
                    </dd>
                    <dt>Account</dt>
                    <dd>
                        <?php if ($account !== null): ?>
                            Registered customer since <?php echo $escape(date('M j, Y', strtotime($account['created_at']))); ?>
                            <small><?php echo number_format((int) $account['order_count']); ?> <?php echo (int) $account['order_count'] === 1 ? 'order' : 'orders'; ?> · GHS <?php echo number_format((float) $account['paid_total'], 2); ?> paid in total</small>
                        <?php else: ?>
                            Guest checkout
                        <?php endif; ?>
                    </dd>
                </dl>
            </section>

            <section class="admin-panel admin-order-detail-card">
                <h2>DELIVERY</h2>
                <dl>
                    <dt>Address</dt>
                    <dd>
                        <?php echo nl2br($escape($order['delivery_address'])); ?>
                        <?php if ($order['delivery_apartment'] !== null && $order['delivery_apartment'] !== ''): ?>
                            <br><?php echo $escape($order['delivery_apartment']); ?>
                        <?php endif; ?>
                    </dd>
                    <?php if ($order['delivery_city'] !== null && $order['delivery_city'] !== ''): ?>
                        <dt>City</dt>
                        <dd><?php echo $escape($order['delivery_city']); ?></dd>
                    <?php endif; ?>
                    <dt><?php echo $isGhana ? 'Region' : 'State / region'; ?></dt>
                    <dd><?php echo $escape($order['delivery_region'] !== null && $order['delivery_region'] !== '' ? $order['delivery_region'] : 'Not provided'); ?></dd>
                    <dt>Country</dt>
                    <dd><?php echo $escape($order['delivery_country']); ?></dd>
                    <dt>Shipping</dt>
                    <dd>
                        <?php if ($order['delivery_zone'] !== null && $order['delivery_zone'] !== ''): ?>
                            <?php echo $escape($order['delivery_zone']); ?> zone · <?php echo $escape($currency); ?> <?php echo number_format((float) $order['delivery_fee'], 2); ?>
                        <?php elseif (!$isGhana): ?>
                            International · DHL shipping paid separately
                        <?php else: ?>
                            Delivery fee paid on delivery
                        <?php endif; ?>
                    </dd>
                    <dt>Estimate</dt>
                    <dd><?php echo $isGhana ? 'Up to 3 working days or less' : 'About 7 working days'; ?></dd>
                </dl>
                <?php if ($mapQuery !== '' && $mapQuery !== ','): ?>
                    <a class="admin-back-link admin-order-map-link" href="https://www.google.com/maps/search/?api=1&amp;query=<?php echo $escape(rawurlencode($mapQuery)); ?>" target="_blank" rel="noopener noreferrer">OPEN IN GOOGLE MAPS ↗</a>
                <?php endif; ?>
            </section>
        </div>

        <section class="admin-panel admin-order-detail-card">
            <h2>ITEMS ORDERED</h2>
            <?php if (count($items) === 0): ?>
                <p class="admin-empty">No item details were recorded for this order.</p>
            <?php else: ?>
                <ul class="admin-order-detail-items">
                    <?php foreach ($items as $item): ?>
                        <?php $itemImagePath = trim((string) $item['product_image']); ?>
                        <li>
                            <span class="admin-order-item-image admin-order-detail-image">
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
                                <?php if ($item['product_id'] === null): ?>
                                    <small>This product has since been removed from the shop.</small>
                                <?php elseif ($item['stock_quantity'] !== null): ?>
                                    <small><?php echo number_format((int) $item['stock_quantity']); ?> left in stock</small>
                                <?php endif; ?>
                            </span>
                            <span class="admin-order-item-qty">QTY <?php echo (int) $item['quantity']; ?></span>
                            <span class="admin-order-item-price">
                                <strong><?php echo $escape($currency); ?> <?php echo number_format((float) $item['line_total'], 2); ?></strong>
                                <small><?php echo $escape($currency); ?> <?php echo number_format((float) $item['unit_price'], 2); ?> each</small>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <dl class="admin-order-detail-totals">
                <dt>Subtotal</dt>
                <dd><?php echo $escape($currency); ?> <?php echo number_format((float) $order['subtotal'], 2); ?></dd>
                <dt>Delivery</dt>
                <dd><?php echo $escape($currency); ?> <?php echo number_format((float) $order['delivery_fee'], 2); ?></dd>
                <dt>Promo code</dt>
                <dd>
                    <?php if ($order['promo_code'] !== null && $order['promo_code'] !== ''): ?>
                        <strong><?php echo $escape($order['promo_code']); ?></strong>
                        <?php if ($promo !== null): ?>
                            <small>
                                <?php echo $promo['discount_type'] === 'percentage'
                                    ? $escape(rtrim(rtrim(number_format((float) $promo['discount_value'], 2), '0'), '.') . '% off')
                                    : $escape($currency . ' ' . number_format((float) $promo['discount_value'], 2) . ' off'); ?>
                                <?php echo (int) $promo['is_active'] === 1 ? '' : ' · now inactive'; ?>
                            </small>
                        <?php endif; ?>
                    <?php else: ?>
                        None used
                    <?php endif; ?>
                </dd>
                <dt>Discount</dt>
                <dd>− <?php echo $escape($currency); ?> <?php echo number_format((float) $order['discount'], 2); ?></dd>
                <?php $orderGiftAmount = (float) ($order['gift_card_amount'] ?? 0); ?>
                <?php if ($orderGiftAmount > 0): ?>
                    <dt>Order total</dt>
                    <dd><?php echo $escape($currency); ?> <?php echo number_format((float) $order['total_amount'], 2); ?></dd>
                    <dt>Gift card</dt>
                    <dd>
                        − <?php echo $escape($currency); ?> <?php echo number_format($orderGiftAmount, 2); ?>
                        <?php if (!empty($order['gift_card_code'])): ?>
                            <small><a href="gift_cards.php?q=<?php echo rawurlencode((string) $order['gift_card_code']); ?>"><?php echo $escape($order['gift_card_code']); ?></a></small>
                        <?php endif; ?>
                    </dd>
                    <dt class="admin-order-detail-grand">Paid with Paystack</dt>
                    <dd class="admin-order-detail-grand"><?php echo (float) $order['total_amount'] - $orderGiftAmount < 0.01 ? 'Nothing (gift card paid it all)' : $escape($currency) . ' ' . number_format((float) $order['total_amount'] - $orderGiftAmount, 2); ?></dd>
                <?php else: ?>
                    <dt class="admin-order-detail-grand">Total paid</dt>
                    <dd class="admin-order-detail-grand"><?php echo $escape($currency); ?> <?php echo number_format((float) $order['total_amount'], 2); ?></dd>
                <?php endif; ?>
            </dl>
        </section>

        <section class="admin-panel admin-order-detail-card">
            <h2>PAYMENT</h2>
            <?php if (count($payments) === 0): ?>
                <p class="admin-empty">No payment has been recorded for this order.</p>
            <?php else: ?>
                <div class="admin-table-wrap">
                    <table class="admin-data-table">
                        <thead>
                            <tr>
                                <th scope="col">REFERENCE</th>
                                <th scope="col">STATUS</th>
                                <th scope="col">METHOD</th>
                                <th scope="col">AMOUNT</th>
                                <th scope="col">STARTED</th>
                                <th scope="col">PAID</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($payments as $payment): ?>
                                <tr>
                                    <td>
                                        <?php echo $escape($payment['transaction_reference']); ?>
                                        <?php if ($payment['transaction_id'] !== ''): ?>
                                            <small>Paystack ID: <?php echo $escape($payment['transaction_id']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php echo $escape(strtoupper($payment['payment_status'])); ?>
                                        <?php if ($payment['gateway_message'] !== ''): ?>
                                            <small><?php echo $escape($payment['gateway_message']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php echo $escape($payment['payment_method'] ?: 'Paystack'); ?>
                                        <?php if ($payment['payment_channel'] !== null && $payment['payment_channel'] !== ''): ?>
                                            <small><?php echo $escape(ucwords(str_replace('_', ' ', $payment['payment_channel']))); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo $escape($payment['currency']); ?> <?php echo number_format((float) $payment['amount'], 2); ?></td>
                                    <td><?php echo $escape($formatDateTime($payment['created_at'])); ?></td>
                                    <td><?php echo $escape($formatDateTime($payment['paid_at']) ?: '—'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <p class="admin-order-detail-updated">Last updated <?php echo $escape($formatDateTime($order['updated_at'])); ?></p>
        </section>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>
