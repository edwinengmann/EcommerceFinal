<?php
require_once __DIR__ . '/../core/admin_helpers.php';

$destination = 'views/admin/product.php';
admin_require_post($destination);

$productId = isset($_POST['product_id']) && is_string($_POST['product_id'])
    ? filter_var($_POST['product_id'], FILTER_VALIDATE_INT)
    : false;
if ($productId === false || $productId < 1) {
    admin_redirect_message('The selected product is not valid.', 'error', $destination);
}
$_SESSION['admin_open_product_id'] = $productId;
$_SESSION['admin_product_search_query'] = isset($_POST['catalog_query']) && is_string($_POST['catalog_query'])
    ? substr(trim($_POST['catalog_query']), 0, 100)
    : '';

try {
    $data = admin_read_product_input();
} catch (InvalidArgumentException $exception) {
    admin_redirect_message($exception->getMessage(), 'error', $destination);
}

$connection = null;
$transactionStarted = false;
$uploadedImage = null;

try {
    $database = new Database();
    $connection = $database->getConnection();
    // Done before any transaction: widening the column commits implicitly.
    $colorLimit = product_color_column_length($connection);
    $imageLookup = $connection->prepare(
        'SELECT COALESCE((
            SELECT media.image_path
            FROM inri_images media
            WHERE media.image_section = \'product\' AND media.owner_id = p.product_id
            ORDER BY media.is_cover DESC, media.sort_order ASC, media.image_id ASC
            LIMIT 1
        ), p.product_image) AS product_image
        FROM inri_products p WHERE p.product_id = ?'
    );
    $imageLookup->bind_param('i', $productId);
    $imageLookup->execute();
    $imageLookup->bind_result($existingImage);
    $productFound = $imageLookup->fetch();
    $imageLookup->close();

    if (!$productFound) {
        admin_redirect_message('That product no longer exists.', 'error', $destination);
    }

    $connection->begin_transaction();
    $transactionStarted = true;
    $uploadedImage = admin_save_product_image($_FILES['product_image'] ?? null);
    $imagePath = $uploadedImage ?? $existingImage;

    $categoryId = $data['category_id'];
    $name = $data['product_name'];
    $description = $data['product_description'];
    $price = $data['price'];
    $salePrice = $data['sale_price'];
    $size = $data['size'];
    $color = $data['color'];
    if ($color !== null && strlen($color) > $colorLimit) {
        throw new InvalidArgumentException('The colour list is too long for the database. Run database/product_colours_migration.sql, or use fewer colours.');
    }
    $stock = $data['stock_quantity'];
    $status = $data['status'];
    $featured = $data['is_featured'];

    $statement = $connection->prepare(
        'UPDATE inri_products
        SET category_id = ?, product_name = ?, product_description = ?, price = ?, sale_price = ?, size = ?, color = ?, stock_quantity = ?, product_image = ?, status = ?, is_featured = ?
        WHERE product_id = ?'
    );
    $statement->bind_param(
        'issddssissii',
        $categoryId,
        $name,
        $description,
        $price,
        $salePrice,
        $size,
        $color,
        $stock,
        $imagePath,
        $status,
        $featured,
        $productId
    );
    $statement->execute();
    $statement->close();

    delete_store_images($connection, 'product', $productId);
    if ($imagePath !== null && $imagePath !== '') {
        register_store_image($connection, 'product', $productId, $imagePath, 0, 1);
    }

    $connection->commit();
    $transactionStarted = false;
    // Saved: close the edit form and bring the admin back to this product in the list.
    unset($_SESSION['admin_open_product_id']);
    $_SESSION['admin_saved_product_id'] = $productId;
    admin_redirect_message('Product updated.', 'success', $destination);
} catch (InvalidArgumentException $exception) {
    if ($connection instanceof mysqli && $transactionStarted) {
        $connection->rollback();
    }
    admin_discard_product_image($uploadedImage);
    admin_redirect_message($exception->getMessage(), 'error', $destination);
} catch (mysqli_sql_exception $exception) {
    if ($connection instanceof mysqli && $transactionStarted) {
        $connection->rollback();
    }
    admin_discard_product_image($uploadedImage);

    if ((int) $exception->getCode() === 1062) {
        admin_redirect_message('This product conflicts with an existing catalog entry. Check the product details and try again.', 'error', $destination);
    }

    error_log('INRI product update failed: ' . $exception->getMessage());
    admin_redirect_message('The product could not be updated. Check category and database access.', 'error', $destination);
} catch (RuntimeException $exception) {
    if ($connection instanceof mysqli && $transactionStarted) {
        $connection->rollback();
    }
    admin_discard_product_image($uploadedImage);
    error_log('INRI product image upload failed: ' . $exception->getMessage());
    admin_redirect_message($exception->getMessage(), 'error', $destination);
}