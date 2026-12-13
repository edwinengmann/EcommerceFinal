// AI DECLARATION
// My Contribution: 65%
// AI Contribution: 35%


<?php
require_once __DIR__ . '/../core/core.php';
require_once __DIR__ . '/../core/password_helpers.php';
require_once __DIR__ . '/../core/validation_helpers.php';

function register_redirect_with_message($message, $type = 'error', array $fieldErrors = [])
{
    $_SESSION['auth_message'] = $message;
    $_SESSION['auth_message_type'] = $type;
    // Keep what the customer typed (never the passwords) so they only fix the mistakes.
    $_SESSION['register_form'] = [
        'values' => [
            'first_name' => isset($_POST['first_name']) && is_string($_POST['first_name']) ? substr(trim($_POST['first_name']), 0, 100) : '',
            'last_name' => isset($_POST['last_name']) && is_string($_POST['last_name']) ? substr(trim($_POST['last_name']), 0, 100) : '',
            'email' => isset($_POST['email']) && is_string($_POST['email']) ? substr(trim($_POST['email']), 0, 191) : '',
            'phone' => isset($_POST['phone']) && is_string($_POST['phone']) ? substr(trim($_POST['phone']), 0, 30) : '',
        ],
        'errors' => $fieldErrors,
    ];
    redirect(auth_login_url('register'));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(auth_login_url('register'));
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
if (!isset($_SESSION['auth_csrf_token']) || !hash_equals($_SESSION['auth_csrf_token'], $submittedToken)) {
    register_redirect_with_message('Your session expired. Please try creating your account again.');
}

// Stop bots creating accounts in bulk: 20 new accounts per visitor address per hour
// (roomy, because a school or office network shares one address).
$registerIp = security_client_ip();
if (security_limit_reached('register_ip', $registerIp, 20, 3600)) {
    register_redirect_with_message('Too many new accounts were made from your connection. Please wait an hour and try again.');
}

$firstName = isset($_POST['first_name']) && is_string($_POST['first_name']) ? trim($_POST['first_name']) : '';
$lastName = isset($_POST['last_name']) && is_string($_POST['last_name']) ? trim($_POST['last_name']) : '';
$email = isset($_POST['email']) && is_string($_POST['email']) ? trim($_POST['email']) : '';
$phone = isset($_POST['phone']) && is_string($_POST['phone']) ? trim($_POST['phone']) : '';
$password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
$confirmPassword = isset($_POST['confirm_password']) && is_string($_POST['confirm_password'])
    ? $_POST['confirm_password']
    : '';

$fieldErrors = [];
if ($firstName === '') {
    $fieldErrors['first_name'] = 'Enter your first name.';
} elseif (strlen($firstName) > 100) {
    $fieldErrors['first_name'] = 'Your first name must be 100 characters or fewer.';
} elseif (!inri_valid_person_name($firstName)) {
    $fieldErrors['first_name'] = 'Use only letters in your first name (spaces, hyphens and apostrophes are fine).';
}
if ($lastName === '') {
    $fieldErrors['last_name'] = 'Enter your last name.';
} elseif (strlen($lastName) > 100) {
    $fieldErrors['last_name'] = 'Your last name must be 100 characters or fewer.';
} elseif (!inri_valid_person_name($lastName)) {
    $fieldErrors['last_name'] = 'Use only letters in your last name (spaces, hyphens and apostrophes are fine).';
}
if ($email === '') {
    $fieldErrors['email'] = 'Enter your email address.';
} elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
    $fieldErrors['email'] = 'Enter a valid email address, like name@example.com.';
}
if ($phone !== '' && !inri_valid_phone($phone)) {
    $fieldErrors['phone'] = 'Enter a valid phone number using digits, spaces, + or -, e.g. +233 24 123 4567.';
}
$passwordError = password_validation_error($password);
if ($passwordError !== null) {
    $fieldErrors['password'] = $passwordError;
} elseif (!hash_equals($password, $confirmPassword)) {
    $fieldErrors['confirm_password'] = 'Your password and confirmation do not match.';
}

if (count($fieldErrors) > 0) {
    register_redirect_with_message(
        count($fieldErrors) === 1
            ? 'Please fix the highlighted field below.'
            : 'Please fix the ' . count($fieldErrors) . ' highlighted fields below.',
        'error',
        $fieldErrors
    );
}

$passwordHash = password_hash($password, PASSWORD_DEFAULT);
if ($passwordHash === false) {
    error_log('INRI account registration could not hash the submitted password.');
    register_redirect_with_message('Account creation is temporarily unavailable. Please try again later.');
}

try {
    $database = new Database();
    $connection = $database->getConnection();
    $statement = $connection->prepare(
        "INSERT INTO inri_customer (first_name, last_name, email, phone, password, role) VALUES (?, ?, ?, ?, ?, 'customer')"
    );
    $phoneValue = $phone === '' ? null : $phone;
    $statement->bind_param('sssss', $firstName, $lastName, $email, $phoneValue, $passwordHash);
    $statement->execute();
    $statement->close();
    security_limit_hit('register_ip', $registerIp, $connection);

    unset($_SESSION['auth_csrf_token'], $_SESSION['register_form']);
    $_SESSION['login_email'] = $email;
    $_SESSION['auth_message'] = 'Your account is ready. Sign in to continue.';
    $_SESSION['auth_message_type'] = 'success';
    redirect(auth_login_url());
} catch (mysqli_sql_exception $exception) {
    if ((int) $exception->getCode() === 1062) {
        register_redirect_with_message(
            'An account with this email already exists.',
            'error',
            ['email' => 'This email is already registered. Sign in instead, or use a different email.']
        );
    }

    // Details stay in the server log; visitors never see database names.
    error_log('INRI account registration failed: ' . $exception->getMessage());
    register_redirect_with_message('Account creation is temporarily unavailable. Please try again later.');
}