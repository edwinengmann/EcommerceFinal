<?php
require_once __DIR__ . '/../core/core.php';
require_once __DIR__ . '/../core/wishlist_helpers.php';
require_once __DIR__ . '/../core/currency_helpers.php';
require_once __DIR__ . '/../core/product_helpers.php';
require_once __DIR__ . '/../core/cart_helpers.php';

$rawQuery = $_GET['q'] ?? ($_GET['search'] ?? '');
$searchQuery = is_string($rawQuery) ? trim(preg_replace('/\s+/u', ' ', $rawQuery)) : '';
$searchQuery = function_exists('mb_substr') ? mb_substr($searchQuery, 0, 100) : substr($searchQuery, 0, 100);

require_login(app_url('views/search_results.php' . ($searchQuery !== '' ? '?q=' . rawurlencode($searchQuery) : '')));

$pageTitle = ($searchQuery !== '' ? 'Search: ' . $searchQuery . ' — ' : 'Search — ') . 'INRI';
$bodyClass = 'interior-page shop-page search-page';
$currentCurrency = currency_current();
$wishlistIds = wishlist_product_ids();
$wishlistCsrfToken = wishlist_csrf_token();
$cartCsrfToken = cart_csrf_token();

$lower = static function ($value) {
    return function_exists('mb_strtolower') ? mb_strtolower((string) $value, 'UTF-8') : strtolower((string) $value);
};
$terms = $searchQuery === ''
    ? []
    : array_values(array_unique(array_filter(explode(' ', $lower($searchQuery)), static function ($term) {
        return $term !== '';
    })));
$terms = array_slice($terms, 0, 8);
$matchesAllTerms = static function ($haystack) use ($terms, $lower) {
    $haystack = $lower($haystack);
    foreach ($terms as $term) {
        if (strpos($haystack, $term) === false) {
            return false;
        }
    }
    return true;
};

$products = [];
$events = [];
$searchError = false;

/* ---------- Products and pop-up events (database) ---------- */
if (count($terms) > 0) {
    try {
        $connection = (new Database())->getConnection();

        $productSql = 'SELECT p.product_id, p.product_name, p.product_description, c.category_name,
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
            WHERE p.status = \'active\' AND (c.category_id IS NULL OR c.status = \'active\')';
        $types = '';
        $params = [];
        foreach ($terms as $term) {
            $productSql .= ' AND CONCAT_WS(\' \', p.product_name, p.product_description, c.category_name, p.sku, p.size, p.color) LIKE ?';
            $types .= 's';
            $params[] = '%' . $term . '%';
        }
        // Exact or starting name matches first, then featured, then newest.
        $productSql .= ' ORDER BY (LOWER(p.product_name) = ?) DESC, (LOWER(p.product_name) LIKE ?) DESC,
            p.is_featured DESC, p.created_at DESC LIMIT 60';
        $types .= 'ss';
        $params[] = $lower($searchQuery);
        $params[] = $lower($searchQuery) . '%';

        $statement = $connection->prepare($productSql);
        $statement->bind_param($types, ...$params);
        $statement->execute();
        $statement->bind_result($productId, $productName, $productDescription, $categoryName, $price, $salePrice, $productSize, $productColor, $stockQuantity, $productImage);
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

        $eventSql = 'SELECT e.event_id, e.title, e.event_date, cover.image_path
            FROM inri_gallery_events e
            LEFT JOIN inri_images cover
                ON cover.image_id = e.cover_image_id AND cover.image_section = \'gallery\'
            WHERE 1 = 1';
        $eventTypes = '';
        $eventParams = [];
        foreach ($terms as $term) {
            $eventSql .= ' AND CONCAT_WS(\' \', e.title, DATE_FORMAT(e.event_date, \'%M %Y\')) LIKE ?';
            $eventTypes .= 's';
            $eventParams[] = '%' . $term . '%';
        }
        $eventSql .= ' ORDER BY e.event_date DESC LIMIT 12';
        $eventStatement = $connection->prepare($eventSql);
        $eventStatement->bind_param($eventTypes, ...$eventParams);
        $eventStatement->execute();
        $eventStatement->bind_result($eventId, $eventTitle, $eventDate, $eventCover);
        while ($eventStatement->fetch()) {
            $events[] = [
                'event_id' => (int) $eventId,
                'title' => $eventTitle,
                'event_date' => $eventDate,
                'cover' => $eventCover,
            ];
        }
        $eventStatement->close();
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI site search failed: ' . $exception->getMessage());
        $searchError = true;
    }
}

