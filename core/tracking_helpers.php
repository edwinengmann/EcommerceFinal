<?php
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/mail_helpers.php';
require_once __DIR__ . '/paystack_helpers.php';

/* ---------------------------------------------------------------------------
 * Order tracking: stages, tracking numbers, history and customer emails.
 * ------------------------------------------------------------------------- */

/**
 * Every stage an admin can post. 'rank' drives the progress bar,
 * 'order_status' is what inri_orders.order_status moves to (never backwards).
 */
function tracking_stages()
{
    return [
        'confirmed' => ['label' => 'Payment confirmed', 'rank' => 1, 'order_status' => 'processing',
            'message' => 'We have received your payment and your order is confirmed.'],
        'processing' => ['label' => 'Being prepared', 'rank' => 2, 'order_status' => 'processing',
            'message' => 'Your pieces are being picked and prepared.'],
        'ready' => ['label' => 'Packed & ready for dispatch', 'rank' => 2, 'order_status' => 'processing',
            'message' => 'Your order is packed and waiting for the courier.'],
        'shipped' => ['label' => 'Shipped', 'rank' => 3, 'order_status' => 'shipped',
            'message' => 'Your order has left us and is on its way.'],
        'in_transit' => ['label' => 'In transit', 'rank' => 3, 'order_status' => 'shipped',
            'message' => 'Your order is moving through the delivery network.'],
        'out_for_delivery' => ['label' => 'Out for delivery', 'rank' => 4, 'order_status' => 'shipped',
            'message' => 'Your order is with the rider and will reach you soon.'],
        'delivered' => ['label' => 'Delivered', 'rank' => 5, 'order_status' => 'delivered',
            'message' => 'Your order has been delivered. Enjoy your pieces!'],
        'update' => ['label' => 'Update', 'rank' => 0, 'order_status' => null,
            'message' => 'There is a new update on your order.'],
    ];
}

/** The five steps shown on the progress bar. */
function tracking_progress_steps()
{
    return [
        1 => 'Confirmed',
        2 => 'Preparing',
        3 => 'Shipped',
        4 => 'Out for delivery',
        5 => 'Delivered',
    ];
}

function tracking_status_rank($orderStatus)
{
    return [
        'pending' => 0,
        'processing' => 1,
        'shipped' => 3,
        'delivered' => 5,
        'cancelled' => 0,
    ][$orderStatus] ?? 0;
}

/**
 * Creates the tracking table and order columns when they are missing.
 * Call it before starting a transaction: ALTER/CREATE commit implicitly.
 */
function tracking_ensure_schema($connection)
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $existing = [];
        $result = $connection->query(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inri_orders'"
        );
        while ($row = $result->fetch_row()) {
            $existing[$row[0]] = true;
        }
        $result->free();

        $columns = [
            'tracking_number' => 'ADD COLUMN tracking_number VARCHAR(30) DEFAULT NULL',
            'courier_name' => 'ADD COLUMN courier_name VARCHAR(100) DEFAULT NULL',
            'courier_tracking_number' => 'ADD COLUMN courier_tracking_number VARCHAR(100) DEFAULT NULL',
            'courier_tracking_url' => 'ADD COLUMN courier_tracking_url VARCHAR(255) DEFAULT NULL',
            'estimated_delivery' => 'ADD COLUMN estimated_delivery DATE DEFAULT NULL',
        ];
        $missing = array_diff_key($columns, $existing);
        if (count($missing) > 0) {
            $connection->query('ALTER TABLE inri_orders ' . implode(', ', $missing));
        }
        if (isset($missing['tracking_number'])) {
            $connection->query('ALTER TABLE inri_orders ADD UNIQUE INDEX uq_inri_orders_tracking (tracking_number)');
        }

        $connection->query(
            "CREATE TABLE IF NOT EXISTS inri_order_tracking (
                tracking_event_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                order_id INT UNSIGNED NOT NULL,
                stage VARCHAR(30) NOT NULL,
                title VARCHAR(150) NOT NULL,
                location VARCHAR(150) DEFAULT NULL,
                note TEXT DEFAULT NULL,
                created_by INT UNSIGNED DEFAULT NULL,
                email_sent TINYINT(1) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_inri_order_tracking_order FOREIGN KEY (order_id)
                    REFERENCES inri_orders(order_id) ON DELETE CASCADE,
                INDEX idx_inri_order_tracking_order (order_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $ready = true;
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI tracking schema could not be prepared: ' . $exception->getMessage());
        $ready = false;
    }

    return $ready;
}

