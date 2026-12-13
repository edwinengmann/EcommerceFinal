<?php
require_once __DIR__ . '/../../core/core.php';
require_once __DIR__ . '/../../core/admin_helpers.php';
require_admin();

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

$pageTitle = 'Manage products — INRI';
$bodyClass = 'interior-page admin-page';
$adminSection = 'products';
$categories = [];
$products = [];
$loadError = false;
$catalogQuery = isset($_SESSION['admin_product_search_query']) && is_string($_SESSION['admin_product_search_query'])
    ? substr($_SESSION['admin_product_search_query'], 0, 100)
    : '';
$openProductId = isset($_SESSION['admin_open_product_id'])
    ? filter_var((string) $_SESSION['admin_open_product_id'], FILTER_VALIDATE_INT)
    : false;
$savedProductId = isset($_SESSION['admin_saved_product_id'])
    ? filter_var((string) $_SESSION['admin_saved_product_id'], FILTER_VALIDATE_INT)
    : false;
unset($_SESSION['admin_product_search_query'], $_SESSION['admin_open_product_id'], $_SESSION['admin_saved_product_id']);

try {
    $database = new Database();
    $connection = $database->getConnection();

    admin_ensure_default_categories($connection);
    product_color_column_length($connection);
    $categoryResult = $connection->query(
        "SELECT category_id, category_name FROM inri_categories WHERE status = 'active' ORDER BY category_name"
    );
    while ($category = $categoryResult->fetch_assoc()) {
        $categories[] = $category;
    }
    $categoryResult->free();

    $productResult = $connection->query(
        'SELECT p.product_id, p.category_id, p.product_name, p.product_description, p.price, p.sale_price, p.size, p.color, p.stock_quantity,
        COALESCE((
            SELECT media.image_path
            FROM inri_images media
            WHERE media.image_section = \'product\' AND media.owner_id = p.product_id
            ORDER BY media.is_cover DESC, media.sort_order ASC, media.image_id ASC
            LIMIT 1
        ), p.product_image) AS product_image,
        p.status, p.is_featured, c.category_name
        FROM inri_products p
        LEFT JOIN inri_categories c ON c.category_id = p.category_id
        ORDER BY p.created_at DESC'
    );
    while ($product = $productResult->fetch_assoc()) {
        $products[] = $product;
    }
    $productResult->free();
    $totalStock = array_sum(array_map(
        static function ($product) {
            return (int) $product['stock_quantity'];
        },
        $products
    ));
    $activeProductCount = count(array_filter(
        $products,
        static function ($product) {
            return $product['status'] === 'active';
        }
    ));
    $outOfStockCount = count(array_filter(
        $products,
        static function ($product) {
            return (int) $product['stock_quantity'] === 0;
        }
    ));
} catch (mysqli_sql_exception $exception) {
    error_log('INRI product manager failed: ' . $exception->getMessage());
    http_response_code(503);
    $loadError = true;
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
        <p class="eyebrow">INRI / STOREFRONT</p>
        <h1>PRODUCTS</h1>
        <p>Add pieces, manage imagery, and update product details and pricing.</p>
    </header>

    <?php include __DIR__ . '/admin_navigation.php'; ?>

    <?php if ($adminMessage !== ''): ?>
        <p class="admin-message admin-message--<?php echo $escape($adminMessageType); ?>" role="status"><?php echo $escape($adminMessage); ?></p>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="admin-message admin-message--error" role="alert">Products could not be loaded. Check the database connection and permissions.</div>
    <?php else: ?>
        <section class="admin-panel">
            <h2>ADD A PRODUCT</h2>
            <?php if (count($categories) === 0): ?>
                <p class="admin-empty">Create an active category before adding products. <a href="<?php echo $escape(app_url('views/admin/category.php')); ?>">Manage categories</a></p>
            <?php else: ?>
                <form class="admin-form product-form" method="post" enctype="multipart/form-data" action="<?php echo $escape(app_url('actions/add_product_action.php')); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                    <?php $editingProduct = null; ?>
                    <?php include __DIR__ . '/product_fields.php'; ?>
                    <button class="admin-button" type="submit">ADD PRODUCT</button>
                </form>
            <?php endif; ?>
        </section>

        <section class="admin-section">
            <div class="admin-section-heading">
                <h2>PRODUCT CATALOG <span>(<?php echo count($products); ?>)</span></h2>
                <label class="admin-customer-search admin-product-search">
                    <span class="visually-hidden">Find a product</span>
                    <input type="search" value="<?php echo $escape($catalogQuery); ?>" placeholder="FIND A PRODUCT" data-product-admin-search>
                </label>
            </div>
            <section class="admin-stats product-inventory-stats" aria-label="Product inventory">
                <article><span>TOTAL PRODUCTS</span><strong><?php echo number_format(count($products)); ?></strong></article>
                <article><span>TOTAL UNITS IN STOCK</span><strong><?php echo number_format($totalStock); ?></strong></article>
                <article><span>ACTIVE PRODUCTS</span><strong><?php echo number_format($activeProductCount); ?></strong></article>
                <article><span>OUT OF STOCK</span><strong><?php echo number_format($outOfStockCount); ?></strong></article>
            </section>
            <p class="product-admin-result-count" data-product-result-count><?php echo number_format(count($products)); ?> products</p>
            <?php if (count($products) === 0): ?>
                <p class="admin-empty">No products have been added yet.</p>
            <?php else: ?>
                <div class="product-admin-list">
                    <?php foreach ($products as $product): ?>
                        <?php
                        $imagePath = trim((string) $product['product_image']);
                        $imageUrl = '';
                        if ($imagePath !== '') {
                            $imageUrl = preg_match('~^(https?:)?//~i', $imagePath)
                                ? $imagePath
                                : app_url(strpos($imagePath, 'images/') === 0 ? $imagePath : 'images/' . ltrim($imagePath, '/'));
                        }
                        $productCategory = $product['category_name'] ?? 'Uncategorized';
                        $productSearchText = strtolower($product['product_name'] . ' ' . $productCategory . ' ' . $product['status']);
                        $displayPrice = $product['sale_price'] !== null && (float) $product['sale_price'] > 0
                            ? (float) $product['sale_price']
                            : (float) $product['price'];
                        ?>
                        <details
                            class="admin-panel product-admin-card product-admin-details"
                            data-product-admin-item
                            data-search-text="<?php echo $escape($productSearchText); ?>"
                            <?php echo $openProductId !== false && (int) $openProductId === (int) $product['product_id'] ? 'open data-scroll-target' : ''; ?>
                            <?php echo $savedProductId !== false && (int) $savedProductId === (int) $product['product_id'] ? 'data-scroll-target data-just-saved' : ''; ?>
                        >
                            <summary class="product-admin-summary">
                                <?php if (!empty($product['product_image'])): ?>
                                    <img src="<?php echo $escape($imageUrl); ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <div class="product-admin-placeholder">INRI</div>
                                <?php endif; ?>
                                <div class="product-admin-summary-copy">
                                    <p class="product-brand"><?php echo $escape($productCategory); ?></p>
                                    <h3><?php echo $escape($product['product_name']); ?></h3>
                                    <p class="product-admin-meta">
                                        GHS <?php echo number_format($displayPrice, 2); ?>
                                        <?php if ($product['sale_price'] !== null && (float) $product['sale_price'] > 0): ?>
                                            <span>SALE</span>
                                        <?php endif; ?>
                                        · <?php echo $escape(ucfirst($product['status'])); ?>
                                        <?php $summarySizes = product_size_list($product['size']); ?>
                                        · <?php echo count($summarySizes) > 0 ? $escape(implode('/', $summarySizes)) : 'No sizes'; ?>
                                        <?php $summaryColors = product_color_names($product['color'] ?? ''); ?>
                                        <?php if (count($summaryColors) > 0): ?>
                                            · <?php echo count($summaryColors); ?> <?php echo count($summaryColors) === 1 ? 'colour' : 'colours'; ?>
                                        <?php endif; ?>
                                    </p>
                                </div>
                                <strong class="product-admin-stock"><?php echo number_format((int) $product['stock_quantity']); ?><span>IN STOCK</span></strong>
                                <?php if ($savedProductId !== false && (int) $savedProductId === (int) $product['product_id']): ?>
                                    <span class="product-admin-saved" role="status">✓ SAVED</span>
                                <?php endif; ?>
                                <span class="product-admin-edit-hint">EDIT PRODUCT</span>
                            </summary>
                            <?php if (count($categories) > 0): ?>
                                <form class="admin-form product-form product-edit-form" method="post" enctype="multipart/form-data" action="<?php echo $escape(app_url('actions/update_product_action.php')); ?>">
                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                                    <input type="hidden" name="product_id" value="<?php echo (int) $product['product_id']; ?>">
                                    <input type="hidden" name="catalog_query" value="<?php echo $escape($catalogQuery); ?>" data-product-catalog-query>
                                    <?php $editingProduct = $product; ?>
                                    <?php include __DIR__ . '/product_fields.php'; ?>
                                    <button class="admin-button admin-button--light" type="submit">SAVE CHANGES</button>
                                </form>
                            <?php endif; ?>
                        </details>
                    <?php endforeach; ?>
                </div>
                <p class="admin-empty product-admin-no-results" data-product-admin-no-results hidden>No products match that search.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>