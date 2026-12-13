<?php
require_once __DIR__ . '/../../core/core.php';
require_once __DIR__ . '/../../core/address_helpers.php';
require_once __DIR__ . '/../../core/tracking_helpers.php';
require_login();

$requestedTab = isset($_GET['tab']) && is_string($_GET['tab']) ? $_GET['tab'] : 'profile';
$tab = [
    'shipping' => 'addresses',
    'pre-orders' => 'orders',
][$requestedTab] ?? $requestedTab;
if (!in_array($tab, ['profile', 'orders', 'addresses'], true)) {
    $tab = 'profile';
}
$trackedOrderNumber = isset($_GET['track']) && is_string($_GET['track'])
    && preg_match('/\A[A-Za-z0-9._-]{1,50}\z/', $_GET['track'])
    ? $_GET['track']
    : '';

$pageTitle = 'My account — INRI';
$bodyClass = 'interior-page account-page';
$accountName = trim((string) ($_SESSION['first_name'] ?? '') . ' ' . (string) ($_SESSION['last_name'] ?? ''));
$orders = [];
$savedAddresses = [];
$pageError = false;

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

if ($tab === 'orders') {
    try {
        $database = new Database();
        $connection = $database->getConnection();
        $trackingReady = tracking_ensure_schema($connection);
        $statement = $connection->prepare(
            'SELECT order_id, order_number, created_at, updated_at, total_amount, order_status, payment_status, '
            . ($trackingReady ? 'tracking_number' : 'NULL') . '
            FROM inri_orders WHERE customer_id = ? ORDER BY created_at DESC LIMIT 50'
        );
        $customerId = (int) $_SESSION['customer_id'];
        $statement->bind_param('i', $customerId);
        $statement->execute();
        $statement->bind_result($orderId, $orderNumber, $createdAt, $updatedAt, $totalAmount, $orderStatus, $paymentStatus, $trackingNumber);
        while ($statement->fetch()) {
            $orders[(int) $orderId] = [
                'items' => [],
                'order_number' => $orderNumber,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
                'total_amount' => (float) $totalAmount,
                'order_status' => $orderStatus,
                'payment_status' => $paymentStatus,
                'tracking_number' => $trackingNumber,
                'latest_event' => null,
            ];
        }
        $statement->close();

        if ($trackingReady) {
            foreach ($orders as $id => $orderRow) {
                if ($orderRow['payment_status'] !== 'paid') {
                    continue;
                }
                if (empty($orderRow['tracking_number'])) {
                    $orders[$id]['tracking_number'] = tracking_backfill_paid_order($connection, $id);
                }
                $orders[$id]['latest_event'] = tracking_events($connection, $id)[0] ?? null;
            }
        }

        if (count($orders) > 0) {
            $orderIds = array_keys($orders);
            $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
            $itemStatement = $connection->prepare(
                "SELECT d.order_id, d.product_id, d.product_name, d.selected_size, d.selected_color, d.unit_price, d.quantity, d.line_total,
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
                $itemSize,
                $itemColor,
                $itemUnitPrice,
                $itemQuantity,
                $itemLineTotal,
                $itemImage
            );
            while ($itemStatement->fetch()) {
                $orders[(int) $itemOrderId]['items'][] = [
                    'product_id' => $itemProductId === null ? null : (int) $itemProductId,
                    'product_name' => $itemName,
                    'selected_size' => $itemSize,
                    'selected_color' => $itemColor,
                    'unit_price' => (float) $itemUnitPrice,
                    'quantity' => (int) $itemQuantity,
                    'line_total' => (float) $itemLineTotal,
                    'product_image' => $itemImage,
                ];
            }
            $itemStatement->close();
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI account order lookup failed: ' . $exception->getMessage());
        $pageError = true;
    }
}

if ($tab === 'addresses') {
    try {
        $database = new Database();
        $statement = $database->getConnection()->prepare(
            'SELECT address_id, address_label, first_name, last_name, country, region, address, apartment, phone
            FROM inri_customer_addresses
            WHERE customer_id = ?
            ORDER BY created_at DESC, address_id DESC'
        );
        $customerId = (int) $_SESSION['customer_id'];
        $statement->bind_param('i', $customerId);
        $statement->execute();
        $statement->bind_result($addressId, $addressLabel, $firstName, $lastName, $country, $region, $address, $apartment, $phone);
        while ($statement->fetch()) {
            $savedAddresses[] = [
                'address_id' => (int) $addressId,
                'address_label' => $addressLabel,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'country' => $country,
                'region' => $region,
                'address' => $address,
                'apartment' => $apartment,
                'phone' => $phone,
            ];
        }
        $statement->close();
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI account address lookup failed: ' . $exception->getMessage());
        $pageError = true;
    }
}

$accountMessage = $_SESSION['account_message'] ?? '';
$accountMessageType = $_SESSION['account_message_type'] ?? 'error';
unset($_SESSION['account_message'], $_SESSION['account_message_type']);
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

include __DIR__ . '/../layout/header.php';
?>

<main class="account-main">
    <header class="account-topline">
        <h1>MY ACCOUNT</h1>
        <div class="account-topline-links">
            <?php if (is_admin()): ?>
                <a href="<?php echo $escape(app_url('views/admin/index.php')); ?>">ADMIN DASHBOARD</a>
            <?php endif; ?>
            <a href="<?php echo $escape(app_url('logout.php')); ?>">SIGN OUT</a>
        </div>
    </header>

    <nav class="account-tabs" aria-label="Account sections">
        <?php foreach (['profile' => 'PROFILE', 'orders' => 'ORDERS', 'addresses' => 'SAVED ADDRESSES'] as $tabKey => $tabLabel): ?>
            <a href="<?php echo $escape(app_url('views/account/my_account.php?tab=' . $tabKey)); ?>" class="<?php echo $tab === $tabKey ? 'is-active' : ''; ?>" <?php echo $tab === $tabKey ? 'aria-current="page"' : ''; ?>>
                <?php echo $tabLabel; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($accountMessage !== ''): ?>
        <p class="account-message account-message--<?php echo $escape($accountMessageType); ?>" role="status"><?php echo $escape($accountMessage); ?></p>
    <?php endif; ?>

    <?php if ($pageError): ?>
        <p class="account-message account-message--error" role="alert">This account section could not be loaded. Please try again later.</p>
    <?php elseif ($tab === 'profile'): ?>
        <form class="account-profile-form" method="post" enctype="multipart/form-data" action="<?php echo $escape(app_url('actions/update_account_action.php')); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
            <div class="profile-photo-editor">
                <?php if (!empty($_SESSION['profile_image'])): ?>
                    <img src="<?php echo $escape(app_url($_SESSION['profile_image'])); ?>" alt="Your profile photo" class="profile-avatar">
                <?php else: ?>
                    <div class="profile-avatar profile-avatar--empty" aria-hidden="true">
                        <svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.5"></circle><path d="M4.5 21a7.5 7.5 0 0 1 15 0"></path></svg>
                    </div>
                <?php endif; ?>
                <label class="profile-photo-label">
                    CHANGE PHOTO
                    <input type="file" name="profile_image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                </label>
                <small>JPG, PNG or WebP. Maximum 5 MB.</small>
            </div>

            <section class="profile-fields" aria-labelledby="personal-information-title">
                <h2 id="personal-information-title">PERSONAL INFORMATION</h2>
                <div class="profile-name-fields">
                    <label>
                        <span>First name</span>
                        <input name="first_name" type="text" maxlength="100" value="<?php echo $escape($_SESSION['first_name'] ?? ''); ?>" required>
                    </label>
                    <label>
                        <span>Last name</span>
                        <input name="last_name" type="text" maxlength="100" value="<?php echo $escape($_SESSION['last_name'] ?? ''); ?>" required>
                    </label>
                </div>
                <label class="profile-full-field">
                    <span>Email</span>
                    <input type="email" value="<?php echo $escape($_SESSION['email'] ?? ''); ?>" readonly>
                    <small>Email changes are not available yet.</small>
                </label>
                <label class="profile-full-field">
                    <span>Phone number</span>
                    <input name="phone" type="tel" autocomplete="tel" maxlength="30" placeholder="+233 24 123 4567" value="<?php echo $escape($_SESSION['phone'] ?? ''); ?>">
                </label>
                <button class="account-save-button" type="submit">SAVE CHANGES</button>
            </section>
        </form>
    <?php elseif ($tab === 'orders'): ?>
        <section class="account-content-panel">
            <h2>YOUR ORDERS</h2>
            <?php if (count($orders) === 0): ?>
                <p>You don’t have any orders yet.</p>
                <a href="<?php echo $escape(app_url('views/all_products.php')); ?>">SHOP THE COLLECTION</a>
            <?php else: ?>
                <div class="account-order-list">
                    <?php foreach ($orders as $order): ?>
                        <?php
                        $trackingId = 'track-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $order['order_number']);
                        $trackingMessages = [
                            'pending' => 'Your order is awaiting payment confirmation.',
                            'processing' => 'Payment is confirmed and your order is being prepared.',
                            'shipped' => 'Your order has shipped.',
                            'delivered' => 'Your order has been delivered.',
                            'cancelled' => 'This order was cancelled.',
                        ];
                        $trackingMessage = $trackingMessages[$order['order_status']] ?? 'Your order status will be updated here.';
                        $updatedTimestamp = strtotime($order['updated_at']);
                        $updatedDate = $updatedTimestamp === false ? '' : date('M j, Y', $updatedTimestamp);
                        ?>
                        <article>
                            <div>
                                <strong><?php echo $escape($order['order_number']); ?></strong>
                                <span><?php echo $escape(date('M j, Y', strtotime($order['created_at']))); ?></span>
                            </div>
                            <div>
                                <span><?php echo $escape(ucfirst($order['order_status'])); ?></span>
                                <strong>GHS <?php echo number_format($order['total_amount'], 2); ?></strong>
                            </div>
                            <details class="account-order-track" id="<?php echo $escape($trackingId); ?>"<?php echo $trackedOrderNumber === $order['order_number'] ? ' open' : ''; ?>>
                                <summary>TRACK ORDER</summary>
                                <div class="account-order-track-panel">
                                    <?php if (!empty($order['tracking_number'])): ?>
                                        <p>Tracking number: <strong><?php echo $escape($order['tracking_number']); ?></strong></p>
                                    <?php endif; ?>
                                    <?php if ($order['latest_event'] !== null): ?>
                                        <p>Latest update: <strong><?php echo $escape($order['latest_event']['title']); ?></strong><?php echo $order['latest_event']['location'] ? ' · ' . $escape($order['latest_event']['location']) : ''; ?></p>
                                    <?php else: ?>
                                        <p><?php echo $escape($trackingMessage); ?></p>
                                    <?php endif; ?>
                                    <p>Payment: <strong><?php echo $escape(ucfirst($order['payment_status'])); ?></strong></p>
                                    <p>Order status: <strong><?php echo $escape(ucfirst($order['order_status'])); ?></strong></p>
                                    <?php if ($updatedDate !== ''): ?>
                                        <p>Last updated: <strong><?php echo $escape($updatedDate); ?></strong></p>
                                    <?php endif; ?>
                                    <?php if ($order['payment_status'] === 'paid'): ?>
                                        <a class="account-order-track-link" href="<?php echo $escape(app_url('views/track.php?order=' . rawurlencode($order['order_number']))); ?>">VIEW FULL TRACKING →</a>
                                    <?php endif; ?>
                                </div>
                            </details>
                            <?php if (count($order['items']) > 0): ?>
                                <ul class="account-order-items" aria-label="<?php echo $escape('Items in order ' . $order['order_number']); ?>">
                                    <?php foreach ($order['items'] as $item): ?>
                                        <?php
                                        $itemImagePath = trim((string) $item['product_image']);
                                        $itemUrl = $item['product_id'] === null
                                            ? ''
                                            : app_url('views/single_product.php?id=' . $item['product_id']);
                                        ?>
                                        <li class="account-order-item">
                                            <?php if ($itemUrl !== ''): ?>
                                                <a class="account-order-item-image" href="<?php echo $escape($itemUrl); ?>" aria-label="<?php echo $escape('View ' . $item['product_name']); ?>">
                                            <?php else: ?>
                                                <span class="account-order-item-image">
                                            <?php endif; ?>
                                                <?php if ($itemImagePath !== ''): ?>
                                                    <img src="<?php echo $escape(app_url($itemImagePath)); ?>" alt="<?php echo $escape($item['product_name']); ?>" loading="lazy">
                                                <?php endif; ?>
                                            <?php echo $itemUrl !== '' ? '</a>' : '</span>'; ?>
                                            <div class="account-order-item-copy">
                                                <?php if ($itemUrl !== ''): ?>
                                                    <a href="<?php echo $escape($itemUrl); ?>"><strong><?php echo $escape($item['product_name']); ?></strong></a>
                                                <?php else: ?>
                                                    <strong><?php echo $escape($item['product_name']); ?></strong>
                                                <?php endif; ?>
                                                <span>
                                                    <?php if ($item['selected_color'] !== null && $item['selected_color'] !== ''): ?>
                                                        Colour <?php echo $escape($item['selected_color']); ?> ·
                                                    <?php endif; ?>
                                                    <?php if ($item['selected_size'] !== null && $item['selected_size'] !== ''): ?>
                                                        Size <?php echo $escape($item['selected_size']); ?> ·
                                                    <?php endif; ?>
                                                    Qty <?php echo (int) $item['quantity']; ?> ·
                                                    GHS <?php echo number_format($item['unit_price'], 2); ?> each
                                                </span>
                                            </div>
                                            <strong class="account-order-item-total">GHS <?php echo number_format($item['line_total'], 2); ?></strong>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <section class="account-content-panel">
            <header class="saved-addresses-heading">
                <div>
                    <p class="eyebrow">03 / SAVED ADDRESSES</p>
                    <h2>SAVED ADDRESSES (<?php echo count($savedAddresses); ?>)</h2>
                </div>
                <button class="account-add-address-link" type="button" aria-controls="add-address" aria-expanded="false" data-address-form-toggle>+ ADD NEW</button>
            </header>

            <?php if (count($savedAddresses) === 0): ?>
                <div class="saved-address-empty">
                    <strong>NO SAVED ADDRESSES</strong>
                    <p>Add an address to save time during checkout.</p>
                </div>
            <?php else: ?>
                <div class="saved-address-list">
                    <?php foreach ($savedAddresses as $savedAddress): ?>
                        <article class="saved-address-card">
                            <div>
                                <h3><?php echo $escape($savedAddress['address_label']); ?></h3>
                                <p><?php echo $escape(trim($savedAddress['first_name'] . ' ' . $savedAddress['last_name'])); ?></p>
                                <address>
                                    <?php echo nl2br($escape($savedAddress['address'])); ?>
                                    <?php if ($savedAddress['apartment'] !== null && $savedAddress['apartment'] !== ''): ?>
                                        <br><?php echo $escape($savedAddress['apartment']); ?>
                                    <?php endif; ?>
                                    <?php if ($savedAddress['region'] !== null && $savedAddress['region'] !== ''): ?>
                                        <br><?php echo $escape($savedAddress['region']); ?>
                                    <?php endif; ?>
                                    <br><?php echo $escape($savedAddress['country']); ?>
                                    <br><?php echo $escape($savedAddress['phone']); ?>
                                </address>
                            </div>
                            <form method="post" action="<?php echo $escape(app_url('actions/manage_address_action.php')); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="address_id" value="<?php echo (int) $savedAddress['address_id']; ?>">
                                <button class="saved-address-remove" type="submit">REMOVE</button>
                            </form>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <details class="account-add-address" id="add-address">
                <summary>ADD NEW ADDRESS</summary>
                <form class="account-address-form" method="post" action="<?php echo $escape(app_url('actions/manage_address_action.php')); ?>" data-region-form>
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                    <input type="hidden" name="action" value="save">
                    <label>
                        ADDRESS LABEL
                        <input name="address_label" type="text" maxlength="80" placeholder="Home, work, etc.">
                    </label>
                    <div class="checkout-form-row">
                        <label>
                            FIRST NAME
                            <input name="first_name" type="text" maxlength="100" value="<?php echo $escape($_SESSION['first_name'] ?? ''); ?>" autocomplete="given-name" required>
                        </label>
                        <label>
                            LAST NAME
                            <input name="last_name" type="text" maxlength="100" value="<?php echo $escape($_SESSION['last_name'] ?? ''); ?>" autocomplete="family-name" required>
                        </label>
                    </div>
                    <label>
                        COUNTRY
                        <select name="country" autocomplete="country-name" required data-delivery-country>
                            <?php foreach (delivery_country_options() as $countryValue => $countryLabel): ?>
                                <option value="<?php echo $escape($countryValue); ?>" <?php echo $countryValue === 'Ghana' ? 'selected' : ''; ?>><?php echo $escape($countryLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label data-region-label>
                        <span data-region-label-text>REGION (OPTIONAL)</span>
                        <select name="region" autocomplete="address-level1" data-region-ghana>
                            <option value="">SELECT A REGION (OPTIONAL)</option>
                            <?php foreach (delivery_ghana_regions() as $regionValue => $regionLabel): ?>
                                <option value="<?php echo $escape($regionValue); ?>"><?php echo $escape($regionLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input name="region" type="text" maxlength="100" autocomplete="address-level1" data-region-international hidden disabled>
                    </label>
                    <label>
                        ADDRESS
                        <textarea name="address" rows="2" maxlength="4000" autocomplete="street-address" required></textarea>
                    </label>
                    <label>
                        APARTMENT, SUITE, ETC. (OPTIONAL)
                        <input name="apartment" type="text" maxlength="200" autocomplete="address-line2">
                    </label>
                    <div class="checkout-phone-field">
                        <span>PHONE NUMBER</span>
                        <div class="checkout-phone-row">
                            <select name="phone_country_code" aria-label="Phone country code" required>
                                <?php foreach (delivery_phone_prefix_options() as $prefix => $prefixLabel): ?>
                                    <option value="<?php echo $escape($prefix); ?>" <?php echo $prefix === '+233' ? 'selected' : ''; ?>><?php echo $escape($prefixLabel); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input name="phone_number" type="tel" maxlength="25" autocomplete="tel-national" placeholder="712345678" aria-label="Phone number" required>
                        </div>
                    </div>
                    <button class="account-save-button" type="submit">SAVE ADDRESS</button>
                </form>
            </details>
        </section>
    <?php endif; ?>

    <footer class="account-footer">
        <span><?php echo $escape($accountName !== '' ? $accountName : 'SIGNED IN'); ?></span>
        <?php if (is_admin()): ?>
            <a href="<?php echo $escape(app_url('views/admin/index.php')); ?>">ADMIN DASHBOARD</a>
        <?php endif; ?>
        <a href="<?php echo $escape(app_url('views/all_products.php')); ?>">CONTINUE SHOPPING</a>
    </footer>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>