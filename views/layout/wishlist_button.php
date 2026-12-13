<?php
$wishlistButtonLabel = $productIsInWishlist
    ? 'Remove ' . $productName . ' from wishlist'
    : 'Add ' . $productName . ' to wishlist';
?>
<form class="wishlist-form" method="post" action="<?php echo $escape(app_url('actions/wishlist_action.php')); ?>" data-product-name="<?php echo $escape($productName); ?>">
    <input type="hidden" name="csrf_token" value="<?php echo $escape($wishlistCsrfToken); ?>">
    <input type="hidden" name="product_id" value="<?php echo (int) $productId; ?>">
    <input type="hidden" name="action" value="<?php echo $productIsInWishlist ? 'remove' : 'add'; ?>">
    <input type="hidden" name="return_to" value="<?php echo $escape($wishlistReturnTo); ?>">
    <button class="wishlist-toggle" type="submit" aria-label="<?php echo $escape($wishlistButtonLabel); ?>" aria-pressed="<?php echo $productIsInWishlist ? 'true' : 'false'; ?>" title="<?php echo $escape($wishlistButtonLabel); ?>">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.2 8.8c0 5-8.2 10-8.2 10s-8.2-5-8.2-10A4.3 4.3 0 0 1 12 6.3a4.3 4.3 0 0 1 8.2 2.5Z"></path></svg>
    </button>
</form>
