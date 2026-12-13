<?php
/*
 * "Continue with Google" (OAuth 2.0 / OpenID Connect, authorization code flow).
 */
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/tracking_helpers.php';
if (is_file(__DIR__ . '/google_config.php')) {
    require_once __DIR__ . '/google_config.php';
}

function google_client_id()
{
    return paystack_setting('GOOGLE_CLIENT_ID');
}

function google_client_secret()
{
    return paystack_setting('GOOGLE_CLIENT_SECRET');
}

function google_auth_is_configured()
{
    return preg_match('/\A[0-9A-Za-z._-]+\.apps\.googleusercontent\.com\z/', google_client_id()) === 1
        && google_client_secret() !== '';
}

function google_redirect_uri()
{
    $configured = paystack_setting('GOOGLE_REDIRECT_URI');
    return $configured !== '' ? $configured : tracking_absolute_url('actions/google_callback_action.php');
}

/** Google refuses plain-http addresses and raw IP addresses (only localhost is allowed for testing). */
function google_redirect_uri_is_allowed($uri)
{
    $parts = parse_url((string) $uri);
    if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
        return false;
    }
    $host = strtolower($parts['host']);
    if ($host === 'localhost' || $host === '127.0.0.1') {
        return true;
    }
    return $parts['scheme'] === 'https' && filter_var($host, FILTER_VALIDATE_IP) === false && strpos($host, '.') !== false;
}

function google_auth_available()
{
    return google_auth_mode() !== 'off';
}

function google_authorization_url($state, $nonce)
{
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => google_client_id(),
        'redirect_uri' => google_redirect_uri(),
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'nonce' => $nonce,
        'prompt' => 'select_account',
    ], '', '&', PHP_QUERY_RFC3986);
}

/** POSTs a form to Google and returns [HTTP status, decoded JSON]. */
function google_post($url, array $fields)
{
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Google could not be reached.');
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields, '', '&'),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    if ($body === false) {
        throw new RuntimeException('Google could not be reached: ' . $curlError);
    }
    $data = json_decode((string) $body, true);
    return [$status, is_array($data) ? $data : []];
}

/**
 * Swaps the one-time code for the signed-in Google user's details.
 * The ID token comes straight from Google over HTTPS (with our secret), so its
 * contents can be trusted after checking who it was issued for and when.
 */
function google_fetch_user($code, $expectedNonce)
{
    list($status, $data) = google_post('https://oauth2.googleapis.com/token', [
        'code' => $code,
        'client_id' => google_client_id(),
        'client_secret' => google_client_secret(),
        'redirect_uri' => google_redirect_uri(),
        'grant_type' => 'authorization_code',
    ]);
    if ($status !== 200 || empty($data['id_token']) || !is_string($data['id_token'])) {
        throw new RuntimeException('Google did not accept the sign-in (HTTP ' . $status . ').');
    }
    return google_parse_id_token($data['id_token'], $expectedNonce);
}

/*
 * Device sign-in (for addresses Google will not redirect to, such as http:// or
 * an IP address): the customer types a short code at google.com/device and this
 * site checks with Google every few seconds until they have approved it.
 * Needs an OAuth client of type "TVs and Limited Input devices".
 */
function google_device_start()
{
    list($status, $data) = google_post('https://oauth2.googleapis.com/device/code', [
        'client_id' => google_client_id(),
        'scope' => 'openid email profile',
    ]);
    if (
        $status !== 200
        || empty($data['device_code']) || !is_string($data['device_code'])
        || empty($data['user_code']) || !is_string($data['user_code'])
    ) {
        $reason = isset($data['error']) && is_string($data['error']) ? $data['error'] : 'HTTP ' . $status;
        throw new RuntimeException('Google would not start device sign-in (' . $reason . ').');
    }
    $verificationUrl = isset($data['verification_url']) && is_string($data['verification_url'])
        ? $data['verification_url']
        : 'https://www.google.com/device';
    if (strpos($verificationUrl, 'https://') !== 0) {
        $verificationUrl = 'https://www.google.com/device';
    }
    return [
        'device_code' => $data['device_code'],
        'user_code' => preg_replace('/[^A-Z0-9-]/', '', strtoupper($data['user_code'])),
        'verification_url' => $verificationUrl,
        'interval' => max(5, (int) ($data['interval'] ?? 5)),
        'expires_at' => time() + max(60, min(1800, (int) ($data['expires_in'] ?? 900))),
    ];
}

/** Asks Google whether the customer has approved yet. Returns ['status' => pending|slow_down|denied|expired|done, 'user' => ...]. */
function google_device_poll($deviceCode)
{
    list($status, $data) = google_post('https://oauth2.googleapis.com/token', [
        'client_id' => google_client_id(),
        'client_secret' => google_client_secret(),
        'device_code' => $deviceCode,
        'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
    ]);
    if ($status === 200 && !empty($data['id_token']) && is_string($data['id_token'])) {
        return ['status' => 'done', 'user' => google_parse_id_token($data['id_token'], null)];
    }
    $error = isset($data['error']) && is_string($data['error']) ? $data['error'] : '';
    if ($error === 'authorization_pending') {
        return ['status' => 'pending'];
    }
    if ($error === 'slow_down') {
        return ['status' => 'slow_down'];
    }
    if ($error === 'access_denied') {
        return ['status' => 'denied'];
    }
    if ($error === 'expired_token') {
        return ['status' => 'expired'];
    }
    throw new RuntimeException('Google device sign-in failed (' . ($error !== '' ? $error : 'HTTP ' . $status) . ').');
}

