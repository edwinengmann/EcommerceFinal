<?php
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/image_upload.php';
require_once __DIR__ . '/product_helpers.php';

function admin_redirect_message($message, $type, $destination)
{
    $_SESSION['admin_message'] = $message;
    $_SESSION['admin_message_type'] = $type;
    redirect(app_url($destination));
}

/**
 * Make sure the Men, Women and Unisex categories exist in whichever database
 * the app is connected to (local or live). Existing rows are left untouched,
 * so an admin can still rename, describe or deactivate them.
 */
function admin_ensure_default_categories($connection)
{
    $defaults = [
        'Men' => ['men', 'mens', "men's", 'male', 'menswear', "men's wear"],
        'Women' => ['women', 'womens', "women's", 'female', 'womenswear', "women's wear"],
        'Unisex' => ['unisex', 'gender neutral', 'gender-neutral', 'all gender', 'all-gender'],
    ];

    foreach ($defaults as $name => $aliases) {
        $placeholders = implode(',', array_fill(0, count($aliases), '?'));
        $check = $connection->prepare(
            "SELECT 1 FROM inri_categories WHERE LOWER(category_name) IN ($placeholders) LIMIT 1"
        );
        $check->bind_param(str_repeat('s', count($aliases)), ...$aliases);
        $check->execute();
        $check->store_result();
        $exists = $check->num_rows > 0;
        $check->close();

        if ($exists) {
            continue;
        }

        $description = $name . ' product collection';
        $insert = $connection->prepare(
            "INSERT INTO inri_categories (category_name, description, status) VALUES (?, ?, 'active')"
        );
        $insert->bind_param('ss', $name, $description);
        $insert->execute();
        $insert->close();
    }
}

function admin_require_post($destination)
{
    require_admin();

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        redirect(app_url($destination));
    }

    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : '';
    if (
        !isset($_SESSION['auth_csrf_token']) ||
        !hash_equals($_SESSION['auth_csrf_token'], $submittedToken)
    ) {
        admin_redirect_message('Your session expired. Please try again.', 'error', $destination);
    }
}

function admin_read_product_input()
{
    $categoryValue = isset($_POST['category_id']) && is_string($_POST['category_id'])
        ? $_POST['category_id']
        : '';
    $categoryId = filter_var($categoryValue, FILTER_VALIDATE_INT);
    $name = isset($_POST['product_name']) && is_string($_POST['product_name']) ? trim($_POST['product_name']) : '';
    $description = isset($_POST['product_description']) && is_string($_POST['product_description'])
        ? trim($_POST['product_description'])
        : '';
    $priceValue = isset($_POST['price']) && is_string($_POST['price']) ? $_POST['price'] : '';
    $saleValue = isset($_POST['sale_price']) && is_string($_POST['sale_price']) ? trim($_POST['sale_price']) : '';
    $hasSizes = isset($_POST['has_sizes']) && $_POST['has_sizes'] === '1';
    $sizeValues = $hasSizes && isset($_POST['sizes']) && is_array($_POST['sizes']) ? $_POST['sizes'] : [];
    $allowedSizes = ['S', 'M', 'L', 'XL', 'XXL', 'XXXL'];
    $selectedSizes = [];
    $invalidSize = $hasSizes && (!isset($_POST['sizes']) || !is_array($_POST['sizes']));
    foreach ($sizeValues as $sizeValue) {
        if (!is_string($sizeValue) || !in_array($sizeValue, $allowedSizes, true)) {
            $invalidSize = true;
            continue;
        }
        $selectedSizes[] = $sizeValue;
    }
    $selectedSizes = array_values(array_unique($selectedSizes));
    $size = implode(', ', $selectedSizes);

    $colorInput = isset($_POST['colors']) && is_string($_POST['colors']) ? trim($_POST['colors']) : '';
    $invalidColor = false;
    foreach (explode(',', $colorInput) as $colorEntry) {
        $colorEntry = trim($colorEntry);
        if ($colorEntry === '') {
            continue;
        }
        if (!preg_match('/\A[\p{L}\p{N}][\p{L}\p{N} \'&\/.-]{0,39}(\s*#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}))?\z/u', $colorEntry)) {
            $invalidColor = true;
        }
    }
    $colorOptions = product_color_options($colorInput);
    if ($invalidColor || count($colorOptions) > 12) {
        throw new InvalidArgumentException('Enter up to 12 colours separated by commas, e.g. Black, Off White, Olive #556B2F.');
    }
    $color = implode(', ', array_map(static function ($option) {
        $stored = $option['name'];
        if ($option['hex'] !== null && $option['hex'] !== product_color_swatch($option['name'])) {
            $stored .= ' ' . $option['hex'];
        }
        return $stored;
    }, $colorOptions));
    if (strlen($color) > 255) {
        throw new InvalidArgumentException('The colour list is too long. Use shorter names or fewer colours.');
    }
    $stockValue = isset($_POST['stock_quantity']) && is_string($_POST['stock_quantity'])
        ? $_POST['stock_quantity']
        : '';
    $status = isset($_POST['status']) && is_string($_POST['status']) ? $_POST['status'] : '';
    $price = filter_var($priceValue, FILTER_VALIDATE_FLOAT);
    $salePrice = $saleValue === '' ? null : filter_var($saleValue, FILTER_VALIDATE_FLOAT);
    $stock = filter_var($stockValue, FILTER_VALIDATE_INT);

    if (
        $categoryId === false ||
        $categoryId < 1 ||
        $name === '' ||
        strlen($name) > 200 ||
        strlen($description) > 10000 ||
        $price === false ||
        $price < 0 ||
        $price > 99999999.99 ||
        ($saleValue !== '' && ($salePrice === false || $salePrice <= 0 || $salePrice >= $price)) ||
        $invalidSize ||
        ($hasSizes && count($selectedSizes) === 0) ||
        strlen($size) > 30 ||
        $stock === false ||
        $stock < 0 ||
        !in_array($status, ['active', 'inactive'], true)
    ) {
        throw new InvalidArgumentException($hasSizes && count($selectedSizes) === 0
            ? 'Select at least one size, or switch off "This product comes in sizes".'
            : 'Check the product details, category, price, stock, and available sizes.');
    }

    return [
        'category_id' => $categoryId,
        'product_name' => $name,
        'product_description' => $description === '' ? null : $description,
        'price' => $price,
        'sale_price' => $salePrice,
        'size' => $size === '' ? null : $size,
        'color' => $color === '' ? null : $color,
        'stock_quantity' => $stock,
        'status' => $status,
        'is_featured' => isset($_POST['is_featured']) ? 1 : 0,
    ];
}

function admin_save_product_image($file)
{
    return save_store_image_upload($file, 'products');
}

function admin_discard_product_image($imagePath)
{
    discard_store_image_upload($imagePath, 'products');
}
