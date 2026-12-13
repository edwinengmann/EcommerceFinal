<?php
require_once __DIR__ . '/../core/core.php';
require_once __DIR__ . '/../core/wishlist_helpers.php';
require_once __DIR__ . '/../core/currency_helpers.php';
require_once __DIR__ . '/../core/product_helpers.php';
require_once __DIR__ . '/../core/cart_helpers.php';

require_login();

$pageTitle = 'Shop — INRI';
$bodyClass = 'interior-page shop-page';
$currentCurrency = currency_current();
$wishlistIds = wishlist_product_ids();
$wishlistCsrfToken = wishlist_csrf_token();
$cartCsrfToken = cart_csrf_token();
$searchQuery = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$searchQuery = substr($searchQuery, 0, 100);
$segment = isset($_GET['segment']) && is_string($_GET['segment']) ? strtolower($_GET['segment']) : 'all';
if (!in_array($segment, ['all', 'men', 'women', 'unisex'], true)) {
    $segment = 'all';
}
$products = [];
$catalogError = false;

try {
    $database = new Database();
    $connection = $database->getConnection();

    $select = 'SELECT p.product_id, p.product_name, p.product_description, c.category_name,
        p.price, p.sale_price, p.size, p.color, p.stock_quantity,
        COALESCE((
            SELECT media.image_path
            FROM inri_images media
            WHERE media.image_section = \'product\' AND media.owner_id = p.product_id
            ORDER BY media.is_cover DESC, media.sort_order ASC, media.image_id ASC
            LIMIT 1
        ), p.product_image) AS product_image
        FROM inri_products p
        LEFT JOIN inri_categories c ON c.category_id = p.category_id
        WHERE p.status = \'active\' AND c.status = \'active\'';

    if ($segment === 'men') {
        $select .= " AND (
            LOWER(c.category_name) IN ('men', 'mens', 'men''s', 'male', 'menswear', 'men''s wear')
            OR LOWER(c.category_name) LIKE 'men %'
            OR LOWER(c.category_name) LIKE 'men''s %'
            OR LOWER(c.category_name) LIKE 'mens %'
            OR LOWER(c.category_name) LIKE 'male %'
        )";
    } elseif ($segment === 'women') {
        $select .= " AND (
            LOWER(c.category_name) IN ('women', 'womens', 'women''s', 'female', 'womenswear', 'women''s wear')
            OR LOWER(c.category_name) LIKE 'women %'
            OR LOWER(c.category_name) LIKE 'women''s %'
            OR LOWER(c.category_name) LIKE 'womens %'
            OR LOWER(c.category_name) LIKE 'female %'
        )";
    } elseif ($segment === 'unisex') {
        $select .= " AND (
            LOWER(c.category_name) IN ('unisex', 'gender neutral', 'gender-neutral', 'all gender', 'all-gender')
            OR LOWER(c.category_name) LIKE 'unisex %'
        )";
    }

    $statement = $connection->prepare(
        $select . ' ORDER BY p.is_featured DESC, p.created_at DESC'
    );
    $statement->execute();
    $statement->bind_result(
        $productId,
        $productName,
        $productDescription,
        $categoryName,
        $price,
        $salePrice,
        $productSize,
        $productColor,
        $stockQuantity,
        $productImage
    );

    while ($statement->fetch()) {
        $products[] = [
            'product_id' => (int) $productId,
            'product_name' => $productName,
            'product_description' => $productDescription,
            'category_name' => $categoryName,
            'price' => (float) $price,
            'sale_price' => $salePrice === null ? null : (float) $salePrice,
            'product_image' => $productImage,
            'size' => $productSize,
            'color' => $productColor,
            'stock_quantity' => (int) $stockQuantity,
        ];
    }

    $statement->close();
} catch (mysqli_sql_exception $exception) {
    error_log('INRI product catalogue failed: ' . $exception->getMessage());
    http_response_code(503);
    $catalogError = (int) $exception->getCode() === 1044
        ? 'The app database user cannot access inridb. Please check the MySQL permissions.'
        : 'The product catalogue is temporarily unavailable. Please try again later.';
}