/** 'redirect' (normal Google page), 'device' (code at google.com/device) or 'off' (no keys yet). */
function google_auth_mode()
{
    if (!google_auth_is_configured()) {
        return 'off';
    }
    return google_redirect_uri_is_allowed(google_redirect_uri()) ? 'redirect' : 'device';
}

/**
 * Signs in (or creates) the customer for a checked Google account.
 * Returns ['ok' => true, 'redirect' => url] or ['ok' => false, 'message' => text].
 */
function google_complete_sign_in(array $googleUser)
{
    require_once __DIR__ . '/cart_helpers.php';
    $email = $googleUser['email'];
    if (!$googleUser['email_verified'] || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 191) {
        return ['ok' => false, 'message' => 'Your Google account does not have a confirmed email address. Please sign in with your email and password.'];
    }
    if ($email === INRI_ADMIN_EMAIL) {
        // The admin account only signs in with its password.
        return ['ok' => false, 'message' => 'Sign in to this account with its email and password.'];
    }

    $connection = (new Database())->getConnection();
    $statement = $connection->prepare(
        'SELECT c.customer_id, c.first_name, c.last_name, c.email, c.phone,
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
    $statement->bind_result($customerId, $firstName, $lastName, $customerEmail, $phone, $profileImage);
    $found = $statement->fetch();
    $statement->close();

    if (!$found) {
        // New customer. The password is random, so password sign-in only works
        // after they choose one with "Forgot password".
        $firstName = $googleUser['first_name'] !== '' ? $googleUser['first_name'] : 'Customer';
        $lastName = $googleUser['last_name'] !== '' ? $googleUser['last_name'] : '-';
        $passwordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $insert = $connection->prepare(
            "INSERT INTO inri_customer (first_name, last_name, email, password, role) VALUES (?, ?, ?, ?, 'customer')"
        );
        $insert->bind_param('ssss', $firstName, $lastName, $email, $passwordHash);
        $insert->execute();
        $customerId = (int) $insert->insert_id;
        $insert->close();
        $customerEmail = $email;
        $phone = null;
        $profileImage = null;
    }

    $returnTo = auth_safe_local_return_url($_SESSION['auth_return_to'] ?? null);
    unset($_SESSION['auth_return_to']);
    session_regenerate_id(true);
    $_SESSION['customer_id'] = (int) $customerId;
    $_SESSION['user_role'] = 0;
    $_SESSION['first_name'] = $firstName;
    $_SESSION['last_name'] = $lastName;
    $_SESSION['email'] = $customerEmail;
    $_SESSION['phone'] = $phone;
    $_SESSION['profile_image'] = $profileImage;
    try {
        cart_migrate_guest_items($connection);
    } catch (mysqli_sql_exception $cartException) {
        error_log('INRI guest cart migration after Google sign-in failed: ' . $cartException->getMessage());
    }
    $connection->close();

    unset($_SESSION['login_time']);
    auth_start_tab_session();
    return ['ok' => true, 'redirect' => $returnTo ?? app_url('views/all_products.php')];
}

/** Reads and checks the ID token Google returned from the token endpoint. */
function google_parse_id_token($idToken, $expectedNonce)
{
    $segments = explode('.', (string) $idToken);
    if (count($segments) !== 3) {
        throw new RuntimeException('Google sent an unreadable sign-in token.');
    }
    $payloadJson = base64_decode(strtr($segments[1], '-_', '+/'), true);
    $claims = $payloadJson === false ? null : json_decode($payloadJson, true);
    if (!is_array($claims)) {
        throw new RuntimeException('Google sent an unreadable sign-in token.');
    }

    $now = time();
    if (
        !in_array($claims['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true)
        || ($claims['aud'] ?? '') !== google_client_id()
        || !isset($claims['exp']) || (int) $claims['exp'] < $now - 60
        || ($expectedNonce !== null && (!isset($claims['nonce']) || !is_string($claims['nonce']) || !hash_equals($expectedNonce, $claims['nonce'])))
        || empty($claims['sub']) || !is_string($claims['sub'])
    ) {
        throw new RuntimeException('The Google sign-in token did not pass the checks.');
    }

    $email = isset($claims['email']) && is_string($claims['email']) ? strtolower(trim($claims['email'])) : '';
    $verified = ($claims['email_verified'] ?? false) === true || ($claims['email_verified'] ?? '') === 'true';
    return [
        'sub' => $claims['sub'],
        'email' => $email,
        'email_verified' => $verified,
        'first_name' => google_clean_name($claims['given_name'] ?? ''),
        'last_name' => google_clean_name($claims['family_name'] ?? ''),
    ];
}

/** Keeps a Google name to letters, spaces, apostrophes, dots and hyphens. */
function google_clean_name($name)
{
    $name = is_string($name) ? $name : '';
    $name = trim((string) preg_replace('/[^\p{L}\p{M} \'’.-]+/u', '', $name));
    $name = (string) preg_replace('/\s+/u', ' ', $name);
    $name = ltrim($name, " '’.-");
    return mb_substr($name, 0, 100);
}
