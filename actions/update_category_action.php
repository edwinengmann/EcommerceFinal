<?php
require_once __DIR__ . '/../core/admin_helpers.php';

$destination = 'views/admin/category.php';
admin_require_post($destination);

$categoryId = isset($_POST['category_id']) && is_string($_POST['category_id'])
    ? filter_var($_POST['category_id'], FILTER_VALIDATE_INT)
    : false;
$name = isset($_POST['category_name']) && is_string($_POST['category_name'])
    ? trim($_POST['category_name'])
    : '';
$description = isset($_POST['description']) && is_string($_POST['description'])
    ? trim($_POST['description'])
    : '';
$status = isset($_POST['status']) && is_string($_POST['status']) ? $_POST['status'] : '';

if (
    $categoryId === false ||
    $categoryId < 1 ||
    $name === '' ||
    strlen($name) > 150 ||
    strlen($description) > 5000 ||
    !in_array($status, ['active', 'inactive'], true)
) {
    admin_redirect_message('Check the category details and status.', 'error', $destination);
}

try {
    $database = new Database();
    $statement = $database->getConnection()->prepare(
        'UPDATE inri_categories SET category_name = ?, description = ?, status = ? WHERE category_id = ?'
    );
    $statement->bind_param('sssi', $name, $description, $status, $categoryId);
    $statement->execute();
    $updated = $statement->affected_rows;
    $statement->close();

    if ($updated === 0) {
        admin_redirect_message('No category changes were saved. Check that the category exists and its details changed.', 'error', $destination);
    }

    admin_redirect_message('Category updated.', 'success', $destination);
} catch (mysqli_sql_exception $exception) {
    if ((int) $exception->getCode() === 1062) {
        admin_redirect_message('A category with that name already exists.', 'error', $destination);
    }

    error_log('INRI category update failed: ' . $exception->getMessage());
    admin_redirect_message('The category could not be updated. Check database access and try again.', 'error', $destination);
}