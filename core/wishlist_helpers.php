<?php
require_once __DIR__ . '/core.php';

function wishlist_session_key()
{
    return is_logged_in()
        ? 'customer:' . (int) $_SESSION['customer_id']
        : 'guest';
}

function wishlist_normalize_product_ids($productIds)
{
    if (!is_array($productIds)) {
        return [];
    }

    $normalizedIds = [];
    foreach ($productIds as $productId) {
        if (!is_int($productId) && !is_string($productId)) {
            continue;
        }
        $validatedId = filter_var((string) $productId, FILTER_VALIDATE_INT);
        if ($validatedId !== false && $validatedId > 0) {
            $normalizedIds[] = $validatedId;
        }
    }

    return array_values(array_unique($normalizedIds));
}

function wishlist_product_ids()
{
    if (!isset($_SESSION['wishlists']) || !is_array($_SESSION['wishlists'])) {
        $_SESSION['wishlists'] = [];
    }

    $key = wishlist_session_key();
    $productIds = wishlist_normalize_product_ids($_SESSION['wishlists'][$key] ?? []);
    $_SESSION['wishlists'][$key] = $productIds;

    return $productIds;
}

function wishlist_store_product_ids($productIds)
{
    if (!isset($_SESSION['wishlists']) || !is_array($_SESSION['wishlists'])) {
        $_SESSION['wishlists'] = [];
    }

    $_SESSION['wishlists'][wishlist_session_key()] = wishlist_normalize_product_ids($productIds);
}

function wishlist_csrf_token()
{
    if (
        !isset($_SESSION['wishlist_csrf_token'])
        || !is_string($_SESSION['wishlist_csrf_token'])
        || $_SESSION['wishlist_csrf_token'] === ''
    ) {
        $_SESSION['wishlist_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['wishlist_csrf_token'];
}

function wishlist_set_message($message, $type = 'success')
{
    $_SESSION['wishlist_message'] = $message;
    $_SESSION['wishlist_message_type'] = $type;
}
