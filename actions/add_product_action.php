// AI DECLARATION
// My Contribution: 65%
// AI Contribution: 35%


<?php
require_once __DIR__ . '/../core/admin_helpers.php';

$destination = 'views/admin/product.php';
admin_require_post($destination);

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
    $connection->begin_transaction();
    $transactionStarted = true;
    $uploadedImage = admin_save_product_image($_FILES['product_image'] ?? null);
    $imagePath = $uploadedImage;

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
        'INSERT INTO inri_products (category_id, product_name, product_description, price, sale_price, size, color, stock_quantity, product_image, status, is_featured)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->bind_param(
        'issddssissi',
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
        $featured
    );
    $statement->execute();
    $productId = (int) $connection->insert_id;
    $statement->close();

    if ($imagePath !== null) {
        register_store_image($connection, 'product', $productId, $imagePath, 0, 1);
    }

    $connection->commit();
    $transactionStarted = false;
    admin_redirect_message('Product added to the catalog.', 'success', $destination);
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

    error_log('INRI product creation failed: ' . $exception->getMessage());
    admin_redirect_message('The product could not be saved. Check category and database access.', 'error', $destination);
} catch (RuntimeException $exception) {
    if ($connection instanceof mysqli && $transactionStarted) {
        $connection->rollback();
    }
    admin_discard_product_image($uploadedImage);
    error_log('INRI product image upload failed: ' . $exception->getMessage());
    admin_redirect_message($exception->getMessage(), 'error', $destination);
}