function tracking_generate_number()
{
    // No 0/O/1/I so numbers are easy to read out over the phone.
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 8; $i++) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return '1NRI-' . substr($code, 0, 4) . '-' . substr($code, 4, 4);
}

/** Returns the order's tracking number, creating one if it has none. */
function tracking_assign_number($connection, $orderId)
{
    $lookup = $connection->prepare('SELECT tracking_number FROM inri_orders WHERE order_id = ? LIMIT 1');
    $lookup->bind_param('i', $orderId);
    $lookup->execute();
    $lookup->bind_result($current);
    $found = $lookup->fetch();
    $lookup->close();
    if (!$found) {
        return null;
    }
    if ($current !== null && $current !== '') {
        return $current;
    }

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $number = tracking_generate_number();
        try {
            $update = $connection->prepare(
                'UPDATE inri_orders SET tracking_number = ? WHERE order_id = ? AND tracking_number IS NULL'
            );
            $update->bind_param('si', $number, $orderId);
            $update->execute();
            $changed = $update->affected_rows === 1;
            $update->close();
            if ($changed) {
                return $number;
            }
            // Someone else assigned one at the same moment: read it back.
            return tracking_assign_number($connection, $orderId);
        } catch (mysqli_sql_exception $exception) {
            if ((int) $exception->getCode() !== 1062) {
                throw $exception;
            }
        }
    }

    throw new RuntimeException('A tracking number could not be generated.');
}

/**
 * Records a tracking event and moves the order status forward when the stage requires it.
 * Returns the new event id.
 */
function tracking_add_event($connection, $orderId, $stage, $location = null, $note = null, $createdBy = null, $title = null)
{
    $stages = tracking_stages();
    if (!isset($stages[$stage])) {
        throw new InvalidArgumentException('Choose a valid tracking stage.');
    }
    $title = $title !== null && $title !== '' ? $title : $stages[$stage]['label'];
    $location = $location !== null && trim($location) !== '' ? trim($location) : null;
    $note = $note !== null && trim($note) !== '' ? trim($note) : null;

    $insert = $connection->prepare(
        'INSERT INTO inri_order_tracking (order_id, stage, title, location, note, created_by)
        VALUES (?, ?, ?, ?, ?, ?)'
    );
    $insert->bind_param('issssi', $orderId, $stage, $title, $location, $note, $createdBy);
    $insert->execute();
    $eventId = (int) $connection->insert_id;
    $insert->close();

    $newStatus = $stages[$stage]['order_status'];
    if ($newStatus !== null) {
        $statusLookup = $connection->prepare('SELECT order_status FROM inri_orders WHERE order_id = ?');
        $statusLookup->bind_param('i', $orderId);
        $statusLookup->execute();
        $statusLookup->bind_result($currentStatus);
        $statusLookup->fetch();
        $statusLookup->close();

        if (
            $currentStatus !== 'cancelled'
            && tracking_status_rank($newStatus) > tracking_status_rank($currentStatus)
        ) {
            $statusUpdate = $connection->prepare('UPDATE inri_orders SET order_status = ? WHERE order_id = ?');
            $statusUpdate->bind_param('si', $newStatus, $orderId);
            $statusUpdate->execute();
            $statusUpdate->close();
        }
    }

    return $eventId;
}

function tracking_events($connection, $orderId)
{
    $events = [];
    $statement = $connection->prepare(
        'SELECT tracking_event_id, stage, title, location, note, email_sent, created_at
        FROM inri_order_tracking WHERE order_id = ?
        ORDER BY created_at DESC, tracking_event_id DESC'
    );
    $statement->bind_param('i', $orderId);
    $statement->execute();
    $statement->bind_result($eventId, $stage, $title, $location, $note, $emailSent, $createdAt);
    while ($statement->fetch()) {
        $events[] = [
            'id' => (int) $eventId,
            'stage' => $stage,
            'title' => $title,
            'location' => $location,
            'note' => $note,
            'email_sent' => $emailSent === null ? null : (int) $emailSent,
            'created_at' => $createdAt,
        ];
    }
    $statement->close();
    return $events;
}

