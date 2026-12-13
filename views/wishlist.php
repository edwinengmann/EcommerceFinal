<?php
require_once __DIR__ . '/../core/wishlist_helpers.php';
require_once __DIR__ . '/../core/currency_helpers.php';
require_once __DIR__ . '/../core/product_helpers.php';
require_once __DIR__ . '/../core/cart_helpers.php';
require_login();

$pageTitle = 'Wishlist — INRI';
$bodyClass = 'interior-page shop-page';
$currentCurrency = currency_current();
$wishlistIds = wishlist_product_ids();
$wishlistCsrfToken = wishlist_csrf_token();
$cartCsrfToken = cart_csrf_token();
$wishlistProducts = [];
$wishlistError = false;

if (count($wishlistIds) > 0) {
    try {
        $database = new Database();
        foreach ($wishlistIds as $wishlistProductId) {
            $statement = $database->getConnection()->prepare(
                "SELECT p.product_id, p.product_name, p.price, p.sale_price, p.size, p.color, p.stock_quantity,
                    COALESCE((
                        SELECT media.image_path
                        FROM inri_images media
                        WHERE media.image_section = 'product' AND media.owner_id = p.product_id
                        ORDER BY media.is_cover DESC, media.sort_order ASC, media.image_id ASC
                        LIMIT 1
                    ), p.product_image) AS product_image
                FROM inri_products p
                INNER JOIN inri_categories c ON c.category_id = p.category_id
                WHERE p.product_id = ? AND p.status = 'active' AND c.status = 'active'
                LIMIT 1"
            );
            $statement->bind_param('i', $wishlistProductId);
            $statement->execute();
            $statement->bind_result($productId, $productName, $price, $salePrice, $productSize, $productColor, $stockQuantity, $productImage);
            if ($statement->fetch()) {
                $wishlistProducts[] = [
                    'product_id' => (int) $productId,
                    'product_name' => $productName,
                    'price' => (float) $price,
                    'sale_price' => $salePrice === null ? null : (float) $salePrice,
                    'product_image' => $productImage,
                    'size' => $productSize,
                    'color' => $productColor,
                    'stock_quantity' => (int) $stockQuantity,
                ];
            }
            $statement->close();
        }
        wishlist_store_product_ids(array_column($wishlistProducts, 'product_id'));
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI wishlist page failed: ' . $exception->getMessage());
        http_response_code(503);
        $wishlistError = true;
    }
}

$wishlistMessage = $_SESSION['wishlist_message'] ?? '';
$wishlistMessageType = $_SESSION['wishlist_message_type'] ?? 'success';
unset($_SESSION['wishlist_message'], $_SESSION['wishlist_message_type']);
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

include __DIR__ . '/layout/header.php';
?>

<main class="shop-main">
    <header class="shop-intro">
        <p class="eyebrow">INRI / SAVED PIECES</p>
        <h1>WISHLIST</h1>
        <p>Keep your favorite pieces close and return when you are ready.</p>
    </header>

    <?php if ($wishlistMessage !== ''): ?>
        <p class="wishlist-feedback wishlist-feedback--<?php echo $escape($wishlistMessageType); ?>" role="status"><?php echo $escape($wishlistMessage); ?></p>
    <?php endif; ?>

    <section class="shop-catalog" aria-label="Wishlist products" data-wishlist-empty-url="<?php echo $escape(app_url('views/all_products.php')); ?>">
        <?php if ($wishlistError): ?>
            <div class="catalog-message" role="alert">
                <h2>YOUR WISHLIST IS UNAVAILABLE</h2>
                <p>Please try again later.</p>
            </div>
        <?php elseif (count($wishlistProducts) === 0): ?>
            <div class="catalog-message">
                <h2>YOUR WISHLIST IS EMPTY</h2>
                <p>Save a piece from the shop and it will appear here during this browsing session.</p>
                <a class="shop-reset-link" href="<?php echo $escape(app_url('views/all_products.php')); ?>">DISCOVER THE COLLECTION</a>
            </div>
        <?php else: ?>
            <div class="product-grid">
                <?php foreach ($wishlistProducts as $product): ?>
                    <?php
                    $imagePath = trim((string) $product['product_image']);
                    $imageUrl = '';
                    if ($imagePath !== '') {
                        if (preg_match('~^(https?:)?//~i', $imagePath)) {
                            $imageUrl = $imagePath;
                        } else {
                            $imagePath = ltrim($imagePath, '/');
                            if (strpos($imagePath, 'images/') !== 0) {
                                $imagePath = 'images/' . $imagePath;
                            }
                            $imageUrl = app_url($imagePath);
                        }
                    }
                    $isOnSale = product_is_on_sale($product['price'], $product['sale_price']);
                    $displayPrice = product_effective_price($product['price'], $product['sale_price']);
                    $productUrl = app_url('views/single_product.php?id=' . $product['product_id']);
                    $productId = $product['product_id'];
                    $productName = $product['product_name'];
                    $productIsInWishlist = true;
                    $wishlistReturnTo = 'wishlist';
                    ?>
                    <article class="product-card">
                        <div class="product-image-wrap">
                            <a class="product-card-image-link" href="<?php echo $escape($productUrl); ?>" aria-label="<?php echo $escape('View ' . $productName . ' details'); ?>">
                                <?php if ($imageUrl !== ''): ?>
                                    <img src="<?php echo $escape($imageUrl); ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <div class="product-image-placeholder" aria-hidden="true">
                                        <span>INRI</span>
                                        <small>IMAGE COMING SOON</small>
                                    </div>
                                <?php endif; ?>
                            </a>
                            <?php include __DIR__ . '/layout/wishlist_button.php'; ?>
                            <?php include __DIR__ . '/layout/quick_add.php'; ?>
                        </div>
                        <a class="product-card-link" href="<?php echo $escape($productUrl); ?>">
                            <div class="product-card-copy">
                                <h2><?php echo $escape($productName); ?></h2>
                                <?php if ($isOnSale): ?>
                                    <p class="product-price-row">
                                        <span class="product-sale-label">ON SALE</span>
                                        <del class="product-price-original currency-price" data-currency-amount="<?php echo $escape(number_format((float) $product['price'], 2, '.', '')); ?>"><?php echo $escape(currency_format($product['price'], $currentCurrency)); ?></del>
                                        <strong class="product-price product-price--sale currency-price" data-currency-amount="<?php echo $escape(number_format((float) $displayPrice, 2, '.', '')); ?>"><?php echo $escape(currency_format($displayPrice, $currentCurrency)); ?></strong>
                                    </p>
                                <?php else: ?>
                                    <p class="product-price currency-price" data-currency-amount="<?php echo $escape(number_format((float) $displayPrice, 2, '.', '')); ?>"><?php echo $escape(currency_format($displayPrice, $currentCurrency)); ?></p>
                                <?php endif; ?>
                            </div>
                        </a>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
