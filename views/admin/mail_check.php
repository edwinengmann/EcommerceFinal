<?php
/*
 * Temporary admin-only email check. Shows which email settings the live server
 * is really using and the exact error when a test email fails.
 * Delete this file from the server once email works.
 */
require_once __DIR__ . '/../../core/core.php';
require_admin();

$configFile = __DIR__ . '/../../core/mail_config.php';
$opcacheCleared = false;
if (function_exists('opcache_invalidate') && is_file($configFile)) {
    // Make sure PHP is not still running an older cached copy of the settings.
    $opcacheCleared = @opcache_invalidate($configFile, true);
}
require_once __DIR__ . '/../../core/mail_helpers.php';

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}
$e = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

$host = inri_mail_setting('INRI_SMTP_HOST');
$port = inri_mail_setting('INRI_SMTP_PORT');
$password = str_replace(' ', '', inri_mail_setting('INRI_SMTP_PASSWORD'));
$overrides = [];
foreach (['INRI_MAIL_FROM', 'INRI_SMTP_HOST', 'INRI_SMTP_PORT', 'INRI_SMTP_USERNAME', 'INRI_SMTP_PASSWORD'] as $name) {
    $env = getenv($name);
    if (is_string($env) && trim($env) !== '') {
        $overrides[] = $name;
    }
}

$connections = [];
foreach ([['ssl', 'smtp.gmail.com', 465], ['tcp', 'smtp.gmail.com', 587]] as $target) {
    $started = microtime(true);
    $socket = @stream_socket_client($target[0] . '://' . $target[1] . ':' . $target[2], $errorNumber, $errorText, 8);
    $result = $socket ? 'OK, connected' : 'BLOCKED / failed: ' . ($errorText ?: 'no response');
    if ($socket) {
        $greeting = trim((string) fgets($socket, 515));
        $result .= ' (' . substr($greeting, 0, 60) . ')';
        fclose($socket);
    }
    $connections[] = [$target[1] . ':' . $target[2], $result, round(microtime(true) - $started, 1)];
}

$sendResult = null;
$sendLog = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    $to = isset($_POST['to']) && is_string($_POST['to']) ? trim($_POST['to']) : '';
    if (!hash_equals($_SESSION['auth_csrf_token'], $token)) {
        $sendResult = 'Security check failed. Reload the page and try again.';
    } elseif (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        $sendResult = 'Enter a valid email address.';
    } else {
        $logFile = tempnam(sys_get_temp_dir(), 'inrimail');
        $oldLog = ini_get('error_log');
        $oldLogging = ini_get('log_errors');
        ini_set('log_errors', '1');
        ini_set('error_log', $logFile);
        $sent = inri_send_mail(
            $to,
            'INRI live server test email',
            '<p>This test was sent by the live INRI website. If you can read this, live email works.</p>',
            'This test was sent by the live INRI website. If you can read this, live email works.'
        );
        ini_set('error_log', (string) $oldLog);
        ini_set('log_errors', (string) $oldLogging);
        $sendLog = trim((string) @file_get_contents($logFile));
        @unlink($logFile);
        $sendResult = $sent ? 'SENT: the mail server accepted the email.' : 'FAILED: the email was not sent.';
    }
}

$pageTitle = 'Email check — INRI';
$bodyClass = 'interior-page admin-page';
include __DIR__ . '/../layout/header.php';
?>
<main class="admin-shell" style="max-width:820px;margin:0 auto;padding:40px 20px;">
    <h1>EMAIL CHECK</h1>
    <p>Temporary page. Delete <code>views/admin/mail_check.php</code> from the server when email works.</p>

    <h2>1. Settings the live server is using</h2>
    <table class="admin-table" style="width:100%;font-size:14px;">
        <tr><td>mail_config.php on server</td><td><?php echo is_file($configFile) ? 'found, last changed ' . $e(date('Y-m-d H:i', filemtime($configFile))) : '<strong>NOT FOUND</strong>'; ?></td></tr>
        <tr><td>Sender</td><td><?php echo $e(inri_mail_setting('INRI_MAIL_FROM') ?: '(empty)'); ?></td></tr>
        <tr><td>SMTP server</td><td><?php echo $e(($host ?: '(empty)') . ':' . $port); ?></td></tr>
        <tr><td>SMTP login</td><td><?php echo $e(inri_mail_setting('INRI_SMTP_USERNAME') ?: '(empty)'); ?></td></tr>
        <tr><td>Password</td><td><?php echo $password === '' ? 'not set' : 'set (' . strlen($password) . ' characters)'; ?></td></tr>
        <tr><td>Server overrides</td><td><?php echo $overrides ? $e(implode(', ', $overrides)) . ' (these replace mail_config.php)' : 'none'; ?></td></tr>
        <tr><td>Cached copy cleared</td><td><?php echo $opcacheCleared ? 'yes' : 'not needed / not available'; ?></td></tr>
        <tr><td>PHP OpenSSL</td><td><?php echo extension_loaded('openssl') ? 'available' : '<strong>MISSING</strong>'; ?></td></tr>
    </table>

    <h2>2. Can the server reach Gmail?</h2>
    <table class="admin-table" style="width:100%;font-size:14px;">
        <?php foreach ($connections as $row): ?>
            <tr><td><?php echo $e($row[0]); ?></td><td><?php echo $e($row[1]); ?></td><td><?php echo $e($row[2]); ?>s</td></tr>
        <?php endforeach; ?>
    </table>

    <h2>3. Send a test email</h2>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo $e($_SESSION['auth_csrf_token']); ?>">
        <input type="email" name="to" required placeholder="an address you can open" value="<?php echo $e($_POST['to'] ?? ''); ?>" style="padding:10px;width:280px;">
        <button class="admin-button" type="submit">SEND TEST</button>
    </form>
    <?php if ($sendResult !== null): ?>
        <p><strong><?php echo $e($sendResult); ?></strong></p>
        <?php if ($sendLog !== ''): ?>
            <pre style="white-space:pre-wrap;background:#f7f6f4;padding:12px;font-size:12px;"><?php echo $e($sendLog); ?></pre>
        <?php endif; ?>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/../layout/footer.php'; ?>