/** Highest progress step reached, from the history and the order status. */
function tracking_current_rank($orderStatus, array $events)
{
    $stages = tracking_stages();
    $rank = tracking_status_rank($orderStatus);
    foreach ($events as $event) {
        $rank = max($rank, $stages[$event['stage']]['rank'] ?? 0);
    }
    return $rank;
}

function tracking_mark_email($connection, $eventId, $sent)
{
    $flag = $sent ? 1 : 0;
    $statement = $connection->prepare('UPDATE inri_order_tracking SET email_sent = ? WHERE tracking_event_id = ?');
    $statement->bind_param('ii', $flag, $eventId);
    $statement->execute();
    $statement->close();
}

/** Absolute link for emails (uses APP_BASE_URL on the live server). */
function tracking_absolute_url($path)
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (is_string($host) && preg_match('/\A(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?\z/i', $host)) {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return $scheme . '://' . $host . app_url($path);
    }
    $base = paystack_setting('APP_BASE_URL');
    if ($base !== '') {
        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }
    return app_url($path);
}

function tracking_page_url($trackingNumber, $email = null)
{
    $query = 'views/track.php?tracking=' . rawurlencode((string) $trackingNumber);
    if ($email !== null && $email !== '') {
        $query .= '&email=' . rawurlencode($email);
    }
    return $query;
}

/** Whether inri_orders has the gift card columns yet (no implicit commit). */
function tracking_orders_have_gift_columns($connection)
{
    static $has = null;
    if ($has === true) {
        return true;
    }
    $result = $connection->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inri_orders' AND COLUMN_NAME = 'gift_card_amount'"
    );
    $row = $result->fetch_row();
    $result->free();
    $has = (int) $row[0] === 1;
    return $has;
}

