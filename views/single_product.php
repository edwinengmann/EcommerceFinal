<?php
require_once __DIR__ . '/../core/cart_helpers.php';
require_once __DIR__ . '/../core/currency_helpers.php';
require_once __DIR__ . '/../core/product_helpers.php';
require_login();

$currentCurrency = currency_current();
$cartCsrfToken = cart_csrf_token();
$productIdValue = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
$productId = filter_var($productIdValue, FILTER_VALIDATE_INT);
$product = null;
$detailError = null;

if ($productId === false || $productId < 1) {
    http_response_code(404);
    $detailError = 'This piece could not be found.';
} else {
    try {
        $database = new Database();
        $connection = $database->getConnection();
        $statement = $connection->prepare(
            "SELECT p.product_name, p.product_description, p.price, p.sale_price, p.size, p.color, p.stock_quantity,
                COALESCE((
                    SELECT media.image_path
                    FROM inri_images media
                    WHERE media.image_section = 'product' AND media.owner_id = p.product_id
                    ORDER BY media.is_cover DESC, media.sort_order ASC, media.image_id ASC
                    LIMIT 1
                ), p.product_image) AS product_image,
                c.category_name
            FROM inri_products p
            INNER JOIN inri_categories c ON c.category_id = p.category_id
            WHERE p.product_id = ? AND p.status = 'active' AND c.status = 'active'
            LIMIT 1"
        );
        $statement->bind_param('i', $productId);
        $statement->execute();
        $statement->bind_result(
            $productName,
            $productDescription,
            $price,
            $salePrice,
            $size,
            $color,
            $stockQuantity,
            $productImage,
            $categoryName
        );

        if ($statement->fetch()) {
            $product = [
                'product_name' => $productName,
                'product_description' => $productDescription,
                'price' => (float) $price,
                'sale_price' => $salePrice === null ? null : (float) $salePrice,
                'size' => $size,
                'color' => $color,
                'stock_quantity' => (int) $stockQuantity,
                'product_image' => $productImage,
                'category_name' => $categoryName,
            ];
        } else {
            http_response_code(404);
            $detailError = 'This piece is no longer available.';
        }

        $statement->close();
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI product detail failed: ' . $exception->getMessage());
        http_response_code(503);
        $detailError = 'Product details are temporarily unavailable. Please try again later.';
    }
}

$pageTitle = $product !== null ? $product['product_name'] . ' — INRI' : 'Product — INRI';
$bodyClass = 'interior-page product-detail-page';
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$cartMessage = $_SESSION['cart_message'] ?? '';
$cartMessageType = $_SESSION['cart_message_type'] ?? 'success';
unset($_SESSION['cart_message'], $_SESSION['cart_message_type']);

include __DIR__ . '/layout/header.php';
?>

