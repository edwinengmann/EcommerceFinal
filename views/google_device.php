<?php
require_once __DIR__ . '/../core/google_auth_helpers.php';

$device = isset($_SESSION['google_device']) && is_array($_SESSION['google_device']) ? $_SESSION['google_device'] : null;
if ($device === null || time() > (int) $device['expires_at']) {
    unset($_SESSION['google_device']);
    redirect(app_url('views/login.php'));
}
if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}
$pageTitle = 'Continue with Google — INRI';
$bodyClass = 'interior-page auth-page';
$skipTabGuard = true;
$e = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
include __DIR__ . '/layout/header.php';
?>
<main class="google-device-main">
    <section class="google-device-card"
        data-google-device
        data-poll-url="<?php echo $e(app_url('actions/google_device_poll_action.php')); ?>"
        data-csrf="<?php echo $e($_SESSION['auth_csrf_token']); ?>"
        data-interval="<?php echo (int) $device['interval']; ?>"
        data-expires-in="<?php echo max(0, (int) $device['expires_at'] - time()); ?>">
        <p class="eyebrow">SIGN IN WITH GOOGLE</p>
        <h1>ENTER THIS CODE AT GOOGLE</h1>
        <ol class="google-device-steps">
            <li>Open <a href="<?php echo $e($device['verification_url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo $e(preg_replace('~\Ahttps://(www\.)?~', '', $device['verification_url'])); ?></a> (on this device or your phone).</li>
            <li>Type this code:</li>
        </ol>
        <div class="google-device-code">
            <strong data-google-device-code><?php echo $e($device['user_code']); ?></strong>
            <button class="google-device-copy" type="button" data-google-device-copy>COPY</button>
        </div>
        <ol class="google-device-steps" start="3">
            <li>Choose your Google account and press <strong>Continue</strong> / <strong>Allow</strong>.</li>
        </ol>
        <a class="cart-checkout-button google-device-open" href="<?php echo $e($device['verification_url']); ?>" target="_blank" rel="noopener noreferrer">OPEN GOOGLE</a>
        <p class="google-device-status" data-google-device-status role="status" aria-live="polite">Waiting for you to approve on Google… this page signs you in automatically.</p>
        <a class="auth-back-link" href="<?php echo $e(app_url('views/login.php')); ?>">← USE EMAIL AND PASSWORD INSTEAD</a>
    </section>
</main>
<?php include __DIR__ . '/layout/footer.php'; ?>
