<?php
$sizeChoices = [
    'S' => 'SMALL (S)',
    'M' => 'MEDIUM (M)',
    'L' => 'LARGE (L)',
    'XL' => 'XL',
    'XXL' => 'XXL',
    'XXXL' => 'XXXL',
];
$productHasSizes = $editingProduct === null || trim((string) ($editingProduct['size'] ?? '')) !== '';
$productColors = $editingProduct === null ? '' : (string) ($editingProduct['color'] ?? '');
$selectedSizes = $editingProduct === null
    ? array_keys($sizeChoices)
    : array_values(array_intersect(
        array_keys($sizeChoices),
        array_map('trim', explode(',', (string) ($editingProduct['size'] ?? '')))
    ));
if (count($selectedSizes) === 0) {
    $selectedSizes = array_keys($sizeChoices);
}
?>
<div class="admin-form-grid">
    <label class="admin-field admin-field--wide">
        <span>PRODUCT NAME</span>
        <input name="product_name" type="text" maxlength="200" value="<?php echo $editingProduct !== null ? $escape($editingProduct['product_name']) : ''; ?>" required>
    </label>
    <label class="admin-field">
        <span>CATEGORY / SHOP SEGMENT</span>
        <select name="category_id" required>
            <option value="">Select category</option>
            <?php foreach ($categories as $category): ?>
                <option value="<?php echo (int) $category['category_id']; ?>" <?php echo $editingProduct !== null && (int) $editingProduct['category_id'] === (int) $category['category_id'] ? 'selected' : ''; ?>>
                    <?php echo $escape($category['category_name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="admin-field">
        <span>PRICE (GHS)</span>
        <input name="price" type="number" min="0" max="99999999.99" step="0.01" value="<?php echo $editingProduct !== null ? $escape($editingProduct['price']) : ''; ?>" required>
    </label>
    <label class="admin-field">
        <span>SALE PRICE (OPTIONAL)</span>
        <input name="sale_price" type="number" min="0.01" max="99999999.99" step="0.01" value="<?php echo $editingProduct !== null && $editingProduct['sale_price'] !== null ? $escape($editingProduct['sale_price']) : ''; ?>">
    </label>
    <div class="admin-field admin-field--wide admin-size-group" role="group" aria-label="Available sizes">
        <span>SIZES</span>
        <label class="admin-checkbox admin-has-sizes">
            <input type="checkbox" name="has_sizes" value="1" <?php echo $productHasSizes ? 'checked' : ''; ?>>
            <span>THIS PRODUCT COMES IN SIZES</span>
        </label>
        <div class="admin-size-options">
            <?php foreach ($sizeChoices as $sizeValue => $sizeLabel): ?>
                <label class="admin-size-option">
                    <input type="checkbox" name="sizes[]" value="<?php echo $escape($sizeValue); ?>" <?php echo in_array($sizeValue, $selectedSizes, true) ? 'checked' : ''; ?>>
                    <span><?php echo $escape($sizeLabel); ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <small class="admin-size-help">Uncheck any size not offered. Switch off "comes in sizes" for items like bags, caps or accessories — customers then won't be asked to pick a size.</small>
    </div>
    <label class="admin-field admin-field--wide">
        <span>COLOUR OPTIONS (OPTIONAL)</span>
        <input name="colors" type="text" maxlength="255" value="<?php echo $escape($productColors); ?>" placeholder="e.g. Black, Off White, Olive">
        <small>Separate colours with commas. Customers will be asked to choose one. Leave empty if the product only comes in one colour. Add a hex code for an exact swatch, e.g. <code>Forest #228B22</code>.</small>
        <?php $colorPreview = product_color_options($productColors); ?>
        <?php if (count($colorPreview) > 0): ?>
            <span class="admin-color-preview" aria-label="Colour preview">
                <?php foreach ($colorPreview as $colorOption): ?>
                    <span class="color-chip">
                        <?php if ($colorOption['hex'] !== null): ?>
                            <i style="background: <?php echo $escape($colorOption['hex']); ?>"></i>
                        <?php endif; ?>
                        <?php echo $escape($colorOption['name']); ?>
                    </span>
                <?php endforeach; ?>
            </span>
        <?php endif; ?>
    </label>
    <label class="admin-field">
        <span>STOCK QUANTITY</span>
        <input name="stock_quantity" type="number" min="0" step="1" value="<?php echo $editingProduct !== null ? (int) $editingProduct['stock_quantity'] : '0'; ?>" required>
        <small>Admin inventory only; this quantity is not shown in the shop.</small>
    </label>
    <label class="admin-field">
        <span>STATUS</span>
        <select name="status">
            <option value="active" <?php echo $editingProduct !== null && $editingProduct['status'] === 'active' ? 'selected' : ''; ?>>Active</option>
            <option value="inactive" <?php echo $editingProduct !== null && $editingProduct['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
        </select>
    </label>
    <label class="admin-field admin-field--wide">
        <span>DESCRIPTION</span>
        <textarea name="product_description" rows="3" maxlength="10000"><?php echo $editingProduct !== null ? $escape($editingProduct['product_description']) : ''; ?></textarea>
    </label>
    <label class="admin-field admin-field--wide">
        <span>PRODUCT IMAGE (JPG, PNG, WEBP; MAX 5 MB)</span>
        <input name="product_image" type="file" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
        <?php if ($editingProduct !== null && !empty($editingProduct['product_image'])): ?>
            <small>Current image: <?php echo $escape(basename($editingProduct['product_image'])); ?>. Choose a new file to replace it.</small>
        <?php endif; ?>
    </label>
    <label class="admin-checkbox admin-field--wide">
        <input type="checkbox" name="is_featured" value="1" <?php echo $editingProduct !== null && (int) $editingProduct['is_featured'] === 1 ? 'checked' : ''; ?>>
        <span>FEATURE THIS PRODUCT</span>
    </label>
</div>