<main class="product-detail-main">
    <a class="product-detail-back" href="<?php echo $escape(app_url('views/all_products.php')); ?>">&larr; BACK TO SHOP</a>

    <?php if ($detailError !== null): ?>
        <section class="product-detail-message" role="status">
            <h1>PRODUCT UNAVAILABLE</h1>
            <p><?php echo $escape($detailError); ?></p>
        </section>
    <?php else: ?>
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
        $productSizes = product_size_list($product['size']);
        $productColors = product_color_options($product['color']);
        ?>
        <div class="product-detail-layout">
            <div class="product-detail-image">
                <?php if ($imageUrl !== ''): ?>
                    <img src="<?php echo $escape($imageUrl); ?>" alt="<?php echo $escape($product['product_name']); ?>">
                <?php else: ?>
                    <div class="product-image-placeholder" role="img" aria-label="Product image coming soon">
                        <span>INRI</span>
                        <small>IMAGE COMING SOON</small>
                    </div>
                <?php endif; ?>
            </div>

            <section class="product-detail-copy" aria-labelledby="product-detail-title">
                <?php if (!empty($product['category_name'])): ?>
                    <p class="product-detail-category"><?php echo $escape($product['category_name']); ?></p>
                <?php endif; ?>
                <?php if ($cartMessage !== ''): ?>
                    <p class="cart-feedback cart-feedback--<?php echo $escape($cartMessageType); ?>" role="status" data-cart-feedback><?php echo $escape($cartMessage); ?></p>
                <?php endif; ?>
                <h1 id="product-detail-title"><?php echo $escape($product['product_name']); ?></h1>
                <?php if ($isOnSale): ?>
                    <p class="product-sale-label product-detail-sale-label">ON SALE</p>
                    <div class="product-detail-prices">
                        <del class="product-price-original currency-price" data-currency-amount="<?php echo $escape(number_format((float) $product['price'], 2, '.', '')); ?>"><?php echo $escape(currency_format($product['price'], $currentCurrency)); ?></del>
                        <strong class="product-detail-price product-price--sale currency-price" data-currency-amount="<?php echo $escape(number_format((float) $displayPrice, 2, '.', '')); ?>"><?php echo $escape(currency_format($displayPrice, $currentCurrency)); ?></strong>
                    </div>
                <?php else: ?>
                    <p class="product-detail-price currency-price" data-currency-amount="<?php echo $escape(number_format((float) $displayPrice, 2, '.', '')); ?>"><?php echo $escape(currency_format($displayPrice, $currentCurrency)); ?></p>
                <?php endif; ?>

                <?php if (!empty($product['product_description'])): ?>
                    <p class="product-detail-description"><?php echo $escape($product['product_description']); ?></p>
                <?php endif; ?>

                <?php if (count($productSizes) > 0): ?>
                    <button class="size-guide-trigger" type="button" data-size-guide-open aria-haspopup="dialog">
                        SIZE GUIDE <span aria-hidden="true">&rarr;</span>
                    </button>
                <?php endif; ?>

                <?php if ((int) $product['stock_quantity'] < 1): ?>
                    <p class="product-size-help product-unavailable">This piece is currently unavailable.</p>
                <?php else: ?>
                    <form class="product-add-form" method="post" action="<?php echo $escape(app_url('actions/add_to_cart_action.php')); ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo $escape($cartCsrfToken); ?>">
                        <input type="hidden" name="product_id" value="<?php echo (int) $productId; ?>">

                        <?php if (count($productColors) > 0): ?>
                            <fieldset class="product-size-picker product-color-picker">
                                <legend>SELECT A COLOUR</legend>
                                <div class="product-color-choice-list">
                                    <?php foreach ($productColors as $colorOption): ?>
                                        <label class="product-color-choice">
                                            <input type="radio" name="selected_color" value="<?php echo $escape($colorOption['name']); ?>" required <?php echo count($productColors) === 1 ? 'checked' : ''; ?>>
                                            <span>
                                                <?php if ($colorOption['hex'] !== null): ?>
                                                    <i class="product-color-swatch" style="background: <?php echo $escape($colorOption['hex']); ?>" aria-hidden="true"></i>
                                                <?php endif; ?>
                                                <?php echo $escape($colorOption['name']); ?>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </fieldset>
                        <?php endif; ?>

                        <?php if (count($productSizes) > 0): ?>
                            <fieldset class="product-size-picker">
                                <legend>SELECT A SIZE</legend>
                                <div class="product-size-choice-list">
                                    <?php foreach ($productSizes as $productSize): ?>
                                        <label class="product-size-choice">
                                            <input type="radio" name="selected_size" value="<?php echo $escape($productSize); ?>" required>
                                            <span><?php echo $escape($productSize); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <p class="product-size-help">Choose one of the available sizes for this piece.</p>
                            </fieldset>
                        <?php endif; ?>

                        <label class="product-quantity-label" for="product-quantity">QUANTITY</label>
                        <input class="product-quantity-input" id="product-quantity" name="quantity" type="number" min="1" max="99" step="1" value="1" required>
                        <button class="product-add-button" type="submit">ADD TO BAG</button>
                    </form>
                <?php endif; ?>
            </section>
        </div>

        <?php if (count($productSizes) > 0): ?>
        <dialog class="size-guide-dialog" aria-labelledby="size-guide-title" data-available-sizes="<?php echo $escape(json_encode($productSizes)); ?>">
            <div class="size-guide-content">
                <header class="size-guide-header">
                    <div>
                        <h2 id="size-guide-title">Size Guide</h2>
                        <p class="size-guide-eyebrow">MEASUREMENTS <span>FITTED</span></p>
                    </div>
                    <button class="size-guide-close" type="button" data-size-guide-close aria-label="Close size guide">&times;</button>
                </header>

                <div class="size-guide-units" role="group" aria-label="Measurement units">
                    <button type="button" data-size-unit="cm" aria-pressed="true">cm</button>
                    <button type="button" data-size-unit="in" aria-pressed="false">in</button>
                </div>

                <div class="size-guide-table-wrap">
                    <table class="size-guide-table">
                        <thead>
                            <tr>
                                <th scope="col">SIZE</th>
                                <th scope="col">CHEST (<span data-size-unit-label>CM</span>)</th>
                                <th scope="col">WAIST (<span data-size-unit-label>CM</span>)</th>
                                <th scope="col">LENGTH (<span data-size-unit-label>CM</span>)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (product_size_guide_rows() as $guideSize): ?>
                                <tr data-size-row data-size="<?php echo $escape($guideSize[0]); ?>">
                                    <th scope="row"><?php echo $escape($guideSize[0]); ?></th>
                                    <td data-cm="<?php echo $guideSize[1]; ?>"><?php echo $guideSize[1]; ?></td>
                                    <td data-cm="<?php echo $guideSize[2]; ?>"><?php echo $guideSize[2]; ?></td>
                                    <td data-cm="<?php echo $guideSize[3]; ?>"><?php echo $guideSize[3]; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <details class="size-finder">
                    <summary>Find My Size</summary>
                    <div class="size-finder-content">
                        <p>Enter your measurements to find the closest size in this guide.</p>
                        <form data-size-finder>
                            <div class="size-finder-fields">
                                <label>
                                    Chest (<span data-size-unit-label>cm</span>)
                                    <input name="chest" type="number" min="0.1" step="any" placeholder="e.g. 67" required>
                                </label>
                                <label>
                                    Waist (<span data-size-unit-label>cm</span>)
                                    <input name="waist" type="number" min="0.1" step="any" placeholder="e.g. 59" required>
                                </label>
                                <label>
                                    Length (<span data-size-unit-label>cm</span>)
                                    <input name="length" type="number" min="0.1" step="any" placeholder="e.g. 53" required>
                                </label>
                            </div>
                            <button class="size-finder-submit" type="submit">FIND MY SIZE</button>
                            <p class="size-finder-result" data-size-finder-result role="status" hidden></p>
                        </form>
                    </div>
                </details>

                <p class="size-guide-notes">FIT &amp; SIZING NOTES <span>Measurements are shown in the selected unit. The finder suggests the closest chart match.</span></p>
            </div>
        </dialog>
        <?php endif; ?>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>