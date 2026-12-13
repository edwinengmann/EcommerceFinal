<?php
require_once __DIR__ . '/../core/admin_helpers.php';

$destination = 'views/admin/category.php';
admin_require_post($destination);

$name = isset($_POST['category_name']) && is_string($_POST['category_name'])
    ? trim($_POST['category_name'])
    : '';
$description = isset($_POST['description']) && is_string($_POST['description'])
    ? trim($_POST['description'])
    : '';

if ($name === '' || strlen($name) > 150 || strlen($description) > 5000) {
    admin_redirect_message('Enter a category name of 1–150 characters and a description under 5,000 characters.', 'error', $destination);
}

try {
    $database = new Database();
    $statement = $database->getConnection()->prepare(
        "INSERT INTO inri_categories (category_name, description, status) VALUES (?, ?, 'active')"
    );
    $statement->bind_param('ss', $name, $description);
    $statement->execute();
    $statement->close();
    admin_redirect_message('Category added.', 'success', $destination);
} catch (mysqli_sql_exception $exception) {
    if ((int) $exception->getCode() === 1062) {
        admin_redirect_message('A category with that name already exists.', 'error', $destination);
    }

    error_log('INRI category creation failed: ' . $exception->getMessage());
    admin_redirect_message('The category could not be saved. Check database access and try again.', 'error', $destination);
}