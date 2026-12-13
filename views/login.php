<?php
require_once __DIR__ . '/../core/core.php';
require_once __DIR__ . '/../core/google_auth_helpers.php';

$authMode = isset($_GET['mode']) && $_GET['mode'] === 'register' ? 'register' : 'login';
if (
    !isset($_GET['continue'])
    || $_GET['continue'] !== '1'
    || !isset($_SESSION['auth_return_to'])
    || auth_safe_local_return_url($_SESSION['auth_return_to']) === null
) {
    unset($_SESSION['auth_return_to']);
}
$skipTabGuard = true;
if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

$authMessage = $_SESSION['auth_message'] ?? '';
$authMessageType = $_SESSION['auth_message_type'] ?? 'error';
unset($_SESSION['auth_message'], $_SESSION['auth_message_type'], $_SESSION['auth_email']);

// Values and per-field errors from the last attempt, so customers only fix what was wrong.
$registerForm = isset($_SESSION['register_form']) && is_array($_SESSION['register_form']) ? $_SESSION['register_form'] : [];
$registerValues = is_array($registerForm['values'] ?? null) ? $registerForm['values'] : [];
$registerErrors = is_array($registerForm['errors'] ?? null) ? $registerForm['errors'] : [];
$loginEmail = isset($_SESSION['login_email']) && is_string($_SESSION['login_email']) ? $_SESSION['login_email'] : '';
unset($_SESSION['register_form'], $_SESSION['login_email']);
$e = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$fieldValue = static function ($name) use ($registerValues, $e) {
    return $e($registerValues[$name] ?? '');
};
$fieldInvalid = static function ($name) use ($registerErrors) {
    return isset($registerErrors[$name]) ? ' aria-invalid="true" aria-describedby="error-' . $name . '"' : '';
};
$fieldError = static function ($name) use ($registerErrors, $e) {
    return '<p class="auth-field-error" id="error-' . $name . '" data-field-error="' . $name . '"'
        . (isset($registerErrors[$name]) ? '' : ' hidden') . '>'
        . $e($registerErrors[$name] ?? '') . '</p>';
};
$firstInvalidField = array_key_first($registerErrors);

$pageTitle = ($authMode === 'register' ? 'Create account' : 'Sign in') . ' — INRI';
$bodyClass = 'interior-page auth-page';
$homeUrl = app_url('index.php');
$loginUrl = auth_login_url();
$registerUrl = auth_login_url('register');

include __DIR__ . '/layout/header.php';
?>