/* ---------- Collections and quick links ---------- */
$quickLinks = [
    ['SHOP ALL', 'views/all_products.php', 'shop all products collection clothing pieces store new'],
    ['MEN', 'views/all_products.php?segment=men', 'men mens male menswear guys collection'],
    ['WOMEN', 'views/all_products.php?segment=women', 'women womens female womenswear ladies collection'],
    ['UNISEX', 'views/all_products.php?segment=unisex', 'unisex gender neutral all gender collection'],
    ['POP-UP EVENTS', 'views/gallery.php', 'gallery pop-up popup events photos pictures lookbook'],
    ['SHOPPING BAG', 'views/cart.php', 'bag cart basket checkout'],
    ['WISHLIST', 'views/wishlist.php', 'wishlist saved favourites favorites hearts likes'],
    ['MY ACCOUNT', 'views/account/my_account.php', 'account profile settings details password'],
    ['MY ORDERS', 'views/account/my_account.php?tab=orders', 'orders order track tracking purchases history status'],
    ['SAVED ADDRESSES', 'views/account/my_account.php?tab=addresses', 'address addresses shipping delivery saved'],
    ['GIFT CARDS', 'views/gift_cards.php', 'gift card cards voucher present'],
];
$matchedLinks = array_values(array_filter($quickLinks, static function ($link) use ($matchesAllTerms) {
    return $matchesAllTerms($link[0] . ' ' . $link[2]);
}));

/* ---------- Information pages (searches their real text) ---------- */
$informationPages = [
    ['ABOUT 1NRI WORLDWIDE', 'views/about.php', __DIR__ . '/about.php'],
    ['FREQUENTLY ASKED QUESTIONS', 'views/faqs.php', __DIR__ . '/faqs.php'],
    ['SIZE GUIDE', 'views/sizing.php', __DIR__ . '/sizing.php'],
    ['DELIVERY & SHIPPING', 'views/faqs.php#shipping-faq', null],
    ['TERMS AND CONDITIONS', 'views/terms.php', __DIR__ . '/terms.php'],
    ['PRIVACY POLICY', 'views/privacy.php', __DIR__ . '/privacy.php'],
];
$pageText = static function ($file) {
    if ($file === null || !is_file($file)) {
        return '';
    }
    $source = (string) file_get_contents($file);
    $source = preg_replace('/<\?php.*?(\?>|\z)/s', ' ', $source);
    $source = preg_replace('/<(script|style)\b.*?<\/\1>/is', ' ', $source);
    $text = html_entity_decode(strip_tags($source), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', $text));
};
$makeSnippet = static function ($text, $firstTerm) use ($lower) {
    if ($text === '') {
        return '';
    }
    $position = strpos($lower($text), $firstTerm);
    $start = $position === false ? 0 : max(0, $position - 70);
    $snippet = substr($text, $start, 220);
    // Avoid cutting a word or a multi-byte character in half.
    if ($start > 0) {
        $snippet = '…' . preg_replace('/^\S*\s/u', '', $snippet);
    }
    if (strlen($text) > $start + 220) {
        $snippet = preg_replace('/\s\S*$/u', '', $snippet) . '…';
    }
    return function_exists('mb_convert_encoding') ? mb_convert_encoding($snippet, 'UTF-8', 'UTF-8') : $snippet;
};
$matchedPages = [];
if (count($terms) > 0) {
    $shippingWords = 'delivery shipping ship dhl accra ghana international working days zone fee courier';
    foreach ($informationPages as $page) {
        $text = $page[2] === null ? '' : $pageText($page[2]);
        $haystack = $page[0] . ' ' . ($page[2] === null ? $shippingWords : $text);
        if ($matchesAllTerms($haystack)) {
            $matchedPages[] = [
                'title' => $page[0],
                'url' => $page[1],
                'snippet' => $page[2] === null
                    ? 'Delivery within Ghana takes up to 3 working days or less. Orders outside Ghana take about 7 working days via DHL.'
                    : $makeSnippet($text, $terms[0]),
            ];
        }
    }
}

$totalResults = count($products) + count($events) + count($matchedLinks) + count($matchedPages);
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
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
    if (strpos($imagePath, 'images/') !== 0) {
        $imagePath = 'images/' . $imagePath;
    }
    return app_url($imagePath);
};

include __DIR__ . '/layout/header.php';
?>

