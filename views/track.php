<?php
require_once __DIR__ . '/../core/core.php';
require_once __DIR__ . '/../core/tracking_helpers.php';

// Members only: sign in, then come back to this exact page.
require_login($_SERVER['REQUEST_URI'] ?? null);

$pageTitle = 'Track your order — INRI';
$bodyClass = 'interior-page track-page';

$readParam = static function ($name, $maxLength) {
    $value = isset($_GET[$name]) && is_string($_GET[$name]) ? trim($_GET[$name]) : '';
    return substr($value, 0, $maxLength);
};
$identifier = $readParam('tracking', 50);
if ($identifier === '') {
    $identifier = $readParam('order', 50);
}
$email = $readParam('email', 191);
$order = null;
$events = [];
$lookupError = '';
$isOwner = false;

// Signed-in customers (and admins) can open their own orders without typing the email.
$sessionCustomerId = is_logged_in() ? (int) ($_SESSION['customer_id'] ?? 0) : 0;

// Slow down guessing: at most 10 failed lookups per 15 minutes per visitor.
$attempts = $_SESSION['track_failed_attempts'] ?? [];
$attempts = array_values(array_filter(is_array($attempts) ? $attempts : [], static function ($time) {
    return is_int($time) && $time > time() - 900;
}));
$_SESSION['track_failed_attempts'] = $attempts;

