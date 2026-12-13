<?php
require_once __DIR__ . '/../../core/core.php';
require_once __DIR__ . '/../../core/admin_helpers.php';
require_admin();

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

$pageTitle = 'Manage categories — INRI';
$bodyClass = 'interior-page admin-page';
$adminSection = 'products';
$categories = [];
$loadError = false;

try {
    $database = new Database();
    admin_ensure_default_categories($database->getConnection());
    $result = $database->getConnection()->query(
        'SELECT category_id, category_name, description, status FROM inri_categories ORDER BY category_name'
    );
    while ($category = $result->fetch_assoc()) {
        $categories[] = $category;
    }
    $result->free();
} catch (mysqli_sql_exception $exception) {
    error_log('INRI category manager failed: ' . $exception->getMessage());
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
        <p class="eyebrow">INRI / PRODUCT SETUP</p>
        <h1>CATEGORIES</h1>
        <p>Create categories such as “Men”, “Women”, and “Unisex” to segment products in the shop.</p>
    </header>

    <?php include __DIR__ . '/admin_navigation.php'; ?>

    <?php if ($adminMessage !== ''): ?>
        <p class="admin-message admin-message--<?php echo $escape($adminMessageType); ?>" role="status"><?php echo $escape($adminMessage); ?></p>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="admin-message admin-message--error" role="alert">Categories could not be loaded. Check the database connection.</div>
    <?php else: ?>
        <section class="admin-panel">
            <h2>ADD A CATEGORY</h2>
            <form class="admin-form category-add-form" method="post" action="<?php echo $escape(app_url('actions/add_category_action.php')); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                <label>
                    <span>CATEGORY NAME</span>
                    <input name="category_name" type="text" maxlength="150" placeholder="For example, Men's, Women's, or Unisex" required>
                </label>
                <label>
                    <span>DESCRIPTION</span>
                    <textarea name="description" rows="3" maxlength="5000" placeholder="Optional category description"></textarea>
                </label>
                <button class="admin-button" type="submit">ADD CATEGORY</button>
            </form>
        </section>

        <section class="admin-section">
            <div class="admin-section-heading">
                <h2>EXISTING CATEGORIES</h2>
                <a class="admin-back-link" href="<?php echo $escape(app_url('views/admin/index.php')); ?>">BACK TO DASHBOARD</a>
            </div>
            <?php if (count($categories) === 0): ?>
                <p class="admin-empty">No categories yet. Add “Men”, “Women”, or “Unisex” to begin organizing the shop.</p>
            <?php else: ?>
                <div class="category-admin-list">
                    <?php foreach ($categories as $category): ?>
                        <form class="admin-panel category-edit-form" method="post" action="<?php echo $escape(app_url('actions/update_category_action.php')); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['auth_csrf_token']); ?>">
                            <input type="hidden" name="category_id" value="<?php echo (int) $category['category_id']; ?>">
                            <label>
                                <span>CATEGORY NAME</span>
                                <input name="category_name" type="text" maxlength="150" value="<?php echo $escape($category['category_name']); ?>" required>
                            </label>
                            <label>
                                <span>DESCRIPTION</span>
                                <textarea name="description" rows="2" maxlength="5000"><?php echo $escape($category['description']); ?></textarea>
                            </label>
                            <label>
                                <span>STATUS</span>
                                <select name="status">
                                    <option value="active" <?php echo $category['status'] === 'active' ? 'selected' : ''; ?>>Active</option>
                                    <option value="inactive" <?php echo $category['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                                </select>
                            </label>
                            <button class="admin-button admin-button--light" type="submit">SAVE CATEGORY</button>
                        </form>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>