/** Order, items and delivery details used by the emails and the track page. */
function tracking_order_snapshot($connection, $orderId)
{
    $statement = $connection->prepare(
        'SELECT order_id, customer_id, order_number, customer_name, customer_email, customer_phone,
            delivery_address, delivery_apartment, delivery_zone, delivery_city, delivery_region, delivery_country,
            subtotal, delivery_fee, discount, promo_code, total_amount, currency, order_status, payment_status,
            tracking_number, courier_name, courier_tracking_number, courier_tracking_url, estimated_delivery,
            created_at, updated_at
        FROM inri_orders WHERE order_id = ? LIMIT 1'
    );
    $statement->bind_param('i', $orderId);
    $statement->execute();
    $statement->bind_result(
        $id, $customerId, $orderNumber, $customerName, $customerEmail, $customerPhone,
        $address, $apartment, $zone, $city, $region, $country,
        $subtotal, $deliveryFee, $discount, $promoCode, $total, $currency, $orderStatus, $paymentStatus,
        $trackingNumber, $courierName, $courierTrackingNumber, $courierTrackingUrl, $estimatedDelivery,
        $createdAt, $updatedAt
    );
    if (!$statement->fetch()) {
        $statement->close();
        return null;
    }
    $statement->close();

    $order = [
        'order_id' => (int) $id,
        'customer_id' => $customerId === null ? null : (int) $customerId,
        'order_number' => $orderNumber,
        'customer_name' => $customerName,
        'customer_email' => $customerEmail,
        'customer_phone' => $customerPhone,
        'delivery_address' => $address,
        'delivery_apartment' => $apartment,
        'delivery_zone' => $zone,
        'delivery_city' => $city,
        'delivery_region' => $region,
        'delivery_country' => $country,
        'subtotal' => (float) $subtotal,
        'delivery_fee' => (float) $deliveryFee,
        'discount' => (float) $discount,
        'promo_code' => $promoCode,
        'total_amount' => (float) $total,
        'currency' => $currency,
        'order_status' => $orderStatus,
        'payment_status' => $paymentStatus,
        'tracking_number' => $trackingNumber,
        'courier_name' => $courierName,
        'courier_tracking_number' => $courierTrackingNumber,
        'courier_tracking_url' => $courierTrackingUrl,
        'estimated_delivery' => $estimatedDelivery,
        'created_at' => $createdAt,
        'updated_at' => $updatedAt,
        'items' => [],
        'gift_card_code' => null,
        'gift_card_amount' => 0.0,
    ];
    if (tracking_orders_have_gift_columns($connection)) {
        $gift = $connection->prepare('SELECT gift_card_code, gift_card_amount FROM inri_orders WHERE order_id = ?');
        $gift->bind_param('i', $orderId);
        $gift->execute();
        $gift->bind_result($giftCode, $giftAmount);
        if ($gift->fetch()) {
            $order['gift_card_code'] = $giftCode;
            $order['gift_card_amount'] = (float) $giftAmount;
        }
        $gift->close();
    }

    $itemStatement = $connection->prepare(
        "SELECT d.product_id, d.product_name, d.selected_size, d.selected_color, d.unit_price, d.quantity, d.line_total,
            COALESCE((
                SELECT media.image_path FROM inri_images media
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
    $itemStatement->bind_result($productId, $productName, $size, $color, $unitPrice, $quantity, $lineTotal, $image);
    while ($itemStatement->fetch()) {
        $order['items'][] = [
            'product_id' => $productId === null ? null : (int) $productId,
            'product_name' => $productName,
            'selected_size' => $size,
            'selected_color' => $color,
            'unit_price' => (float) $unitPrice,
            'quantity' => (int) $quantity,
            'line_total' => (float) $lineTotal,
            'product_image' => $image,
        ];
    }
    $itemStatement->close();

    return $order;
}

/**
 * Finds an order for the public tracking page. Both a tracking or order number
 * AND the email used at checkout must match, so strangers cannot look up orders.
 */
function tracking_find_order_id($connection, $identifier, $email)
{
    $identifier = strtoupper(trim((string) $identifier));
    $email = strtolower(trim((string) $email));
    if ($identifier === '' || $email === '' || strlen($identifier) > 50 || !preg_match('/\A[A-Z0-9._-]+\z/', $identifier)) {
        return null;
    }

    $statement = $connection->prepare(
        "SELECT order_id FROM inri_orders
        WHERE (UPPER(tracking_number) = ? OR UPPER(order_number) = ?)
            AND LOWER(customer_email) = ?
            AND payment_status = 'paid'
        LIMIT 1"
    );
    $statement->bind_param('sss', $identifier, $identifier, $email);
    $statement->execute();
    $statement->bind_result($orderId);
    $found = $statement->fetch();
    $statement->close();
    return $found ? (int) $orderId : null;
}

function tracking_delivery_estimate_text($order)
{
    if (!empty($order['estimated_delivery'])) {
        $timestamp = strtotime($order['estimated_delivery']);
        if ($timestamp !== false) {
            return 'Estimated delivery: ' . date('l, M j, Y', $timestamp);
        }
    }
    return strcasecmp((string) $order['delivery_country'], 'Ghana') === 0
        ? 'Estimated delivery: up to 3 working days or less'
        : 'Estimated delivery: about 7 working days';
}

/* ---------------------------- Couriers --------------------------------- */

/** Couriers the admin can pick, mapped to their kind (rider = local, Ghana-only). */
function tracking_couriers()
{
    return [
        '1NRI Rider' => 'rider',
        'Bolt' => 'rider',
        'Yango' => 'rider',
        'DHL Express' => 'dhl',
    ];
}

function tracking_courier_kind($courierName)
{
    $name = strtolower(trim((string) $courierName));
    if ($name === '') {
        return '';
    }
    if (strpos($name, 'dhl') !== false) {
        return 'dhl';
    }
    foreach (['rider', 'bolt', 'yango'] as $word) {
        if (strpos($name, $word) !== false) {
            return 'rider';
        }
    }
    return 'other';
}

/** Label for the phone number stored in courier_tracking_number. */
function tracking_courier_contact_label($courierName)
{
    $kind = tracking_courier_kind($courierName);
    if ($kind === 'rider') {
        return "Rider's phone number";
    }
    if ($kind === 'dhl') {
        return 'DHL support number';
    }
    return 'Courier contact number';
}

function tracking_courier_contact_hint($courierName)
{
    $kind = tracking_courier_kind($courierName);
    if ($kind === 'rider') {
        return 'Your rider may call you before arriving. You can also call them if you need to.';
    }
    if ($kind === 'dhl') {
        return tracking_dhl_notice();
    }
    return '';
}

function tracking_dhl_notice()
{
    return 'DHL will send you a link by email so you can track your parcel directly with them. We will also keep sending you updates from our end.';
}

/** tel: link target for a phone number (digits and a leading + only). */
function tracking_phone_href($number)
{
    $digits = preg_replace('/[^0-9+]/', '', (string) $number);
    $digits = ($digits !== '' && $digits[0] === '+' ? '+' : '') . str_replace('+', '', $digits);
    return $digits === '' || $digits === '+' ? '' : 'tel:' . $digits;
}

/* ---------------------------- Emails ----------------------------------- */

function tracking_email_layout($heading, $introHtml, $bodyHtml, $buttonUrl, $buttonLabel)
{
    $e = static function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };
    // Hidden preview line: what Gmail shows next to the subject in the inbox list.
    $preview = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $introHtml), ENT_QUOTES, 'UTF-8')));
    return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $e($heading) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f2ef;font-family:Helvetica,Arial,sans-serif;color:#111;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px;color:#f4f2ef;">' . $e($preview) . str_repeat('&#8204;&nbsp;', 40) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f2ef;padding:28px 12px;"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;">'
        . '<tr><td style="padding:28px 32px 8px;text-align:center;font-size:20px;letter-spacing:6px;font-weight:600;">1NRI</td></tr>'
        . '<tr><td style="padding:12px 32px 4px;text-align:center;font-size:18px;letter-spacing:2px;">' . $e($heading) . '</td></tr>'
        . '<tr><td style="padding:8px 32px 18px;text-align:center;font-size:14px;line-height:1.6;color:#4f4b47;">' . $introHtml . '</td></tr>'
        . ($buttonUrl !== '' ? '<tr><td align="center" style="padding:4px 32px 22px;"><a href="' . $e($buttonUrl) . '" style="display:inline-block;background:#111;color:#fff;text-decoration:none;padding:14px 26px;font-size:12px;letter-spacing:2px;">' . $e($buttonLabel) . '</a></td></tr>' : '')
        . '<tr><td style="padding:0 32px 28px;">' . $bodyHtml . '</td></tr>'
        . '<tr><td style="padding:18px 32px;border-top:1px solid #eee;text-align:center;font-size:11px;color:#8a857f;">You are receiving this email because you placed an order with 1NRI Worldwide.<br>Questions about your order? Just reply to this email.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function tracking_email_order_summary_html($order)
{
    $e = static function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };
    $c = $order['currency'];
    $rows = '';
    foreach ($order['items'] as $item) {
        $options = [];
        if ($item['selected_color'] !== null && $item['selected_color'] !== '') {
            $options[] = 'Colour: ' . $item['selected_color'];
        }
        if ($item['selected_size'] !== null && $item['selected_size'] !== '') {
            $options[] = 'Size: ' . $item['selected_size'];
        }
        $options[] = 'Qty: ' . $item['quantity'];
        $imageCell = '';
        if (!empty($item['product_image'])) {
            $imagePath = ltrim((string) $item['product_image'], '/');
            $imageUrl = preg_match('~^https?://~i', $imagePath) ? $imagePath : tracking_absolute_url($imagePath);
            $imageCell = '<img src="' . $e($imageUrl) . '" width="56" height="70" alt="" style="display:block;object-fit:cover;background:#efeeec;">';
        }
        $rows .= '<tr>'
            . '<td width="64" style="padding:10px 0;vertical-align:top;">' . $imageCell . '</td>'
            . '<td style="padding:10px 8px;vertical-align:top;font-size:13px;"><strong>' . $e($item['product_name']) . '</strong><br><span style="color:#77736f;font-size:12px;">' . $e(implode(' · ', $options)) . '</span></td>'
            . '<td style="padding:10px 0;vertical-align:top;text-align:right;font-size:13px;white-space:nowrap;">' . $e($c) . ' ' . number_format($item['line_total'], 2) . '</td>'
            . '</tr>';
    }

    $address = $e($order['delivery_address']);
    if ($order['delivery_apartment'] !== null && $order['delivery_apartment'] !== '') {
        $address .= '<br>' . $e($order['delivery_apartment']);
    }
    $location = array_filter([$order['delivery_city'], $order['delivery_region'], $order['delivery_country']], static function ($part) {
        return $part !== null && $part !== '';
    });
    if (count($location) > 0) {
        $address .= '<br>' . $e(implode(', ', $location));
    }

    $totals = '<tr><td style="padding:4px 0;color:#77736f;">Subtotal</td><td style="padding:4px 0;text-align:right;">' . $e($c) . ' ' . number_format($order['subtotal'], 2) . '</td></tr>'
        . '<tr><td style="padding:4px 0;color:#77736f;">Delivery</td><td style="padding:4px 0;text-align:right;">' . ($order['delivery_fee'] > 0 ? $e($c) . ' ' . number_format($order['delivery_fee'], 2) : (strcasecmp((string) $order['delivery_country'], 'Ghana') === 0 ? 'Paid on delivery' : 'DHL, paid separately')) . '</td></tr>';
    if ($order['discount'] > 0) {
        $totals .= '<tr><td style="padding:4px 0;color:#77736f;">Discount' . ($order['promo_code'] ? ' (' . $e($order['promo_code']) . ')' : '') . '</td><td style="padding:4px 0;text-align:right;">− ' . $e($c) . ' ' . number_format($order['discount'], 2) . '</td></tr>';
    }
    $giftAmount = (float) ($order['gift_card_amount'] ?? 0);
    if ($giftAmount > 0) {
        $totals .= '<tr><td style="padding:4px 0;color:#77736f;">Order total</td><td style="padding:4px 0;text-align:right;">' . $e($c) . ' ' . number_format($order['total_amount'], 2) . '</td></tr>'
            . '<tr><td style="padding:4px 0;color:#77736f;">Gift card' . ($order['gift_card_code'] ? ' (' . $e(function_exists('gift_card_mask_code') ? gift_card_mask_code($order['gift_card_code']) : $order['gift_card_code']) . ')' : '') . '</td><td style="padding:4px 0;text-align:right;">− ' . $e($c) . ' ' . number_format($giftAmount, 2) . '</td></tr>'
            . '<tr><td style="padding:10px 0 0;border-top:1px solid #eee;font-weight:600;">Paid with Paystack</td><td style="padding:10px 0 0;border-top:1px solid #eee;text-align:right;font-weight:600;">'
            . ($order['total_amount'] - $giftAmount < 0.01 ? 'Nothing — paid in full by gift card' : $e($c) . ' ' . number_format($order['total_amount'] - $giftAmount, 2)) . '</td></tr>';
    } else {
        $totals .= '<tr><td style="padding:10px 0 0;border-top:1px solid #eee;font-weight:600;">Total paid</td><td style="padding:10px 0 0;border-top:1px solid #eee;text-align:right;font-weight:600;">' . $e($c) . ' ' . number_format($order['total_amount'], 2) . '</td></tr>';
    }

    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;margin-bottom:18px;background:#faf9f7;">'
        . '<tr><td style="padding:14px 16px;"><span style="color:#77736f;font-size:11px;letter-spacing:1px;">ORDER NUMBER</span><br><strong>' . $e($order['order_number']) . '</strong></td>'
        . '<td style="padding:14px 16px;"><span style="color:#77736f;font-size:11px;letter-spacing:1px;">TRACKING NUMBER</span><br><strong>' . $e($order['tracking_number']) . '</strong></td></tr>'
        . '</table>'
        . '<p style="font-size:11px;letter-spacing:1px;color:#77736f;margin:0 0 4px;">ITEMS</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-bottom:1px solid #eee;">' . $rows . '</table>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;margin-top:10px;">' . $totals . '</table>'
        . '<p style="font-size:11px;letter-spacing:1px;color:#77736f;margin:22px 0 4px;">DELIVERING TO</p>'
        . '<p style="font-size:13px;line-height:1.6;margin:0;">' . $e($order['customer_name']) . '<br>' . $address . '<br>' . $e($order['customer_phone']) . '</p>'
        . '<p style="font-size:13px;margin:14px 0 0;">' . $e(tracking_delivery_estimate_text($order)) . '</p>';
}

