<?php
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/password_helpers.php';

function password_reset_token_hash($token)
{
    if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token)) {
        return null;
    }

    return hash('sha256', $token);
}

function password_reset_email_config()
{
    $baseUrl = getenv('APP_BASE_URL');
    $fromAddress = getenv('INRI_MAIL_FROM');
    if (!is_string($baseUrl) || trim($baseUrl) === '') {
        throw new RuntimeException('Set APP_BASE_URL before enabling password reset emails.');
    }
    if (
        !is_string($fromAddress)
        || filter_var(trim($fromAddress), FILTER_VALIDATE_EMAIL) === false
        || preg_match('/[\r\n]/', $fromAddress)
    ) {
        throw new RuntimeException('Set a valid INRI_MAIL_FROM address before enabling password reset emails.');
    }
    if (!function_exists('mail')) {
        throw new RuntimeException('The PHP mail function is not available.');
    }

    $baseUrl = trim($baseUrl);
    $urlParts = parse_url($baseUrl);
    if (
        filter_var($baseUrl, FILTER_VALIDATE_URL) === false
        || !is_array($urlParts)
        || !isset($urlParts['scheme'], $urlParts['host'])
        || count(array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($urlParts))) > 0
        || !in_array(strtolower($urlParts['scheme']), ['http', 'https'], true)
    ) {
        throw new RuntimeException('APP_BASE_URL must be a valid application URL without query parameters.');
    }
    $host = strtolower(trim($urlParts['host'], '[]'));
    if (
        strtolower($urlParts['scheme']) !== 'https'
        && !in_array($host, ['localhost', '127.0.0.1', '::1'], true)
    ) {
        throw new RuntimeException('Use HTTPS for password reset links.');
    }

    return [
        'base_url' => rtrim($baseUrl, '/'),
        'from_address' => trim($fromAddress),
    ];
}

function password_reset_send_email($recipient, $token, array $config)
{
    $resetUrl = $config['base_url']
        . '/views/reset_password.php?token='
        . rawurlencode($token);
    $subject = 'Reset your INRI password';
    $message = "We received a request to reset your INRI password.\r\n\r\n"
        . "Use this one-time link within 60 minutes:\r\n"
        . $resetUrl
        . "\r\n\r\nIf you did not request a reset, you can ignore this email.";
    $headers = [
        'From: INRI <' . $config['from_address'] . '>',
        'Content-Type: text/plain; charset=UTF-8',
    ];

    return mail($recipient, $subject, $message, implode("\r\n", $headers));
}
