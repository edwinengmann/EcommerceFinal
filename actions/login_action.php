// AI DECLARATION
// My Contribution: 75%
// AI Contribution: 25%



<?php
require_once __DIR__ . '/../core/cart_helpers.php';

function login_redirect_with_message($message, $type = 'error')
{
    $_SESSION['auth_message'] = $message;
    $_SESSION['auth_message_type'] = $type;
    unset($_SESSION['auth_email']);
    // Keep the email so only the password needs re-typing.
    $typedEmail = isset($_POST['email']) && is_string($_POST['email']) ? substr(trim($_POST['email']), 0, 191) : '';
    if ($typedEmail !== '') {
        $_SESSION['login_email'] = $typedEmail;
    }
    redirect(auth_login_url());
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(auth_login_url());
}

$submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
    ? $_POST['csrf_token']
    : '';
if (!isset($_SESSION['auth_csrf_token']) || !hash_equals($_SESSION['auth_csrf_token'], $submittedToken)) {
    login_redirect_with_message('Your session expired. Please try signing in again.');
}

$email = isset($_POST['email']) && is_string($_POST['email']) ? trim($_POST['email']) : '';
$password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191 || $password === '' || strlen($password) > 255) {
    login_redirect_with_message('Enter a valid email address and password.');
}

// Password guessing: at most 5 wrong tries per account and 50 per visitor
// address every 15 minutes. The same message shows whether or not the
// account exists, so outsiders cannot use it to find registered emails.
$loginIp = security_client_ip();
if (security_limit_reached('login_email', $email, 5, 900) || security_limit_reached('login_ip', $loginIp, 50, 900)) {
    login_redirect_with_message('Too many sign-in attempts. Please wait 15 minutes and try again, or reset your password.');
}

try {
    $database = new Database();
    $connection = $database->getConnection();
    $statement = $connection->prepare(
        'SELECT c.customer_id, c.first_name, c.last_name, c.email, c.password, c.role, c.phone,
            COALESCE((
                SELECT media.image_path
                FROM inri_images media
                WHERE media.image_section = \'customer\' AND media.owner_id = c.customer_id
                ORDER BY media.is_cover DESC, media.sort_order ASC, media.image_id ASC
                LIMIT 1
            ), c.profile_image) AS profile_image
        FROM inri_customer c WHERE c.email = ? LIMIT 1'
    );
    $statement->bind_param('s', $email);
    $statement->execute();
    $statement->bind_result($customerId, $firstName, $lastName, $customerEmail, $passwordHash, $role, $phone, $profileImage);
    $customerFound = $statement->fetch();
    $statement->close();

    // Check a stand-in hash when there is no account, so both cases take the same time.
    $passwordOk = password_verify(
        $password,
        $customerFound ? (string) $passwordHash : '$2y$10$/x2LVPlGd2By7weYcFpseOtIb7oHKz4KNaLrzr96ZpU31atbxUw6G'
    );
    if (!$customerFound || !$passwordOk) {
        security_limit_hit('login_email', $email, $connection);
        security_limit_hit('login_ip', $loginIp, $connection);
        login_redirect_with_message('The email or password you entered is incorrect.');
    }
    security_limit_clear('login_email', $email, $connection);

    session_regenerate_id(true);
    $isAdmin = $role === 'admin'
        && strtolower(trim((string) $customerEmail)) === INRI_ADMIN_EMAIL;
    $_SESSION['customer_id'] = (int) $customerId;
    $_SESSION['user_role'] = $isAdmin ? 1 : 0;
    $_SESSION['first_name'] = $firstName;
    $_SESSION['last_name'] = $lastName;
    $_SESSION['email'] = $customerEmail;
    $_SESSION['phone'] = $phone;
    $_SESSION['profile_image'] = $profileImage;
    try {
        cart_migrate_guest_items($connection);
    } catch (mysqli_sql_exception $cartException) {
        error_log('INRI guest cart migration after sign-in failed: ' . $cartException->getMessage());
        unset(
            $_SESSION['customer_id'],
            $_SESSION['user_role'],
            $_SESSION['first_name'],
            $_SESSION['last_name'],
            $_SESSION['email'],
            $_SESSION['phone'],
            $_SESSION['profile_image']
        );
        login_redirect_with_message(
            'Your bag could not be saved to your account. Please try signing in again later.',
            'error'
        );
    }

    unset($_SESSION['login_email'], $_SESSION['register_form']);
    unset($_SESSION['login_time']);
    auth_start_tab_session();
    auth_redirect_after_login($isAdmin ? 'views/admin/index.php' : 'views/all_products.php');
} catch (mysqli_sql_exception $exception) {
    error_log('INRI sign-in failed: ' . $exception->getMessage());
    // Details stay in the server log; visitors never see database names.
    login_redirect_with_message('Sign-in is temporarily unavailable. Please try again later.');
}