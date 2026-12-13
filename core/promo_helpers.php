<?php
require_once __DIR__ . '/core.php';

function promo_normalize_code($code)
{
    return strtoupper(trim((string) $code));
}

function promo_code_is_valid_format($code)
{
    return preg_match('/^[A-Z0-9][A-Z0-9_-]{0,49}$/', (string) $code) === 1;
}

function promo_find_active($connection, $code, $forUpdate = false)
{
    $sql = 'SELECT promo_id, code, discount_type, discount_value
        FROM inri_promo_codes
        WHERE code = ? AND is_active = 1
        LIMIT 1';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $statement = $connection->prepare($sql);
    $statement->bind_param('s', $code);
    $statement->execute();
    $statement->bind_result($promoId, $promoCode, $discountType, $discountValue);
    $found = $statement->fetch();
    $statement->close();

    if (!$found) {
        return null;
    }

    return [
        'promo_id' => (int) $promoId,
        'code' => $promoCode,
        'discount_type' => $discountType,
        'discount_value' => (float) $discountValue,
    ];
}

function promo_calculate_discount(array $promo, $subtotal)
{
    $subtotal = max(0, (float) $subtotal);
    if ($promo['discount_type'] === 'percentage') {
        $discount = $subtotal * (float) $promo['discount_value'] / 100;
    } else {
        $discount = (float) $promo['discount_value'];
    }

    return round(min($subtotal, $discount), 2);
}
