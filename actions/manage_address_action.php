<?php
require_once __DIR__ . '/../core/address_helpers.php';
require_login();

$destination = 'views/account/my_account.php?tab=addresses';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(app_url($destination));
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
if (
    !isset($_SESSION['auth_csrf_token'])
    || !is_string($_SESSION['auth_csrf_token'])
    || !hash_equals($_SESSION['auth_csrf_token'], $submittedToken)
) {
    $_SESSION['account_message'] = 'Your session expired. Please reload and try again.';
    $_SESSION['account_message_type'] = 'error';
    redirect(app_url($destination));
}

$action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
$customerId = (int) $_SESSION['customer_id'];

try {
    $connection = (new Database())->getConnection();
    if ($action === 'delete') {
        $addressIdInput = isset($_POST['address_id']) && is_string($_POST['address_id'])
            ? $_POST['address_id']
            : '';
        $addressId = filter_var($addressIdInput, FILTER_VALIDATE_INT);
        if ($addressId === false || $addressId < 1) {
            throw new InvalidArgumentException('Choose a valid saved address.');
        }

        $statement = $connection->prepare(
            'DELETE FROM inri_customer_addresses WHERE address_id = ? AND customer_id = ?'
        );
        $statement->bind_param('ii', $addressId, $customerId);
        $statement->execute();
        $deleted = $statement->affected_rows === 1;
        $statement->close();
        if (!$deleted) {
            throw new InvalidArgumentException('That saved address could not be found.');
        }

        $_SESSION['account_message'] = 'Saved address removed.';
    } elseif ($action === 'save') {
        $address = address_read_input($_POST);
        address_save($connection, $customerId, $address);
        $_SESSION['account_message'] = 'Address saved to your profile.';
    } else {
        throw new InvalidArgumentException('Choose whether to save or remove an address.');
    }

    $_SESSION['account_message_type'] = 'success';
} catch (InvalidArgumentException $exception) {
    $_SESSION['account_message'] = $exception->getMessage();
    $_SESSION['account_message_type'] = 'error';
} catch (mysqli_sql_exception $exception) {
    error_log('INRI saved address update failed: ' . $exception->getMessage());
    $_SESSION['account_message'] = 'Your saved address could not be updated. Please try again later.';
    $_SESSION['account_message_type'] = 'error';
}

redirect(app_url($destination));
