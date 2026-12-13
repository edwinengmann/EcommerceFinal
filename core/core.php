<?php
// AI DECLARATION
// My Contribution: 65%
// AI Contribution: 35%




if (session_status() === PHP_SESSION_NONE) {
    // Login cookie: hidden from page scripts, not sent by other websites' forms,
    // and only session ids made by this server are accepted.
    @ini_set('session.cookie_httponly', '1');
    @ini_set('session.cookie_samesite', 'Lax');
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');

    session_start();

}

// Signed-in sessions end after inactivity (admin 30 minutes, customers 2 hours)
// and always after 12 hours, so a shared or reopened laptop is not left signed in.
if (isset($_SESSION['customer_id'])) {
    $inriNow = time();
    $inriIdleLimit = isset($_SESSION['user_role']) && (int) $_SESSION['user_role'] === 1 ? 1800 : 7200;
    $inriLastActivity = isset($_SESSION['last_activity']) ? (int) $_SESSION['last_activity'] : $inriNow;
    $inriLoginTime = isset($_SESSION['login_time']) ? (int) $_SESSION['login_time'] : $inriNow;
    if ($inriNow - $inriLastActivity > $inriIdleLimit || $inriNow - $inriLoginTime > 43200) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['auth_message'] = 'You were signed out because the site was not used for a while. Please sign in again.';
        $_SESSION['auth_message_type'] = 'error';
    } else {
        $_SESSION['last_activity'] = $inriNow;
        if (!isset($_SESSION['login_time'])) {
            $_SESSION['login_time'] = $inriNow;
        }
    }
    unset($inriNow, $inriIdleLimit, $inriLastActivity, $inriLoginTime);
}



date_default_timezone_set('Africa/Accra');

define('INRI_ADMIN_EMAIL', 'admin@gmail.com');

require_once __DIR__ . '/db_class.php';
require_once __DIR__ . '/security_helpers.php';


function app_url($path = '')
{
    static $basePath = null;

    if ($basePath === null) {
        $applicationRoot = realpath(dirname(__DIR__));
        $executingScript = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
        $scriptUrl = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $rootPrefix = $applicationRoot
            ? rtrim(str_replace('\\', '/', $applicationRoot), '/') . '/'
            : '';
        $scriptPath = $executingScript
            ? str_replace('\\', '/', $executingScript)
            : '';

        if ($rootPrefix !== '' && strpos($scriptPath, $rootPrefix) === 0) {
            $relativeScript = substr($scriptPath, strlen($rootPrefix));
            $scriptSuffix = '/' . $relativeScript;

            if (substr($scriptUrl, -strlen($scriptSuffix)) === $scriptSuffix) {
                $basePath = substr($scriptUrl, 0, -strlen($scriptSuffix));
            }
        }

        if ($basePath === null) {
            $basePath = '';
        }
    }

    return rtrim($basePath, '/') . '/' . ltrim($path, '/');
}



function get_ip()
{
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {

        return $_SERVER['HTTP_CLIENT_IP'];

    }


    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {

        return trim(
            explode(
                ',',
                $_SERVER['HTTP_X_FORWARDED_FOR']
            )[0]
        );

    }


    return $_SERVER['REMOTE_ADDR']
        ?? '0.0.0.0';
}



function redirect($url)
{
    header('Location: ' . $url);

    exit;
}

function auth_safe_local_return_url($target)
{
    if (
        !is_string($target)
        || $target === ''
        || strlen($target) > 2048
        || preg_match('/[\x00-\x20\x7f\\\\]/', $target)
    ) {
        return null;
    }

    $parts = parse_url($target);
    if (
        !is_array($parts)
        || !isset($parts['path'])
        || count(array_intersect(['scheme', 'host', 'user', 'pass'], array_keys($parts))) > 0
    ) {
        return null;
    }

    $appPath = parse_url(app_url(''), PHP_URL_PATH);
    $appPath = '/' . trim((string) $appPath, '/');
    $decodedPath = rawurldecode($parts['path']);
    if (
        $decodedPath === ''
        || $decodedPath[0] !== '/'
        || strpos($decodedPath, '//') !== false
        || preg_match('/(?:^|\/)\.{1,2}(?:\/|$)/', $decodedPath)
        || ($appPath !== '/' && $decodedPath !== $appPath && strpos($decodedPath, $appPath . '/') !== 0)
    ) {
        return null;
    }

    $relativePath = $appPath === '/' ? $decodedPath : substr($decodedPath, strlen($appPath));
    if (in_array($relativePath, [
        '/views/login.php',
        '/logout.php',
        '/views/reset_password.php',
        '/actions/login_action.php',
        '/actions/register_action.php',
        '/actions/request_password_reset_action.php',
        '/actions/complete_password_reset_action.php',
    ], true)) {
        return null;
    }

    if (isset($parts['fragment']) && preg_match('/\A[A-Za-z0-9_-]*\z/', $parts['fragment']) !== 1) {
        return null;
    }

    return $target;
}

