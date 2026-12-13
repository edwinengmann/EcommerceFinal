<?php
require_once __DIR__ . '/../core/password_reset_helpers.php';

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

$token = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';
$tokenHash = password_reset_token_hash($token);
$showPasswordForm = $tokenHash !== null;
$authMessage = $_SESSION['auth_message'] ?? '';
$authMessageType = $_SESSION['auth_message_type'] ?? 'error';
unset($_SESSION['auth_message'], $_SESSION['auth_message_type']);
if ($token !== '' && !$showPasswordForm && $authMessage === '') {
    $authMessage = 'This reset link is invalid. Request a new one.';
    $authMessageType = 'error';
}

$pageTitle = 'Reset password — INRI';
$bodyClass = 'interior-page auth-page';
$homeUrl = app_url('index.php');
$loginUrl = auth_login_url();
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

$skipTabGuard = true;
include __DIR__ . '/layout/header.php';
?>

<main class="auth-main">
    <header class="auth-intro">
        <h1>RESET YOUR PASSWORD</h1>
        <p>SECURE ACCESS TO YOUR INRI ACCOUNT</p>
    </header>

    <section class="auth-card" aria-label="Reset your INRI password">
        <?php if ($authMessage !== ''): ?>
            <p class="auth-message auth-message--<?php echo $escape($authMessageType); ?>" role="status"><?php echo $escape($authMessage); ?></p>
        <?php endif; ?>

        <?php if ($showPasswordForm): ?>
            <p class="auth-reset-copy">Choose a new password for your account.</p>
            <form class="auth-form" method="post" action="<?php echo $escape(app_url('actions/complete_password_reset_action.php')); ?>" data-password-policy-form novalidate>
                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                <input type="hidden" name="token" value="<?php echo $escape($token); ?>">

                <div class="auth-field">
                    <label for="reset-password">NEW PASSWORD</label>
                    <div class="password-input">
                        <input id="reset-password" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="64" placeholder="Create a new password" aria-describedby="reset-password-requirements reset-password-strength reset-password-feedback" data-password-input required>
                        <button class="password-toggle" type="button" aria-label="Show password" aria-controls="reset-password">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12s3.3-6 9.5-6 9.5 6 9.5 6-3.3 6-9.5 6-9.5-6-9.5-6Z"></path><circle cx="12" cy="12" r="2.7"></circle></svg>
                        </button>
                    </div>
                    <ul class="auth-password-requirements" id="reset-password-requirements">
                        <li data-password-rule="length">Use 8–64 characters.</li>
                        <li data-password-rule="lowercase">Include a lowercase letter.</li>
                        <li data-password-rule="uppercase">Include an uppercase letter.</li>
                        <li data-password-rule="number">Include a number.</li>
                        <li data-password-rule="special">Include a special character, such as !, @, #, or $.</li>
                        <li data-password-rule="mixed">Do not use only letters or only numbers.</li>
                        <li data-password-rule="spaces">Do not use spaces.</li>
                        <li data-password-rule="characters">Use only English letters, numbers and keyboard symbols (no other languages or emoji).</li>
                    </ul>
                    <p class="auth-password-strength" id="reset-password-strength" data-password-strength data-strength="weak" aria-live="polite">Password strength: Weak</p>
                    <p class="auth-password-feedback" id="reset-password-feedback" data-password-feedback role="status" aria-live="polite"></p>
                </div>

                <div class="auth-field">
                    <label for="reset-confirm-password">CONFIRM NEW PASSWORD</label>
                    <div class="password-input">
                        <input id="reset-confirm-password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" maxlength="64" placeholder="Re-enter your new password" data-password-confirm required>
                        <button class="password-toggle" type="button" aria-label="Show password" aria-controls="reset-confirm-password">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12s3.3-6 9.5-6 9.5 6 9.5 6-3.3 6-9.5 6-9.5-6-9.5-6Z"></path><circle cx="12" cy="12" r="2.7"></circle></svg>
                        </button>
                    </div>
                    <p class="auth-password-feedback" data-password-confirm-feedback role="status" aria-live="polite"></p>
                </div>

                <button class="auth-submit" type="submit">UPDATE PASSWORD</button>
            </form>
        <?php else: ?>
            <p class="auth-reset-copy">Enter your account email. If it is registered, we will send a one-time reset link that expires in 60 minutes.</p>
            <form class="auth-form" method="post" action="<?php echo $escape(app_url('actions/request_password_reset_action.php')); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                <div class="auth-field">
                    <label for="reset-email">EMAIL</label>
                    <input id="reset-email" name="email" type="email" maxlength="191" autocomplete="email" placeholder="Enter your account email" required>
                </div>
                <button class="auth-submit" type="submit">SEND RESET LINK</button>
            </form>
        <?php endif; ?>

        <p class="auth-account-prompt"><a href="<?php echo $escape($loginUrl); ?>">RETURN TO SIGN IN</a></p>
        <a class="auth-back-link" href="<?php echo $escape($homeUrl); ?>">BACK TO HOME</a>
    </section>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