function tracking_email_order_summary_text($order)
{
    $lines = [
        'Order number: ' . $order['order_number'],
        'Tracking number: ' . $order['tracking_number'],
        '',
        'Items:',
    ];
    foreach ($order['items'] as $item) {
        $options = [];
        if ($item['selected_color']) {
            $options[] = 'Colour ' . $item['selected_color'];
        }
        if ($item['selected_size']) {
            $options[] = 'Size ' . $item['selected_size'];
        }
        $lines[] = '- ' . $item['product_name'] . ' x' . $item['quantity']
            . (count($options) ? ' (' . implode(', ', $options) . ')' : '')
            . ' — ' . $order['currency'] . ' ' . number_format($item['line_total'], 2);
    }
    $lines[] = '';
    $giftAmount = (float) ($order['gift_card_amount'] ?? 0);
    if ($giftAmount > 0) {
        $lines[] = 'Order total: ' . $order['currency'] . ' ' . number_format($order['total_amount'], 2);
        $lines[] = 'Gift card' . (!empty($order['gift_card_code']) && function_exists('gift_card_mask_code') ? ' (' . gift_card_mask_code($order['gift_card_code']) . ')' : '') . ': -' . $order['currency'] . ' ' . number_format($giftAmount, 2);
        $lines[] = $order['total_amount'] - $giftAmount < 0.01
            ? 'Paid in full by gift card.'
            : 'Paid with Paystack: ' . $order['currency'] . ' ' . number_format($order['total_amount'] - $giftAmount, 2);
    } else {
        $lines[] = 'Total paid: ' . $order['currency'] . ' ' . number_format($order['total_amount'], 2);
    }
    $lines[] = 'Delivering to: ' . $order['customer_name'] . ', ' . $order['delivery_address']
        . ', ' . implode(', ', array_filter([$order['delivery_city'], $order['delivery_region'], $order['delivery_country']]));
    $lines[] = tracking_delivery_estimate_text($order);
    return implode("\r\n", $lines);
}

