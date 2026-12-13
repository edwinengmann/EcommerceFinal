<?php
/*
 * Quick "add to bag" for a product card. Expects $product (with size, color,
 * stock_quantity), $productId, $productName, $escape and $cartCsrfToken.
 */
$quickAddSizes = product_size_list($product['size'] ?? '');
$quickAddColors = product_color_options($product['color'] ?? '');
$quickAddStock = (int) ($product['stock_quantity'] ?? 0);
$quickAddPanelId = 'quick-add-' . (int) $productId;
// Nothing to choose (at most one size and one colour): the + adds straight to the bag.
$quickAddInstant = count($quickAddSizes) <= 1 && count($quickAddColors) <= 1;
?>
<?php if ($quickAddStock > 0): ?>
    <form class="quick-add" method="post" action="<?php echo $escape(app_url('actions/add_to_cart_action.php')); ?>" data-quick-add data-cart-url="<?php echo $escape(app_url('views/cart.php')); ?>"<?php echo $quickAddInstant ? ' data-quick-add-instant' : ''; ?>>
        <input type="hidden" name="csrf_token" value="<?php echo $escape($cartCsrfToken); ?>">
        <input type="hidden" name="product_id" value="<?php echo (int) $productId; ?>">
        <?php if (count($quickAddColors) === 1): ?>
            <input type="hidden" name="selected_color" value="<?php echo $escape($quickAddColors[0]['name']); ?>">
        <?php endif; ?>
        <?php if ($quickAddInstant && count($quickAddSizes) === 1): ?>
            <input type="hidden" name="selected_size" value="<?php echo $escape($quickAddSizes[0]); ?>">
        <?php endif; ?>

        <button class="quick-add-toggle" type="<?php echo $quickAddInstant ? 'submit' : 'button'; ?>" data-quick-add-open aria-label="<?php echo $escape('Quick add ' . $productName . ' to bag'); ?>" title="Quick add to bag"<?php echo $quickAddInstant ? '' : ' aria-expanded="false" aria-controls="' . $escape($quickAddPanelId) . '"'; ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg>
        </button>

        <?php if ($quickAddInstant): ?>
            <input type="hidden" name="quantity" value="1">
        <?php else: ?>
            <div class="quick-add-panel" id="<?php echo $escape($quickAddPanelId); ?>" data-quick-add-panel hidden>
                <button class="quick-add-close" type="button" data-quick-add-close aria-label="Close quick add">&times;</button>

                <?php if (count($quickAddSizes) > 0): ?>
                    <fieldset class="quick-add-group">
                        <legend>Size</legend>
                        <div class="quick-add-chips">
                            <?php foreach ($quickAddSizes as $quickSize): ?>
                                <label class="quick-add-chip">
                                    <input type="radio" name="selected_size" value="<?php echo $escape($quickSize); ?>" required>
                                    <span><?php echo $escape($quickSize); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                <?php endif; ?>

                <?php if (count($quickAddColors) > 1): ?>
                    <fieldset class="quick-add-group">
                        <legend>Colour</legend>
                        <div class="quick-add-chips">
                            <?php foreach ($quickAddColors as $quickColor): ?>
                                <label class="quick-add-chip">
                                    <input type="radio" name="selected_color" value="<?php echo $escape($quickColor['name']); ?>" required>
                                    <span>
                                        <?php if ($quickColor['hex'] !== null): ?>
                                            <i class="quick-add-swatch" style="background: <?php echo $escape($quickColor['hex']); ?>" aria-hidden="true"></i>
                                        <?php endif; ?>
                                        <?php echo $escape($quickColor['name']); ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                <?php endif; ?>

                <div class="quick-add-actions">
                    <div class="quick-add-stepper">
                        <button type="button" data-quick-add-step="-1" aria-label="Decrease quantity">&minus;</button>
                        <input type="number" name="quantity" value="1" min="1" max="<?php echo min(99, $quickAddStock); ?>" step="1" inputmode="numeric" aria-label="Quantity" data-quick-add-qty>
                        <button type="button" data-quick-add-step="1" aria-label="Increase quantity">+</button>
                    </div>
                    <button class="quick-add-submit" type="submit">ADD TO BAG</button>
                </div>
                <p class="quick-add-message" data-quick-add-message role="status" hidden></p>
            </div>
        <?php endif; ?>
    </form>
<?php endif; ?>
