<?php
require_once __DIR__ . '/../core/core.php';
require_once __DIR__ . '/../core/image_upload.php';
require_once __DIR__ . '/../core/validation_helpers.php';

function account_redirect_with_message($message, $type = 'error')
{
    $_SESSION['account_message'] = $message;
    $_SESSION['account_message_type'] = $type;
    redirect(app_url('views/account/my_account.php?tab=profile'));
}

require_login();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(app_url('views/account/my_account.php'));
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
if (!isset($_SESSION['auth_csrf_token']) || !hash_equals($_SESSION['auth_csrf_token'], $submittedToken)) {
    account_redirect_with_message('Your session expired. Please reload your account and try again.');
}

$firstName = isset($_POST['first_name']) && is_string($_POST['first_name']) ? trim($_POST['first_name']) : '';
$lastName = isset($_POST['last_name']) && is_string($_POST['last_name']) ? trim($_POST['last_name']) : '';
$phone = isset($_POST['phone']) && is_string($_POST['phone']) ? trim($_POST['phone']) : '';
if (!inri_valid_person_name($firstName) || !inri_valid_person_name($lastName)) {
    account_redirect_with_message('Use only letters in your first and last name (spaces, hyphens and apostrophes are fine).');
}
if ($phone !== '' && !inri_valid_phone($phone)) {
    account_redirect_with_message('Enter a valid phone number using digits, spaces, + or -, e.g. +233 24 123 4567.');
}

$connection = null;
$transactionStarted = false;
$uploadedImage = null;

try {
    $database = new Database();
    $connection = $database->getConnection();
    $connection->begin_transaction();
    $transactionStarted = true;
    $uploadedImage = save_store_image_upload($_FILES['profile_image'] ?? null, 'customers');
    $phoneValue = $phone === '' ? null : $phone;
    $customerId = (int) $_SESSION['customer_id'];

    $statement = $connection->prepare(
        'UPDATE inri_customer
        SET first_name = ?, last_name = ?, phone = ?, profile_image = COALESCE(?, profile_image)
        WHERE customer_id = ?'
    );
    $statement->bind_param('ssssi', $firstName, $lastName, $phoneValue, $uploadedImage, $customerId);
    $statement->execute();
    $statement->close();

    if ($uploadedImage !== null) {
        delete_store_images($connection, 'customer', $customerId);
        register_store_image($connection, 'customer', $customerId, $uploadedImage, 0, 1);
    }

    $connection->commit();
    $transactionStarted = false;

    $_SESSION['first_name'] = $firstName;
    $_SESSION['last_name'] = $lastName;
    $_SESSION['phone'] = $phoneValue;
    if ($uploadedImage !== null) {
        $_SESSION['profile_image'] = $uploadedImage;
    }

    account_redirect_with_message('Your profile has been updated.', 'success');
} catch (InvalidArgumentException $exception) {
    if ($connection instanceof mysqli && $transactionStarted) {
        $connection->rollback();
    }
    discard_store_image_upload($uploadedImage, 'customers');
    account_redirect_with_message($exception->getMessage());
} catch (mysqli_sql_exception $exception) {
    if ($connection instanceof mysqli && $transactionStarted) {
        $connection->rollback();
    }
    discard_store_image_upload($uploadedImage, 'customers');
    error_log('INRI account update failed: ' . $exception->getMessage());
    account_redirect_with_message('Your profile could not be saved. Check the database connection and try again.');
} catch (RuntimeException $exception) {
    if ($connection instanceof mysqli && $transactionStarted) {
        $connection->rollback();
    }
    discard_store_image_upload($uploadedImage, 'customers');
    error_log('INRI profile image upload failed: ' . $exception->getMessage());
    account_redirect_with_message($exception->getMessage());
}
