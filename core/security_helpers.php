<?php
/**
 * Site-wide protection against outsiders.
 *
 * 1. Browser safety headers on every page (no framing by other sites,
 *    no file-type guessing, no leaking full addresses to other sites).
 * 2. Attempt limits kept in the database per visitor address, so bots
 *    cannot dodge them by dropping their cookie (sign-in guessing,
 *    mass sign-ups, newsletter email spam, gift card code guessing).
 */

// On the live server, PHP problems go to the server log, never onto the page
// (they can show file paths and settings to outsiders). Localhost still shows them.
$inriHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
if (PHP_SAPI !== 'cli' && !preg_match('/\A(localhost|127\.0\.0\.1|\[::1\])(:\d+)?\z/', $inriHost)) {
    @ini_set('display_errors', '0');
    @ini_set('log_errors', '1');
}
unset($inriHost);

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(self)');
    header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
    header_remove('X-Powered-By');
}

/** The visitor's address as the web server sees it (not a header they could fake). */
function security_client_ip()
{
    $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'unknown';
}

/** Addresses and emails are stored only as one-way hashes. */
function security_limit_key($value)
{
    return hash('sha256', strtolower(trim((string) $value)));
}

function security_limits_connection($connection = null)
{
    static $ready = null;
    if (!$connection instanceof mysqli) {
        $connection = (new Database())->getConnection();
    }
    if ($ready === null) {
        $connection->query(
            "CREATE TABLE IF NOT EXISTS inri_rate_limits (
                hit_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                bucket VARCHAR(40) NOT NULL,
                key_hash CHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_inri_rate_limits_lookup (bucket, key_hash, created_at),
                INDEX idx_inri_rate_limits_age (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        // Now and then, forget anything older than a day.
        if (random_int(1, 50) === 1) {
            $connection->query('DELETE FROM inri_rate_limits WHERE created_at < (NOW() - INTERVAL 1 DAY)');
        }
        $ready = true;
    }
    return $connection;
}

/**
 * How many times $key was recorded in $bucket during the last $seconds.
 * If the database cannot be reached the limit is skipped (returns 0), so a
 * database hiccup never locks real customers out.
 */
function security_limit_count($bucket, $key, $seconds, $connection = null)
{
    try {
        $connection = security_limits_connection($connection);
        $hash = security_limit_key($key);
        $seconds = max(1, (int) $seconds);
        $statement = $connection->prepare(
            'SELECT COUNT(*) FROM inri_rate_limits
            WHERE bucket = ? AND key_hash = ? AND created_at >= (NOW() - INTERVAL ? SECOND)'
        );
        $statement->bind_param('ssi', $bucket, $hash, $seconds);
        $statement->execute();
        $statement->bind_result($count);
        $statement->fetch();
        $statement->close();
        return (int) $count;
    } catch (Throwable $exception) {
        error_log('INRI rate limit check skipped: ' . $exception->getMessage());
        return 0;
    }
}

function security_limit_hit($bucket, $key, $connection = null)
{
    try {
        $connection = security_limits_connection($connection);
        $hash = security_limit_key($key);
        $statement = $connection->prepare('INSERT INTO inri_rate_limits (bucket, key_hash, created_at) VALUES (?, ?, NOW())');
        $statement->bind_param('ss', $bucket, $hash);
        $statement->execute();
        $statement->close();
    } catch (Throwable $exception) {
        error_log('INRI rate limit record skipped: ' . $exception->getMessage());
    }
}

function security_limit_clear($bucket, $key, $connection = null)
{
    try {
        $connection = security_limits_connection($connection);
        $hash = security_limit_key($key);
        $statement = $connection->prepare('DELETE FROM inri_rate_limits WHERE bucket = ? AND key_hash = ?');
        $statement->bind_param('ss', $bucket, $hash);
        $statement->execute();
        $statement->close();
    } catch (Throwable $exception) {
        error_log('INRI rate limit clear skipped: ' . $exception->getMessage());
    }
}

/** True when $key has used up $max tries in $bucket within $seconds. */
function security_limit_reached($bucket, $key, $max, $seconds, $connection = null)
{
    return security_limit_count($bucket, $key, $seconds, $connection) >= (int) $max;
}