/** Order confirmation: sent once, when payment is confirmed. */
function tracking_send_confirmation_email($connection, $orderId, $eventId = null)
{
    $order = tracking_order_snapshot($connection, $orderId);
    if ($order === null || !inri_mail_is_configured()) {
        if ($eventId !== null) {
            tracking_mark_email($connection, $eventId, false);
        }
        return false;
    }

    $trackUrl = tracking_absolute_url(tracking_page_url($order['tracking_number'], $order['customer_email']));
    $firstName = trim(explode(' ', (string) $order['customer_name'])[0]);
    $intro = 'Hi ' . htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') . ', thank you for shopping with us. '
        . 'Your payment was successful and your order is now being processed. '
        . 'Use your tracking number to follow it all the way to your door.';
    $html = tracking_email_layout(
        'ORDER CONFIRMED',
        $intro,
        tracking_email_order_summary_html($order),
        $trackUrl,
        'TRACK YOUR ORDER'
    );
    $text = "Hi {$firstName},\r\n\r\nThank you for your order. Your payment was successful and your order is being processed.\r\n\r\n"
        . tracking_email_order_summary_text($order)
        . "\r\n\r\nTrack your order: " . $trackUrl . "\r\n";

    $sent = inri_send_mail(
        $order['customer_email'],
        'Your 1NRI order ' . $order['order_number'] . ' is confirmed',
        $html,
        $text
    );
    if ($eventId !== null) {
        tracking_mark_email($connection, $eventId, $sent);
    }
    return $sent;
}

