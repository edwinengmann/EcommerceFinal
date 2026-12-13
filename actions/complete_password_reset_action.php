<?php
require_once __DIR__ . '/../core/password_reset_helpers.php';

function password_reset_complete_message($message, $type = 'error')
{
    $_SESSION['auth_message'] = $message;
    $_SESSION['auth_message_type'] = $type;
    redirect(auth_login_url());
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(app_url('views/reset_password.php'));
}

$submittedCsrfToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
if (
    !isset($_SESSION['auth_csrf_token'])
    || !is_string($_SESSION['auth_csrf_token'])
    || !hash_equals($_SESSION['auth_csrf_token'], $submittedCsrfToken)
) {
    $_SESSION['auth_message'] = 'Your session expired. Open your reset link and try again.';
    $_SESSION['auth_message_type'] = 'error';
    redirect(app_url('views/reset_password.php'));
}

$token = isset($_POST['token']) && is_string($_POST['token']) ? $_POST['token'] : '';
$tokenHash = password_reset_token_hash($token);
if ($tokenHash === null) {
    $_SESSION['auth_message'] = 'This reset link is invalid or expired. Request a new one.';
    $_SESSION['auth_message_type'] = 'error';
    redirect(app_url('views/reset_password.php'));
}

$password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
$confirmPassword = isset($_POST['confirm_password']) && is_string($_POST['confirm_password'])
    ? $_POST['confirm_password']
    : '';
$passwordError = password_validation_error($password);
if ($passwordError !== null) {
    $_SESSION['auth_message'] = $passwordError;
    $_SESSION['auth_message_type'] = 'error';
    redirect(app_url('views/reset_password.php?token=' . rawurlencode($token)));
}
if (!hash_equals($password, $confirmPassword)) {
    $_SESSION['auth_message'] = 'Your password and confirmation do not match.';
    $_SESSION['auth_message_type'] = 'error';
    redirect(app_url('views/reset_password.php?token=' . rawurlencode($token)));
}

$passwordHash = password_hash($password, PASSWORD_DEFAULT);
if ($passwordHash === false) {
    error_log('INRI password reset could not hash the submitted password.');
    password_reset_complete_message('Your password could not be updated. Please request a new reset link.');
}

$connection = null;
$transactionStarted = false;
try {
    $connection = (new Database())->getConnection();
    $connection->begin_transaction();
    $transactionStarted = true;

    $tokenStatement = $connection->prepare(
        'SELECT customer_id FROM inri_password_reset_tokens
        WHERE token_hash = ? AND expires_at > UTC_TIMESTAMP()
        LIMIT 1 FOR UPDATE'
    );
    $tokenStatement->bind_param('s', $tokenHash);
    $tokenStatement->execute();
    $tokenStatement->bind_result($customerId);
    $tokenFound = $tokenStatement->fetch();
    $tokenStatement->close();

    if (!$tokenFound) {
        $connection->rollback();
        $transactionStarted = false;
        $_SESSION['auth_message'] = 'This reset link is invalid or expired. Request a new one.';
        $_SESSION['auth_message_type'] = 'error';
        redirect(app_url('views/reset_password.php'));
    }

    $customerId = (int) $customerId;
    $updateStatement = $connection->prepare(
        'UPDATE inri_customer SET password = ? WHERE customer_id = ?'
    );
    $updateStatement->bind_param('si', $passwordHash, $customerId);
    $updateStatement->execute();
    $customerUpdated = $updateStatement->affected_rows === 1;
    $updateStatement->close();
    if (!$customerUpdated) {
        throw new RuntimeException('The reset token references a missing customer account.');
    }

    $deleteStatement = $connection->prepare(
        'DELETE FROM inri_password_reset_tokens WHERE customer_id = ?'
    );
    $deleteStatement->bind_param('i', $customerId);
    $deleteStatement->execute();
    $deleteStatement->close();

    $connection->commit();
    $transactionStarted = false;
    password_reset_complete_message(
        'Your password has been updated. Sign in with your new password.',
        'success'
    );
} catch (mysqli_sql_exception $exception) {
    if ($transactionStarted && $connection !== null) {
        $connection->rollback();
    }
    error_log('INRI password reset completion failed: ' . $exception->getMessage());
    password_reset_complete_message('Your password could not be updated. Please request a new reset link.');
} catch (RuntimeException $exception) {
    if ($transactionStarted && $connection !== null) {
        $connection->rollback();
    }
    error_log('INRI password reset completion failed: ' . $exception->getMessage());
    password_reset_complete_message('Your password could not be updated. Please request a new reset link.');
}
