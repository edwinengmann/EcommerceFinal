<?php
require_once __DIR__ . '/../core/admin_helpers.php';

$destination = 'views/admin/promos.php';
admin_require_post($destination);

$promoIdInput = isset($_POST['promo_id']) && is_string($_POST['promo_id'])
    ? $_POST['promo_id']
    : '';
$promoId = $promoIdInput === '' ? null : filter_var($promoIdInput, FILTER_VALIDATE_INT);
$codeInput = isset($_POST['code']) && is_string($_POST['code']) ? trim($_POST['code']) : '';
$code = strtoupper($codeInput);
$discountType = isset($_POST['discount_type']) && is_string($_POST['discount_type'])
    ? $_POST['discount_type']
    : '';
$discountValueInput = isset($_POST['discount_value']) && is_string($_POST['discount_value'])
    ? $_POST['discount_value']
    : '';
$discountValue = filter_var($discountValueInput, FILTER_VALIDATE_FLOAT);
$status = isset($_POST['status']) && is_string($_POST['status']) ? $_POST['status'] : '';

if (
    ($promoIdInput !== '' && ($promoId === false || $promoId < 1))
    || !preg_match('/^[A-Z0-9][A-Z0-9_-]{0,49}$/', $code)
    || !in_array($discountType, ['fixed', 'percentage'], true)
    || $discountValue === false
    || !is_finite((float) $discountValue)
    || $discountValue <= 0
    || ($discountType === 'percentage' && $discountValue > 100)
    || ($discountType === 'fixed' && $discountValue > 99999999.99)
    || !in_array($status, ['active', 'inactive'], true)
) {
    admin_redirect_message('Check the code, discount type, amount, and status.', 'error', $destination);
}

$isActive = $status === 'active' ? 1 : 0;

try {
    $connection = (new Database())->getConnection();
    if ($promoId === null) {
        $statement = $connection->prepare(
            'INSERT INTO inri_promo_codes (code, discount_type, discount_value, is_active)
            VALUES (?, ?, ?, ?)'
        );
        $statement->bind_param('ssdi', $code, $discountType, $discountValue, $isActive);
    } else {
        $statement = $connection->prepare(
            'UPDATE inri_promo_codes
            SET code = ?, discount_type = ?, discount_value = ?, is_active = ?
            WHERE promo_id = ?'
        );
        $statement->bind_param('ssdii', $code, $discountType, $discountValue, $isActive, $promoId);
    }

    $statement->execute();
    $changedRows = $statement->affected_rows;
    $statement->close();

    if ($promoId !== null && $changedRows === 0) {
        $existsStatement = $connection->prepare('SELECT promo_id FROM inri_promo_codes WHERE promo_id = ? LIMIT 1');
        $existsStatement->bind_param('i', $promoId);
        $existsStatement->execute();
        $existsStatement->store_result();
        $promoExists = $existsStatement->num_rows === 1;
        $existsStatement->close();
        if (!$promoExists) {
            admin_redirect_message('No promo code was updated. Check that it still exists.', 'error', $destination);
        }
    }
    admin_redirect_message('Promo code saved.', 'success', $destination);
} catch (mysqli_sql_exception $exception) {
    if ((int) $exception->getCode() === 1062) {
        admin_redirect_message('That promo code already exists. Choose a unique code.', 'error', $destination);
    }
    error_log('INRI promo code save failed: ' . $exception->getMessage());
    admin_redirect_message('The promo code could not be saved. Please try again later.', 'error', $destination);
}