/** Tracking update email for one event. */
function tracking_send_update_email($connection, $orderId, $eventId)
{
    $order = tracking_order_snapshot($connection, $orderId);
    $event = null;
    if ($order !== null) {
        foreach (tracking_events($connection, $orderId) as $candidate) {
            if ($candidate['id'] === (int) $eventId) {
                $event = $candidate;
                break;
            }
        }
    }
    if ($order === null || $event === null || !inri_mail_is_configured()) {
        tracking_mark_email($connection, $eventId, false);
        return false;
    }

    $stages = tracking_stages();
    $e = static function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };
    $trackUrl = tracking_absolute_url(tracking_page_url($order['tracking_number'], $order['customer_email']));
    $message = $stages[$event['stage']]['message'] ?? 'There is a new update on your order.';

    $details = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;background:#faf9f7;margin-bottom:18px;">'
        . '<tr><td style="padding:14px 16px;"><span style="color:#77736f;font-size:11px;letter-spacing:1px;">STATUS</span><br><strong>' . $e($event['title']) . '</strong>'
        . ($event['location'] ? '<br><span style="color:#77736f;">' . $e($event['location']) . '</span>' : '')
        . ($event['note'] ? '<p style="margin:10px 0 0;line-height:1.6;">' . nl2br($e($event['note'])) . '</p>' : '')
        . '</td></tr></table>';
    $courierText = '';
    if ($order['courier_name'] || $order['courier_tracking_number']) {
        $phone = (string) $order['courier_tracking_number'];
        $phoneHref = tracking_phone_href($phone);
        $hint = tracking_courier_contact_hint($order['courier_name']);
        $details .= '<p style="font-size:13px;line-height:1.6;margin:0 0 14px;">Delivery by: <strong>' . $e($order['courier_name'] ?: '—') . '</strong>'
            . ($phone !== '' ? '<br>' . $e(tracking_courier_contact_label($order['courier_name'])) . ': <strong>'
                . ($phoneHref !== '' ? '<a href="' . $e($phoneHref) . '" style="color:#111;">' . $e($phone) . '</a>' : $e($phone)) . '</strong>' : '')
            . ($order['courier_tracking_url'] ? '<br><a href="' . $e($order['courier_tracking_url']) . '" style="color:#111;">Track with the courier</a>' : '')
            . ($hint !== '' ? '<br><span style="color:#77736f;">' . $e($hint) . '</span>' : '')
            . '</p>';
        $courierText = "\r\n\r\nDelivery by: " . ($order['courier_name'] ?: '-')
            . ($phone !== '' ? "\r\n" . tracking_courier_contact_label($order['courier_name']) . ': ' . $phone : '')
            . ($hint !== '' ? "\r\n" . $hint : '');
    }
    $details .= tracking_email_order_summary_html($order);

    $html = tracking_email_layout(strtoupper($event['title']), $e($message), $details, $trackUrl, 'TRACK YOUR ORDER');
    $text = $message . "\r\n\r\nStatus: " . $event['title']
        . ($event['location'] ? "\r\nLocation: " . $event['location'] : '')
        . ($event['note'] ? "\r\n" . $event['note'] : '')
        . $courierText
        . "\r\n\r\n" . tracking_email_order_summary_text($order)
        . "\r\n\r\nTrack your order: " . $trackUrl . "\r\n";

    $sent = inri_send_mail(
        $order['customer_email'],
        'Order ' . $order['order_number'] . ': ' . $event['title'],
        $html,
        $text
    );
    tracking_mark_email($connection, $eventId, $sent);
    return $sent;
}