function auth_current_request_url()
{
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $queryString = $_SERVER['QUERY_STRING'] ?? '';
    if (!is_string($scriptName) || !is_string($queryString) || strlen($queryString) > 1500) {
        return null;
    }

    $path = parse_url($scriptName, PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        return null;
    }

    $target = $path . ($queryString === '' ? '' : '?' . $queryString);
    return auth_safe_local_return_url($target);
}

/**
 * Called right after a successful sign-in. Each browser tab must be signed into
 * separately: the tab that signed in gets this key in its sessionStorage, and a
 * page opened in any other tab without it is sent to sign in again.
 */
function auth_start_tab_session()
{
    if (empty($_SESSION['tab_key']) || !is_string($_SESSION['tab_key'])) {
        $_SESSION['tab_key'] = bin2hex(random_bytes(16));
    }
    $_SESSION['tab_claim'] = true;
    $_SESSION['login_time'] = $_SESSION['login_time'] ?? time();
    $_SESSION['last_activity'] = time();
}

function auth_login_url($mode = 'login')
{
    $query = [];
    if ($mode === 'register') {
        $query['mode'] = 'register';
    }

    if (
        isset($_SESSION['auth_return_to'])
        && auth_safe_local_return_url($_SESSION['auth_return_to']) !== null
    ) {
        $query['continue'] = '1';
    } else {
        unset($_SESSION['auth_return_to']);
    }

    return app_url('views/login.php')
        . ($query === [] ? '' : '?' . http_build_query($query));
}

function auth_redirect_after_login($fallbackPath)
{
    $returnTo = $_SESSION['auth_return_to'] ?? null;
    unset($_SESSION['auth_return_to']);

    $safeReturnTo = auth_safe_local_return_url($returnTo);
    redirect($safeReturnTo ?? app_url($fallbackPath));
}


function is_logged_in()
{
    return isset($_SESSION['customer_id']);
}



function is_admin()
{
    return isset($_SESSION['user_role'], $_SESSION['email'])
        && (int) $_SESSION['user_role'] === 1
        && strtolower(trim((string) $_SESSION['email'])) === INRI_ADMIN_EMAIL;
}



function require_login($returnTo = null)
{
    if (!is_logged_in()) {
        if (is_string($returnTo)) {
            $safeReturnTo = auth_safe_local_return_url($returnTo);
            if ($safeReturnTo !== null) {
                $_SESSION['auth_return_to'] = $safeReturnTo;
            } else {
                unset($_SESSION['auth_return_to']);
            }
        } else {
            unset($_SESSION['auth_return_to']);
        }

        // Links from order emails carry the customer's email: fill it in on the sign-in form.
        if (isset($safeReturnTo) && $safeReturnTo !== null) {
            parse_str((string) parse_url($safeReturnTo, PHP_URL_QUERY), $returnQuery);
            if (
                isset($returnQuery['email'])
                && is_string($returnQuery['email'])
                && filter_var($returnQuery['email'], FILTER_VALIDATE_EMAIL)
            ) {
                $_SESSION['login_email'] = substr($returnQuery['email'], 0, 191);
            }
        }

        if (empty($_SESSION['auth_message'])) {
            $_SESSION['auth_message'] = 'Please sign in or create an account to continue.';
            $_SESSION['auth_message_type'] = 'error';
        }
        redirect(auth_login_url());
    }
}

function require_admin()
{
    if (!is_admin()) {
        $_SESSION['error'] = 'You do not have permission to access that page.';
        redirect(app_url('index.php'));
    }
}

?>