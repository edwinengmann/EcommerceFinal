// AI DECLARATION
// My Contribution: 65%
// AI Contribution: 35%



<?php
$adminSections = [
    'customers' => ['CUSTOMERS', 'views/admin/customers.php'],
    'products' => ['PRODUCTS', 'views/admin/product.php'],
    'galleries' => ['POP-UP EVENTS', 'views/admin/galleries.php'],
    'orders' => ['ORDERS', 'views/admin/orders.php'],
    'promos' => ['PROMO CODES', 'views/admin/promos.php'],
    'newsletter' => ['NEWSLETTER', 'views/admin/newsletter.php'],
    'giftcards' => ['GIFT CARDS', 'views/admin/gift_cards.php'],
    'analysis' => ['ANALYSIS', 'views/admin/index.php'],
];
?>
<nav class="shop-segments admin-segments" aria-label="Admin dashboard sections">
    <?php foreach ($adminSections as $sectionKey => $section): ?>
        <a
            href="<?php echo htmlspecialchars(app_url($section[1]), ENT_QUOTES, 'UTF-8'); ?>"
            class="<?php echo $adminSection === $sectionKey ? 'is-active' : ''; ?>"
            <?php echo $adminSection === $sectionKey ? 'aria-current="page"' : ''; ?>
        ><?php echo $section[0]; ?></a>
    <?php endforeach; ?>
</nav>
