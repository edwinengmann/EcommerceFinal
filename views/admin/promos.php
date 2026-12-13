<?php
require_once __DIR__ . '/../../core/core.php';
require_admin();

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

$pageTitle = 'Promo codes — INRI Admin';
$bodyClass = 'interior-page admin-page';
$adminSection = 'promos';
$promoCodes = [];
$loadError = false;

try {
    $connection = (new Database())->getConnection();
    $result = $connection->query(
        'SELECT promo_id, code, discount_type, discount_value, is_active
        FROM inri_promo_codes
        ORDER BY created_at DESC, promo_id DESC'
    );
    while ($promo = $result->fetch_assoc()) {
        $promoCodes[] = $promo;
    }
    $result->free();
} catch (mysqli_sql_exception $exception) {
    error_log('INRI promo code list failed: ' . $exception->getMessage());
    http_response_code(503);
    $loadError = true;
}

$adminMessage = $_SESSION['admin_message'] ?? '';
$adminMessageType = $_SESSION['admin_message_type'] ?? 'error';
unset($_SESSION['admin_message'], $_SESSION['admin_message_type']);
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

include __DIR__ . '/../layout/header.php';
?>

<main class="admin-main">
    <header class="admin-heading">
        <p class="eyebrow">INRI / ADMINISTRATION</p>
        <h1>PROMO CODES</h1>
        <p>Create fixed-amount or percentage discounts and control when customers can use them.</p>
    </header>

    <?php include __DIR__ . '/admin_navigation.php'; ?>

    <?php if ($adminMessage !== ''): ?>
        <p class="admin-message admin-message--<?php echo $escape($adminMessageType); ?>" role="status"><?php echo $escape($adminMessage); ?></p>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="admin-message admin-message--error" role="alert">Promo codes could not be loaded. Check the database connection.</div>
    <?php else: ?>
        <section class="admin-panel">
            <h2>CREATE A PROMO CODE</h2>
            <form class="admin-form admin-form-grid" method="post" action="<?php echo $escape(app_url('actions/save_promo_action.php')); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                <label class="admin-field">
                    <span>PROMO CODE</span>
                    <input name="code" type="text" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_\-]*" autocomplete="off" required>
                </label>
                <label class="admin-field">
                    <span>DISCOUNT TYPE</span>
                    <select name="discount_type" required>
                        <option value="percentage">Percentage (%)</option>
                        <option value="fixed">Fixed amount (GHS)</option>
                    </select>
                </label>
                <label class="admin-field">
                    <span>DISCOUNT VALUE</span>
                    <input name="discount_value" type="number" min="0.01" max="99999999.99" step="0.01" required>
                </label>
                <label class="admin-field">
                    <span>STATUS</span>
                    <select name="status" required>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </label>
                <button class="admin-button admin-field--wide" type="submit">CREATE PROMO CODE</button>
            </form>
        </section>

        <section class="admin-section">
            <div class="admin-section-heading">
                <h2>EXISTING PROMO CODES <span>(<?php echo count($promoCodes); ?>)</span></h2>
            </div>
            <?php if (count($promoCodes) === 0): ?>
                <p class="admin-empty">No promo codes have been created yet.</p>
            <?php else: ?>
                <div class="promo-admin-list">
                    <?php foreach ($promoCodes as $promo): ?>
                        <details class="admin-panel promo-admin-card">
                            <summary>
                                <strong><?php echo $escape($promo['code']); ?></strong>
                                <span>
                                    <?php if ($promo['discount_type'] === 'percentage'): ?>
                                        <?php echo number_format((float) $promo['discount_value'], 2); ?>% off
                                    <?php else: ?>
                                        GHS <?php echo number_format((float) $promo['discount_value'], 2); ?> off
                                    <?php endif; ?>
                                </span>
                                <span class="promo-status <?php echo (int) $promo['is_active'] === 1 ? 'is-active' : ''; ?>">
                                    <?php echo (int) $promo['is_active'] === 1 ? 'ACTIVE' : 'INACTIVE'; ?>
                                </span>
                                <span class="product-admin-edit-hint">EDIT CODE</span>
                            </summary>
                            <form class="admin-form admin-form-grid promo-edit-form" method="post" action="<?php echo $escape(app_url('actions/save_promo_action.php')); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                                <input type="hidden" name="promo_id" value="<?php echo (int) $promo['promo_id']; ?>">
                                <label class="admin-field">
                                    <span>PROMO CODE</span>
                                    <input name="code" type="text" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_\-]*" value="<?php echo $escape($promo['code']); ?>" required>
                                </label>
                                <label class="admin-field">
                                    <span>DISCOUNT TYPE</span>
                                    <select name="discount_type" required>
                                        <option value="percentage" <?php echo $promo['discount_type'] === 'percentage' ? 'selected' : ''; ?>>Percentage (%)</option>
                                        <option value="fixed" <?php echo $promo['discount_type'] === 'fixed' ? 'selected' : ''; ?>>Fixed amount (GHS)</option>
                                    </select>
                                </label>
                                <label class="admin-field">
                                    <span>DISCOUNT VALUE</span>
                                    <input name="discount_value" type="number" min="0.01" max="99999999.99" step="0.01" value="<?php echo $escape($promo['discount_value']); ?>" required>
                                </label>
                                <label class="admin-field">
                                    <span>STATUS</span>
                                    <select name="status" required>
                                        <option value="active" <?php echo (int) $promo['is_active'] === 1 ? 'selected' : ''; ?>>Active</option>
                                        <option value="inactive" <?php echo (int) $promo['is_active'] !== 1 ? 'selected' : ''; ?>>Inactive</option>
                                    </select>
                                </label>
                                <button class="admin-button admin-field--wide" type="submit">SAVE PROMO CODE</button>
                            </form>
                        </details>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>
