<?php
require_once __DIR__ . '/../core/cart_helpers.php';
require_once __DIR__ . '/../core/currency_helpers.php';
require_login();

$pageTitle = 'Shopping Bag — INRI';
$bodyClass = 'interior-page cart-page';
$currentCurrency = currency_current();
$currencyDisplay = currency_display_config($currentCurrency);
$cartItems = [];
$cartError = false;

try {
    $connection = (new Database())->getConnection();
    $cartItems = cart_get_items($connection);
} catch (mysqli_sql_exception $exception) {
    error_log('INRI cart page failed: ' . $exception->getMessage());
    http_response_code(503);
    $cartError = true;
}

$cartMessage = $_SESSION['cart_message'] ?? '';
$cartMessageType = $_SESSION['cart_message_type'] ?? 'success';
unset($_SESSION['cart_message'], $_SESSION['cart_message_type']);
$cartCsrfToken = cart_csrf_token();
$cartCanCheckout = !$cartError && cart_items_can_checkout($cartItems);
$cartSubtotal = cart_subtotal($cartItems);
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

include __DIR__ . '/layout/header.php';
?>

<main class="cart-main">
    <header class="cart-heading">
        <p class="eyebrow">INRI / YOUR SELECTION</p>
        <h1>SHOPPING BAG</h1>
    </header>

    <?php if ($cartMessage !== ''): ?>
        <p class="cart-feedback cart-feedback--<?php echo $escape($cartMessageType); ?>" role="status"><?php echo $escape($cartMessage); ?></p>
    <?php endif; ?>

    <?php if ($cartError): ?>
        <section class="cart-empty" role="alert">
            <h2>YOUR BAG IS UNAVAILABLE</h2>
            <p>Please try again later.</p>
        </section>
    <?php elseif (count($cartItems) === 0): ?>
        <section class="cart-empty">
            <h2>YOUR BAG IS EMPTY</h2>
            <p>Discover the INRI collection and add a piece to your bag.</p>
            <a class="cart-secondary-link" href="<?php echo $escape(app_url('views/all_products.php')); ?>">CONTINUE SHOPPING</a>
        </section>
    <?php else: ?>
        <?php if (!$cartCanCheckout): ?>
            <p class="cart-availability-note" role="status">Some pieces or quantities are unavailable. Remove or adjust them before checkout.</p>
        <?php endif; ?>

        <form
            class="cart-form"
            method="post"
            action="<?php echo $escape(app_url('actions/cart_action.php')); ?>"
            data-continue-shopping-url="<?php echo $escape(app_url('views/all_products.php')); ?>"
            data-currency-rate="<?php echo number_format($currencyDisplay['rate'], 8, '.', ''); ?>"
            data-currency-prefix="<?php echo $escape($currencyDisplay['prefix']); ?>"
            data-currency-suffix="<?php echo $escape($currencyDisplay['suffix']); ?>"
        >
            <input type="hidden" name="csrf_token" value="<?php echo $escape($cartCsrfToken); ?>">
            <div class="cart-layout">
                <section class="cart-items" aria-label="Items in your shopping bag">
                    <?php foreach ($cartItems as $index => $item): ?>
                        <?php
                        $imagePath = trim((string) $item['product_image']);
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
                        ?>
                        <article class="cart-line" data-cart-line data-unit-price="<?php echo number_format($item['unit_price'], 2, '.', ''); ?>">
                            <a class="cart-line-image" href="<?php echo $escape(app_url('views/single_product.php?id=' . $item['product_id'])); ?>" aria-label="<?php echo $escape('View ' . $item['product_name']); ?>">
                                <?php if ($imageUrl !== ''): ?>
                                    <img src="<?php echo $escape($imageUrl); ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <span class="cart-image-placeholder" aria-hidden="true">INRI</span>
                                <?php endif; ?>
                            </a>
                            <div class="cart-line-details">
                                <div class="cart-line-heading">
                                    <a href="<?php echo $escape(app_url('views/single_product.php?id=' . $item['product_id'])); ?>">
                                        <h2><?php echo $escape($item['product_name']); ?></h2>
                                    </a>
                                    <?php if ($item['is_on_sale']): ?>
                                        <div class="cart-line-prices">
                                            <del class="cart-line-original-price currency-price" data-currency-amount="<?php echo $escape(number_format((float) $item['original_unit_price'], 2, '.', '')); ?>"><?php echo $escape(currency_format($item['original_unit_price'], $currentCurrency)); ?></del>
                                            <span class="cart-line-unit-price product-price--sale currency-price" data-currency-amount="<?php echo $escape(number_format((float) $item['unit_price'], 2, '.', '')); ?>"><?php echo $escape(currency_format($item['unit_price'], $currentCurrency)); ?></span>
                                            <span class="product-sale-label">ON SALE</span>
                                        </div>
                                    <?php else: ?>
                                        <p class="cart-line-unit-price currency-price" data-currency-amount="<?php echo $escape(number_format((float) $item['unit_price'], 2, '.', '')); ?>"><?php echo $escape(currency_format($item['unit_price'], $currentCurrency)); ?></p>
                                    <?php endif; ?>
                                </div>
                                <?php if (($item['selected_color'] ?? null) !== null): ?>
                                    <p class="cart-line-option">COLOUR: <?php echo $escape($item['selected_color']); ?></p>
                                <?php endif; ?>
                                <?php if ($item['selected_size'] !== null): ?>
                                    <p class="cart-line-option">SIZE: <?php echo $escape($item['selected_size']); ?></p>
                                <?php endif; ?>
                                <?php if (trim((string) $item['product_description']) !== ''): ?>
                                    <p class="cart-line-description"><?php echo $escape($item['product_description']); ?></p>
                                <?php endif; ?>
                                <?php if (!$item['is_available']): ?>
                                    <p class="cart-line-unavailable"><?php echo $escape($item['availability_message']); ?></p>
                                <?php endif; ?>

                                <input type="hidden" name="items[<?php echo (int) $index; ?>][identity]" value="<?php echo $escape($item['line_identity']); ?>">
                                <label class="cart-quantity-label" for="cart-quantity-<?php echo (int) $index; ?>">QUANTITY</label>
                                <div class="cart-line-controls">
                                    <input
                                        class="cart-quantity-input"
                                        id="cart-quantity-<?php echo (int) $index; ?>"
                                        name="items[<?php echo (int) $index; ?>][quantity]"
                                        type="number"
                                        min="1"
                                        max="999"
                                        step="1"
                                        value="<?php echo (int) $item['quantity']; ?>"
                                        required
                                        data-cart-quantity
                                    >
                                    <button class="cart-text-button" type="submit" name="action" value="update">UPDATE</button>
                                    <button class="cart-text-button cart-remove-button" type="submit" name="remove_line" value="<?php echo $escape($item['line_identity']); ?>" formnovalidate>REMOVE</button>
                                </div>
                                <p class="cart-update-hint" data-cart-update-hint hidden>Press UPDATE to save this quantity.</p>
                                <p class="cart-line-total currency-price" data-cart-line-total data-currency-amount="<?php echo $escape(number_format((float) $item['line_total'], 2, '.', '')); ?>"><?php echo $escape(currency_format($item['line_total'], $currentCurrency)); ?></p>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </section>

                <aside class="cart-summary" aria-label="Order summary">
                    <h2>ORDER SUMMARY</h2>
                    <div class="cart-summary-row">
                        <span>TOTAL</span>
                        <strong class="currency-price" data-cart-subtotal data-currency-amount="<?php echo $escape(number_format((float) $cartSubtotal, 2, '.', '')); ?>"><?php echo $escape(currency_format($cartSubtotal, $currentCurrency)); ?></strong>
                    </div>
                    <p class="cart-delivery-note">Delivery fees, if applicable, will be confirmed separately.</p>
                    <button class="cart-checkout-button" type="submit" name="action" value="checkout" <?php echo $cartCanCheckout ? '' : 'disabled'; ?>>
                        PROCEED TO CHECKOUT
                    </button>
                    <a class="cart-secondary-link" href="<?php echo $escape(app_url('views/all_products.php')); ?>">CONTINUE SHOPPING</a>
                </aside>
            </div>
        </form>
        <script src="<?php echo $escape(app_url('js/cart.js') . '?v=' . filemtime(__DIR__ . '/../js/cart.js')); ?>" defer></script>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>