if ($identifier !== '') {
    if (count($attempts) >= 10) {
        $lookupError = 'Too many attempts. Please wait a few minutes and try again.';
    } elseif (!preg_match('/\A[A-Za-z0-9._-]{1,50}\z/', $identifier)) {
        $lookupError = 'Enter a valid tracking or order number.';
    } else {
        try {
            $connection = (new Database())->getConnection();
            $schemaReady = tracking_ensure_schema($connection);
            $orderId = null;

            if ($email !== '') {
                $orderId = $schemaReady ? tracking_find_order_id($connection, $identifier, $email) : null;
            } elseif ($sessionCustomerId > 0) {
                $upper = strtoupper($identifier);
                $statement = $connection->prepare(
                    "SELECT order_id, customer_id FROM inri_orders
                    WHERE (UPPER(order_number) = ?" . ($schemaReady ? ' OR UPPER(tracking_number) = ?' : '') . ")
                        AND payment_status = 'paid'
                    LIMIT 1"
                );
                if ($schemaReady) {
                    $statement->bind_param('ss', $upper, $upper);
                } else {
                    $statement->bind_param('s', $upper);
                }
                $statement->execute();
                $statement->bind_result($foundId, $foundCustomer);
                if ($statement->fetch() && ((int) $foundCustomer === $sessionCustomerId || is_admin())) {
                    $orderId = (int) $foundId;
                }
                $statement->close();
            }

            if ($orderId === null) {
                $_SESSION['track_failed_attempts'][] = time();
                $lookupError = $email === '' && $sessionCustomerId === 0
                    ? 'Enter the email address you used at checkout.'
                    : 'We could not find a paid order with those details. Check the number and the email used at checkout.';
            } else {
                if ($schemaReady) {
                    tracking_backfill_paid_order($connection, $orderId);
                }
                $order = tracking_order_snapshot($connection, $orderId);
                $events = $schemaReady ? tracking_events($connection, $orderId) : [];
                $isOwner = $sessionCustomerId > 0
                    && ($order['customer_id'] === $sessionCustomerId || is_admin());
            }
        } catch (mysqli_sql_exception $exception) {
            error_log('INRI order tracking lookup failed: ' . $exception->getMessage());
            $lookupError = 'Tracking is temporarily unavailable. Please try again shortly.';
        }
    }
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$formatDateTime = static function ($value) {
    $timestamp = strtotime((string) $value);
    return $timestamp === false ? '' : date('D, M j, Y · g:i A', $timestamp);
};
$resolveImage = static function ($imagePath) {
    $imagePath = trim((string) $imagePath);
    if ($imagePath === '') {
        return '';
    }
    if (preg_match('~^(https?:)?//~i', $imagePath)) {
        return $imagePath;
    }
    $imagePath = ltrim($imagePath, '/');
    return app_url(strpos($imagePath, 'images/') === 0 ? $imagePath : 'images/' . $imagePath);
};

include __DIR__ . '/layout/header.php';
?>

<main class="track-main">
    <header class="track-heading">
        <p class="eyebrow">CLIENT SERVICES</p>
        <h1>TRACK YOUR ORDER</h1>
        <p>Enter the tracking number from your confirmation email (or your order number) and the email you used at checkout.</p>
    </header>

    <form class="track-form" method="get" action="<?php echo $escape(app_url('views/track.php')); ?>">
        <label>
            <span>TRACKING OR ORDER NUMBER</span>
            <input name="tracking" type="text" value="<?php echo $escape($identifier); ?>" placeholder="e.g. 1NRI-7K3P-9QXD" maxlength="50" autocomplete="off" required>
        </label>
        <label>
            <span>EMAIL ADDRESS<?php echo $sessionCustomerId > 0 ? ' (OPTIONAL WHEN SIGNED IN)' : ''; ?></span>
            <input name="email" type="email" value="<?php echo $escape($email); ?>" placeholder="you@example.com" maxlength="191" autocomplete="email" <?php echo $sessionCustomerId > 0 ? '' : 'required'; ?>>
        </label>
        <button type="submit">TRACK ORDER</button>
    </form>

    <?php if ($lookupError !== ''): ?>
        <p class="track-error" role="alert"><?php echo $escape($lookupError); ?></p>
    <?php endif; ?>

    <?php if ($order !== null): ?>
        <?php
        $stages = tracking_stages();
        $currentRank = tracking_current_rank($order['order_status'], $events);
        $latest = $events[0] ?? null;
        $headline = $latest !== null ? $latest['title'] : ($stages['confirmed']['label']);
        $headlineMessage = $latest !== null
            ? ($stages[$latest['stage']]['message'] ?? '')
            : $stages['confirmed']['message'];
        if ($order['order_status'] === 'cancelled') {
            $headline = 'Cancelled';
            $headlineMessage = 'This order was cancelled. Contact us if you have any questions.';
        }
        $location = array_filter([$order['delivery_city'], $order['delivery_region'], $order['delivery_country']], static function ($part) {
            return $part !== null && $part !== '';
        });
        ?>
        <section class="track-result" aria-live="polite">
            <div class="track-summary">
                <div>
                    <span>TRACKING NUMBER</span>
                    <strong><?php echo $escape($order['tracking_number'] ?: '—'); ?></strong>
                </div>
                <div>
                    <span>ORDER NUMBER</span>
                    <strong><?php echo $escape($order['order_number']); ?></strong>
                </div>
                <div>
                    <span>ORDER DATE</span>
                    <strong><?php echo $escape(date('M j, Y', strtotime($order['created_at']))); ?></strong>
                </div>
                <div>
                    <span>DELIVERING TO</span>
                    <strong><?php echo $escape(implode(', ', $location) ?: '—'); ?></strong>
                </div>
            </div>

            <div class="track-status">
                <p class="track-status-label">CURRENT STATUS</p>
                <h2><?php echo $escape(strtoupper($headline)); ?></h2>
                <p><?php echo $escape($headlineMessage); ?></p>
                <?php if ($order['order_status'] !== 'delivered' && $order['order_status'] !== 'cancelled'): ?>
                    <p class="track-estimate"><?php echo $escape(tracking_delivery_estimate_text($order)); ?></p>
                <?php endif; ?>
            </div>

            <?php if ($order['order_status'] !== 'cancelled'): ?>
                <ol class="track-progress" aria-label="Delivery progress">
                    <?php foreach (tracking_progress_steps() as $rank => $label): ?>
                        <?php
                        $stateClass = $rank < $currentRank ? 'is-done' : ($rank === $currentRank ? 'is-current' : '');
                        ?>
                        <li class="<?php echo $stateClass; ?>" <?php echo $rank === $currentRank ? 'aria-current="step"' : ''; ?>>
                            <span class="track-progress-dot" aria-hidden="true"><?php echo $rank <= $currentRank ? '✓' : $rank; ?></span>
                            <span class="track-progress-label"><?php echo $escape($label); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>

            <?php
            $courierKind = tracking_courier_kind($order['courier_name']);
            $courierPhone = (string) $order['courier_tracking_number'];
            $courierPhoneHref = tracking_phone_href($courierPhone);
            $courierHint = tracking_courier_contact_hint($order['courier_name']);
            ?>
            <?php if ($order['courier_name'] || $courierPhone !== ''): ?>
                <div class="track-courier">
                    <p><span><?php echo $courierKind === 'dhl' ? 'SHIPPED WITH' : 'DELIVERY BY'; ?></span> <?php echo $escape($order['courier_name'] ?: '—'); ?></p>
                    <?php if ($courierPhone !== ''): ?>
                        <p>
                            <span><?php echo $escape(strtoupper(tracking_courier_contact_label($order['courier_name']))); ?></span>
                            <?php if ($courierPhoneHref !== ''): ?>
                                <a href="<?php echo $escape($courierPhoneHref); ?>"><?php echo $escape($courierPhone); ?></a>
                            <?php else: ?>
                                <?php echo $escape($courierPhone); ?>
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                    <?php if ($order['courier_tracking_url']): ?>
                        <a href="<?php echo $escape($order['courier_tracking_url']); ?>" target="_blank" rel="noopener noreferrer">TRACK WITH THE COURIER ↗</a>
                    <?php endif; ?>
                    <?php if ($courierHint !== ''): ?>
                        <p class="track-courier-hint"><?php echo $escape($courierHint); ?></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($courierKind === 'dhl'): ?>
                <div class="delivery-notice" data-dhl-notice data-dhl-notice-key="<?php echo $escape('inri-dhl-notice-' . $order['order_number']); ?>" hidden>
                    <div class="delivery-notice-backdrop" data-dhl-notice-close></div>
                    <section class="delivery-notice-dialog" role="dialog" aria-modal="true" aria-labelledby="dhl-notice-title" aria-describedby="dhl-notice-message">
                        <p class="eyebrow">YOUR ORDER IS WITH DHL EXPRESS</p>
                        <h2 id="dhl-notice-title">WATCH YOUR EMAIL</h2>
                        <p id="dhl-notice-message"><?php echo $escape(tracking_dhl_notice()); ?></p>
                        <?php if ($courierPhone !== ''): ?>
                            <p>DHL support: <?php echo $courierPhoneHref !== '' ? '<a href="' . $escape($courierPhoneHref) . '">' . $escape($courierPhone) . '</a>' : $escape($courierPhone); ?></p>
                        <?php endif; ?>
                        <div class="delivery-notice-actions">
                            <button type="button" class="delivery-notice-confirm" data-dhl-notice-close>GOT IT</button>
                        </div>
                    </section>
                </div>
            <?php endif; ?>

            <div class="track-columns">
                <section class="track-timeline-panel">
                    <h3>TRACKING HISTORY</h3>
                    <ol class="track-timeline">
                        <?php foreach ($events as $index => $event): ?>
                            <li class="<?php echo $index === 0 ? 'is-latest' : ''; ?>">
                                <time datetime="<?php echo $escape($event['created_at']); ?>"><?php echo $escape($formatDateTime($event['created_at'])); ?></time>
                                <strong><?php echo $escape($event['title']); ?></strong>
                                <?php if ($event['location']): ?>
                                    <span class="track-timeline-location"><?php echo $escape($event['location']); ?></span>
                                <?php endif; ?>
                                <?php if ($event['note']): ?>
                                    <p><?php echo nl2br($escape($event['note'])); ?></p>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                        <li>
                            <time datetime="<?php echo $escape($order['created_at']); ?>"><?php echo $escape($formatDateTime($order['created_at'])); ?></time>
                            <strong>Order placed</strong>
                        </li>
                    </ol>
                </section>

                <section class="track-items-panel">
                    <h3>IN THIS ORDER</h3>
                    <ul class="track-items">
                        <?php foreach ($order['items'] as $item): ?>
                            <?php $imageUrl = $resolveImage($item['product_image']); ?>
                            <li>
                                <span class="track-item-image">
                                    <?php if ($imageUrl !== ''): ?>
                                        <img src="<?php echo $escape($imageUrl); ?>" alt="" loading="lazy">
                                    <?php endif; ?>
                                </span>
                                <span class="track-item-copy">
                                    <strong><?php echo $escape($item['product_name']); ?></strong>
                                    <small>
                                        <?php if ($item['selected_color']): ?>Colour <?php echo $escape($item['selected_color']); ?> · <?php endif; ?>
                                        <?php if ($item['selected_size']): ?>Size <?php echo $escape($item['selected_size']); ?> · <?php endif; ?>
                                        Qty <?php echo (int) $item['quantity']; ?>
                                    </small>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($isOwner): ?>
                        <div class="track-address">
                            <h3>DELIVERY ADDRESS</h3>
                            <p>
                                <?php echo $escape($order['customer_name']); ?><br>
                                <?php echo nl2br($escape($order['delivery_address'])); ?>
                                <?php if ($order['delivery_apartment']): ?><br><?php echo $escape($order['delivery_apartment']); ?><?php endif; ?>
                                <br><?php echo $escape(implode(', ', $location)); ?>
                            </p>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </section>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