<main class="shop-main search-main">
    <header class="shop-intro">
        <p class="eyebrow">INRI / SEARCH</p>
        <h1>SEARCH</h1>
        <form class="search-page-form" method="get" action="<?php echo $escape(app_url('views/search_results.php')); ?>" role="search">
            <label class="visually-hidden" for="search-page-query">Search INRI</label>
            <input id="search-page-query" name="q" type="search" value="<?php echo $escape($searchQuery); ?>" placeholder="What are you looking for?" maxlength="100" autocomplete="off" <?php echo $searchQuery === '' ? 'autofocus' : ''; ?>>
            <button type="submit">SEARCH</button>
        </form>
        <?php if ($searchQuery !== ''): ?>
            <p class="search-summary" role="status">
                <?php echo number_format($totalResults); ?> RESULT<?php echo $totalResults === 1 ? '' : 'S'; ?> FOR “<?php echo $escape($searchQuery); ?>”
            </p>
        <?php endif; ?>
    </header>

    <?php if ($searchQuery === ''): ?>
        <section class="search-section">
            <h2>POPULAR</h2>
            <div class="search-chip-list">
                <?php foreach (array_slice($quickLinks, 0, 5) as $link): ?>
                    <a class="search-chip" href="<?php echo $escape(app_url($link[1])); ?>"><?php echo $escape($link[0]); ?></a>
                <?php endforeach; ?>
                <a class="search-chip" href="<?php echo $escape(app_url('views/sizing.php')); ?>">SIZE GUIDE</a>
                <a class="search-chip" href="<?php echo $escape(app_url('views/faqs.php')); ?>">FAQS</a>
            </div>
        </section>
    <?php else: ?>
        <?php if ($searchError): ?>
            <p class="catalog-message" role="alert">Products could not be searched right now. Please try again shortly.</p>
        <?php endif; ?>

        <?php if (count($matchedLinks) > 0): ?>
            <section class="search-section">
                <h2>COLLECTIONS &amp; PAGES</h2>
                <div class="search-chip-list">
                    <?php foreach ($matchedLinks as $link): ?>
                        <a class="search-chip" href="<?php echo $escape(app_url($link[1])); ?>"><?php echo $escape($link[0]); ?> →</a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (count($products) > 0): ?>
            <section class="search-section shop-catalog" aria-label="Matching products">
                <h2>PRODUCTS (<?php echo count($products); ?>)</h2>
                <div class="product-grid">
                    <?php foreach ($products as $product): ?>
                        <?php
                        $imageUrl = $resolveImage($product['product_image']);
                        $isOnSale = product_is_on_sale($product['price'], $product['sale_price']);
                        $displayPrice = product_effective_price($product['price'], $product['sale_price']);
                        $productUrl = app_url('views/single_product.php?id=' . $product['product_id']);
                        $productId = $product['product_id'];
                        $productName = $product['product_name'];
                        $productIsInWishlist = in_array($productId, $wishlistIds, true);
                        $wishlistReturnTo = 'shop';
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
            </section>
        <?php endif; ?>

        <?php if (count($events) > 0): ?>
            <section class="search-section">
                <h2>POP-UP EVENTS (<?php echo count($events); ?>)</h2>
                <div class="gallery-collection-grid">
                    <?php foreach ($events as $event): ?>
                        <?php
                        $eventTimestamp = strtotime($event['event_date']);
                        $coverUrl = $event['cover'] === null ? '' : app_url($event['cover']);
                        ?>
                        <a class="gallery-collection-card" href="<?php echo $escape(app_url('views/gallery_event.php?id=' . $event['event_id'])); ?>">
                            <div class="gallery-collection-cover">
                                <?php if ($coverUrl !== ''): ?>
                                    <img src="<?php echo $escape($coverUrl); ?>" alt="<?php echo $escape($event['title'] . ' pop-up event'); ?>" loading="lazy">
                                <?php endif; ?>
                            </div>
                            <h2><?php echo $escape($event['title']); ?></h2>
                            <p class="gallery-collection-meta">
                                <time datetime="<?php echo $escape($event['event_date']); ?>"><?php echo $escape($eventTimestamp === false ? '' : date('M j, Y', $eventTimestamp)); ?></time>
                            </p>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (count($matchedPages) > 0): ?>
            <section class="search-section">
                <h2>INFORMATION</h2>
                <ul class="search-page-results">
                    <?php foreach ($matchedPages as $page): ?>
                        <li>
                            <a href="<?php echo $escape(app_url($page['url'])); ?>">
                                <strong><?php echo $escape($page['title']); ?></strong>
                                <?php if ($page['snippet'] !== ''): ?>
                                    <span><?php echo $escape($page['snippet']); ?></span>
                                <?php endif; ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($totalResults === 0 && !$searchError): ?>
            <div class="catalog-message">
                <h2>NO RESULTS FOUND</h2>
                <p>Check the spelling, try fewer words, or browse the collections below.</p>
                <div class="search-chip-list search-chip-list--center">
                    <?php foreach (array_slice($quickLinks, 0, 5) as $link): ?>
                        <a class="search-chip" href="<?php echo $escape(app_url($link[1])); ?>"><?php echo $escape($link[0]); ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