<main class="auth-main">
    <header class="auth-intro">
        <h1>WELCOME TO INRI</h1>
        <p>SIGN IN TO YOUR ACCOUNT OR CREATE A NEW ONE</p>
    </header>

    <section class="auth-card" aria-label="<?php echo $authMode === 'register' ? 'Create an INRI account' : 'Sign in to INRI'; ?>">
        <nav class="auth-tabs" aria-label="Account options">
            <a class="<?php echo $authMode === 'login' ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $authMode === 'login' ? 'aria-current="page"' : ''; ?>>SIGN IN</a>
            <a class="<?php echo $authMode === 'register' ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars($registerUrl, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $authMode === 'register' ? 'aria-current="page"' : ''; ?>>SIGN UP</a>
        </nav>

        <?php if ($authMessage !== ''): ?>
            <p class="auth-message auth-message--<?php echo htmlspecialchars($authMessageType, ENT_QUOTES, 'UTF-8'); ?>" role="status">
                <?php echo htmlspecialchars($authMessage, ENT_QUOTES, 'UTF-8'); ?>
            </p>
        <?php endif; ?>

        <?php if ($authMode === 'register'): ?>
            <form class="auth-form" method="post" action="<?php echo htmlspecialchars(app_url('actions/register_action.php'), ENT_QUOTES, 'UTF-8'); ?>" data-password-policy-form data-inline-validate novalidate>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['auth_csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">

                <div class="auth-name-fields">
                    <div class="auth-field">
                        <label for="first-name">FIRST NAME</label>
                        <input id="first-name" name="first_name" type="text" autocomplete="given-name" maxlength="100" placeholder="Enter your first name" value="<?php echo $fieldValue('first_name'); ?>" required data-error-required="Enter your first name."<?php echo $fieldInvalid('first_name'); ?><?php echo $firstInvalidField === 'first_name' ? ' autofocus' : ''; ?>>
                        <?php echo $fieldError('first_name'); ?>
                    </div>
                    <div class="auth-field">
                        <label for="last-name">LAST NAME</label>
                        <input id="last-name" name="last_name" type="text" autocomplete="family-name" maxlength="100" placeholder="Enter your last name" value="<?php echo $fieldValue('last_name'); ?>" required data-error-required="Enter your last name."<?php echo $fieldInvalid('last_name'); ?><?php echo $firstInvalidField === 'last_name' ? ' autofocus' : ''; ?>>
                        <?php echo $fieldError('last_name'); ?>
                    </div>
                </div>

                <div class="auth-field">
                    <label for="register-email">EMAIL</label>
                    <input id="register-email" name="email" type="email" autocomplete="email" maxlength="191" placeholder="Enter your email" value="<?php echo $fieldValue('email'); ?>" required data-error-required="Enter your email address." data-error-format="Enter a valid email address, like name@example.com."<?php echo $fieldInvalid('email'); ?><?php echo $firstInvalidField === 'email' ? ' autofocus' : ''; ?>>
                    <?php echo $fieldError('email'); ?>
                </div>

                <div class="auth-field">
                    <label for="register-phone">PHONE NUMBER <span class="auth-label-optional">OPTIONAL</span></label>
                    <input id="register-phone" name="phone" type="tel" autocomplete="tel" maxlength="30" placeholder="+233 24 123 4567" value="<?php echo $fieldValue('phone'); ?>" data-validate="phone" data-error-format="Enter a valid phone number using digits, spaces, + or -, e.g. +233 24 123 4567."<?php echo $fieldInvalid('phone'); ?><?php echo $firstInvalidField === 'phone' ? ' autofocus' : ''; ?>>
                    <?php echo $fieldError('phone'); ?>
                </div>

                <div class="auth-field">
                    <label for="register-password">PASSWORD</label>
                    <div class="password-input">
                        <input id="register-password" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="64" placeholder="Create a password" aria-describedby="register-password-requirements register-password-strength register-password-feedback" data-password-input required>
                        <button class="password-toggle" type="button" aria-label="Show password" aria-controls="register-password">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12s3.3-6 9.5-6 9.5 6 9.5 6-3.3 6-9.5 6-9.5-6-9.5-6Z"></path><circle cx="12" cy="12" r="2.7"></circle></svg>
                        </button>
                    </div>
                    <ul class="auth-password-requirements" id="register-password-requirements">
                        <li data-password-rule="length">Use 8–64 characters.</li>
                        <li data-password-rule="lowercase">Include a lowercase letter.</li>
                        <li data-password-rule="uppercase">Include an uppercase letter.</li>
                        <li data-password-rule="number">Include a number.</li>
                        <li data-password-rule="special">Include a special character, such as !, @, #, or $.</li>
                        <li data-password-rule="mixed">Do not use only letters or only numbers.</li>
                        <li data-password-rule="spaces">Do not use spaces.</li>
                        <li data-password-rule="characters">Use only English letters, numbers and keyboard symbols (no other languages or emoji).</li>
                    </ul>
                    <p class="auth-password-strength" id="register-password-strength" data-password-strength data-strength="weak" aria-live="polite">Password strength: Weak</p>
                    <p class="auth-password-feedback" id="register-password-feedback" data-password-feedback role="status" aria-live="polite"></p>
                    <?php if (isset($registerErrors['password'])): ?>
                        <p class="auth-field-error"><?php echo $e($registerErrors['password']); ?></p>
                    <?php endif; ?>
                </div>

                <div class="auth-field">
                    <label for="register-confirm-password">CONFIRM PASSWORD</label>
                    <div class="password-input">
                        <input id="register-confirm-password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" maxlength="64" placeholder="Re-enter your password" data-password-confirm required>
                        <button class="password-toggle" type="button" aria-label="Show password" aria-controls="register-confirm-password">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12s3.3-6 9.5-6 9.5 6 9.5 6-3.3 6-9.5 6-9.5-6-9.5-6Z"></path><circle cx="12" cy="12" r="2.7"></circle></svg>
                        </button>
                    </div>
                    <p class="auth-password-feedback" data-password-confirm-feedback role="status" aria-live="polite"></p>
                    <?php if (isset($registerErrors['confirm_password'])): ?>
                        <p class="auth-field-error"><?php echo $e($registerErrors['confirm_password']); ?></p>
                    <?php endif; ?>
                </div>
                <?php if (count($registerValues) > 0): ?>
                    <p class="auth-field-note">For your security, please re-enter your password.</p>
                <?php endif; ?>

                <button class="auth-submit" type="submit">CREATE ACCOUNT</button>
            </form>

            <p class="auth-account-prompt">ALREADY HAVE AN ACCOUNT? <a href="<?php echo htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8'); ?>">Sign in</a></p>
        <?php else: ?>
            <form class="auth-form" method="post" action="<?php echo htmlspecialchars(app_url('actions/login_action.php'), ENT_QUOTES, 'UTF-8'); ?>" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['auth_csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">

                <div class="auth-field">
                    <label for="login-email">EMAIL</label>
                    <input id="login-email" name="email" type="email" autocomplete="email" maxlength="191" placeholder="Enter your email" value="<?php echo $e($loginEmail); ?>" required>
                </div>

                <div class="auth-field">
                    <label for="login-password">PASSWORD</label>
                    <div class="password-input">
                        <input id="login-password" name="password" type="password" autocomplete="current-password" maxlength="255" placeholder="Enter your password" required<?php echo $loginEmail !== '' ? ' autofocus' : ''; ?>>
                        <button class="password-toggle" type="button" aria-label="Show password" aria-controls="login-password">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12s3.3-6 9.5-6 9.5 6 9.5 6-3.3 6-9.5 6-9.5-6-9.5-6Z"></path><circle cx="12" cy="12" r="2.7"></circle></svg>
                        </button>
                    </div>
                    <a class="forgot-password" href="<?php echo htmlspecialchars(app_url('views/reset_password.php'), ENT_QUOTES, 'UTF-8'); ?>">FORGOT PASSWORD?</a>
                </div>

                <button class="auth-submit" type="submit">SIGN IN</button>
            </form>

            <div class="auth-divider"><span>OR CONTINUE WITH</span></div>
            <a class="google-sign-in" href="<?php echo htmlspecialchars(app_url('actions/google_login_action.php'), ENT_QUOTES, 'UTF-8'); ?>">
                <svg class="google-mark-svg" viewBox="0 0 48 48" width="20" height="20" aria-hidden="true" focusable="false"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>
                <span>CONTINUE WITH GOOGLE</span>
            </a>
            <p class="auth-account-prompt">DON'T HAVE AN ACCOUNT? <a href="<?php echo htmlspecialchars($registerUrl, ENT_QUOTES, 'UTF-8'); ?>">Create account</a></p>
        <?php endif; ?>

        <a class="auth-back-link" href="<?php echo htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8'); ?>">← BACK TO HOME</a>
    </section>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>