$matchedProductCount = 0;
foreach ($products as $index => $product) {
    $searchText = trim(
        (string) $product['product_name'] . ' '
        . (string) $product['product_description'] . ' '
        . (string) $product['category_name']
    );
    $products[$index]['search_text'] = $searchText;
    $products[$index]['search_matches'] = $searchQuery === ''
        || stripos($searchText, $searchQuery) !== false;
    if ($products[$index]['search_matches']) {
        $matchedProductCount += 1;
    }
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$wishlistMessage = $_SESSION['wishlist_message'] ?? '';
$wishlistMessageType = $_SESSION['wishlist_message_type'] ?? 'success';
unset($_SESSION['wishlist_message'], $_SESSION['wishlist_message_type']);

include __DIR__ . '/layout/header.php';
?>

<main class="shop-main">
    <header class="shop-intro">
        <p class="eyebrow">INRI / THE COLLECTION</p>
        <h1>SHOP</h1>
        <p>Considered pieces. Made to be worn your way.</p>
    </header>

    <section class="shop-catalog" aria-label="Products">
        <?php if ($wishlistMessage !== ''): ?>
            <p class="wishlist-feedback wishlist-feedback--<?php echo $escape($wishlistMessageType); ?>" role="status"><?php echo $escape($wishlistMessage); ?></p>
        <?php endif; ?>
        <nav class="shop-segments" aria-label="Shop by collection">
            <a class="<?php echo $segment === 'all' ? 'is-active' : ''; ?>" href="<?php echo $escape(app_url('views/all_products.php')); ?>" <?php echo $segment === 'all' ? 'aria-current="page"' : ''; ?>>SHOP ALL</a>
            <a class="<?php echo $segment === 'men' ? 'is-active' : ''; ?>" href="<?php echo $escape(app_url('views/all_products.php?segment=men')); ?>" <?php echo $segment === 'men' ? 'aria-current="page"' : ''; ?>>MEN</a>
            <a class="<?php echo $segment === 'women' ? 'is-active' : ''; ?>" href="<?php echo $escape(app_url('views/all_products.php?segment=women')); ?>" <?php echo $segment === 'women' ? 'aria-current="page"' : ''; ?>>WOMEN</a>
            <a class="<?php echo $segment === 'unisex' ? 'is-active' : ''; ?>" href="<?php echo $escape(app_url('views/all_products.php?segment=unisex')); ?>" <?php echo $segment === 'unisex' ? 'aria-current="page"' : ''; ?>>UNISEX</a>
        </nav>

        <div class="catalog-toolbar">
            <p class="catalog-count" role="status" aria-live="polite">
                <?php if ($catalogError): ?>
                    COLLECTION
                <?php elseif ($searchQuery !== ''): ?>
                    <?php echo $matchedProductCount; ?> RESULT<?php echo $matchedProductCount === 1 ? '' : 'S'; ?> FOR “<?php echo $escape($searchQuery); ?>”
                <?php else: ?>
                    <?php echo count($products); ?> PIECE<?php echo count($products) === 1 ? '' : 'S'; ?>
                <?php endif; ?>
            </p>
            <form class="catalog-search" method="get" action="<?php echo $escape(app_url('views/all_products.php')); ?>">
                <?php if ($segment !== 'all'): ?>
                    <input type="hidden" name="segment" value="<?php echo $escape($segment); ?>">
                <?php endif; ?>
                <label class="visually-hidden" for="catalog-query">Search products</label>
                <input id="catalog-query" name="q" type="search" value="<?php echo $escape($searchQuery); ?>" placeholder="SEARCH THE COLLECTION" data-catalog-search>
                <button type="submit" aria-label="Search products">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 5 5"></path></svg>
                </button>
            </form>
        </div>

        <?php if ($catalogError): ?>
            <div class="catalog-message" role="alert">
                <h2>THE COLLECTION IS UNAVAILABLE</h2>
                <p><?php echo $escape($catalogError); ?></p>
            </div>
        <?php elseif (count($products) === 0): ?>
            <div class="catalog-message">
                <h2><?php echo $searchQuery === '' ? 'THE COLLECTION IS ON ITS WAY' : 'NO PIECES FOUND'; ?></h2>
                <p><?php echo $searchQuery === '' ? 'New INRI pieces will be here soon.' : 'Try a different search or browse the full collection.'; ?></p>
                <?php if ($searchQuery !== ''): ?>
                    <a class="shop-reset-link" href="<?php echo $escape(app_url('views/all_products.php')); ?>">VIEW ALL PIECES</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="product-grid" data-product-grid>
                <?php foreach ($products as $product): ?>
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
                    $productIsInWishlist = in_array($productId, $wishlistIds, true);
                    $wishlistReturnTo = 'shop';
                    $searchHiddenClass = $product['search_matches'] ? '' : ' is-search-hidden';
                    ?>
                    <article class="product-card<?php echo $searchHiddenClass; ?>" data-search-text="<?php echo $escape($product['search_text']); ?>">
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
            <div class="catalog-message<?php echo $matchedProductCount > 0 ? ' is-search-hidden' : ''; ?>" data-catalog-empty>
                <h2>NO PIECES FOUND</h2>
                <p>Try a different search or browse the full collection.</p>
                <a class="shop-reset-link" href="<?php echo $escape(app_url('views/all_products.php' . ($segment === 'all' ? '' : '?segment=' . rawurlencode($segment)))); ?>">VIEW ALL PIECES</a>
            </div>
        <?php endif; ?>
    </section>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>