<?php
require_once __DIR__ . '/../core/password_reset_helpers.php';

function password_reset_request_message($message, $type = 'success')
{
    $_SESSION['auth_message'] = $message;
    $_SESSION['auth_message_type'] = $type;
    redirect(app_url('views/reset_password.php'));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(app_url('views/reset_password.php'));
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
if (
    !isset($_SESSION['auth_csrf_token'])
    || !is_string($_SESSION['auth_csrf_token'])
    || !hash_equals($_SESSION['auth_csrf_token'], $submittedToken)
) {
    password_reset_request_message('Your session expired. Please request a new reset link.', 'error');
}

$email = isset($_POST['email']) && is_string($_POST['email']) ? trim($_POST['email']) : '';
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
    password_reset_request_message('Enter a valid email address.', 'error');
}

$connection = null;
$transactionStarted = false;
try {
    $mailConfig = password_reset_email_config();
    $connection = (new Database())->getConnection();
    $statement = $connection->prepare(
        'SELECT customer_id FROM inri_customer WHERE email = ? LIMIT 1'
    );
    $statement->bind_param('s', $email);
    $statement->execute();
    $statement->bind_result($customerId);
    $customerFound = $statement->fetch();
    $statement->close();

    if ($customerFound) {
        $customerId = (int) $customerId;
        $rateLimitStatement = $connection->prepare(
            'SELECT reset_id FROM inri_password_reset_tokens
            WHERE customer_id = ? AND created_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 60 SECOND)
            LIMIT 1'
        );
        $rateLimitStatement->bind_param('i', $customerId);
        $rateLimitStatement->execute();
        $rateLimitStatement->store_result();
        $recentRequestExists = $rateLimitStatement->num_rows > 0;
        $rateLimitStatement->close();

        if (!$recentRequestExists) {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);

            $connection->begin_transaction();
            $transactionStarted = true;
            $deleteStatement = $connection->prepare(
                'DELETE FROM inri_password_reset_tokens WHERE customer_id = ?'
            );
            $deleteStatement->bind_param('i', $customerId);
            $deleteStatement->execute();
            $deleteStatement->close();

            $insertStatement = $connection->prepare(
                'INSERT INTO inri_password_reset_tokens (customer_id, token_hash, expires_at)
                VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 60 MINUTE))'
            );
            $insertStatement->bind_param('is', $customerId, $tokenHash);
            $insertStatement->execute();
            $insertStatement->close();
            $connection->commit();
            $transactionStarted = false;

            if (!password_reset_send_email($email, $token, $mailConfig)) {
                error_log('INRI password reset email could not be handed to the configured mail transport.');
                $cleanupStatement = $connection->prepare(
                    'DELETE FROM inri_password_reset_tokens WHERE token_hash = ?'
                );
                $cleanupStatement->bind_param('s', $tokenHash);
                $cleanupStatement->execute();
                $cleanupStatement->close();
            }
        }
    }

    password_reset_request_message(
        'If an account exists for that email, a password reset link will be sent. Check your inbox.'
    );
} catch (mysqli_sql_exception $exception) {
    if ($transactionStarted && $connection !== null) {
        $connection->rollback();
    }
    error_log('INRI password reset request failed: ' . $exception->getMessage());
    password_reset_request_message('Your reset request could not be completed. Please try again later.', 'error');
} catch (RuntimeException $exception) {
    if ($transactionStarted && $connection !== null) {
        $connection->rollback();
    }
    error_log('INRI password reset is not configured: ' . $exception->getMessage());
    password_reset_request_message('Password reset is temporarily unavailable. Please try again later.', 'error');
}