/**
 * Called after a payment is confirmed: gives the order a tracking number,
 * records "Payment confirmed" and emails the customer. Safe to call twice.
 */
function tracking_on_payment_confirmed($connection, $orderId)
{
    if (!tracking_ensure_schema($connection)) {
        return;
    }
    try {
        tracking_assign_number($connection, $orderId);

        $existing = $connection->prepare(
            "SELECT tracking_event_id FROM inri_order_tracking WHERE order_id = ? AND stage = 'confirmed' LIMIT 1"
        );
        $existing->bind_param('i', $orderId);
        $existing->execute();
        $existing->bind_result($existingEventId);
        $alreadyConfirmed = $existing->fetch();
        $existing->close();
        if ($alreadyConfirmed) {
            return;
        }

        $eventId = tracking_add_event($connection, $orderId, 'confirmed', null, null, null);
        tracking_send_confirmation_email($connection, $orderId, $eventId);
    } catch (Throwable $exception) {
        error_log('INRI tracking setup after payment failed: ' . $exception->getMessage());
    }
}

/**
 * Gives older paid orders (from before tracking existed) a tracking number.
 * No email is sent for these.
 */
function tracking_backfill_paid_order($connection, $orderId)
{
    if (!tracking_ensure_schema($connection)) {
        return null;
    }
    try {
        return tracking_assign_number($connection, $orderId);
    } catch (Throwable $exception) {
        error_log('INRI tracking backfill failed: ' . $exception->getMessage());
        return null;
    }
}
