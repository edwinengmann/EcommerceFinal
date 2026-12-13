<?php
require_once __DIR__ . '/../core/core.php';

$informationRoutes = [
    'about' => 'views/about.php',
    'faqs' => 'views/faqs.php',
    'shipping' => 'views/faqs.php#shipping-faq',
    'sizing' => 'views/sizing.php',
    'gallery' => 'views/gallery.php',
    'terms' => 'views/terms.php',
    'privacy' => 'views/privacy.php',
];
if (isset($_GET['section']) && is_string($_GET['section']) && isset($informationRoutes[$_GET['section']])) {
    $informationUrl = app_url($informationRoutes[$_GET['section']]);
    if (!is_logged_in()) {
        require_login($informationUrl);
    }
    redirect($informationUrl);
}
if (isset($_GET['section']) && $_GET['section'] === 'reset-password') {
    redirect(app_url('views/reset_password.php'));
}
if (isset($_GET['section']) && $_GET['section'] === 'search') {
    $legacySearch = isset($_GET['search']) && is_string($_GET['search']) ? trim($_GET['search']) : '';
    redirect(app_url('views/search_results.php' . ($legacySearch !== '' ? '?q=' . rawurlencode($legacySearch) : '')));
}
if (isset($_GET['section']) && $_GET['section'] === 'shop') {
    redirect(app_url('views/all_products.php'));
}
if (isset($_GET['section']) && $_GET['section'] === 'wishlist') {
    redirect(app_url('views/wishlist.php'));
}
if (isset($_GET['section']) && $_GET['section'] === 'cart') {
    redirect(app_url('views/cart.php'));
}

$section = isset($_GET['section']) && is_string($_GET['section']) ? $_GET['section'] : '';
if ($section === 'track-order') {
    // Old links and bookmarks go to the order tracking page.
    redirect(app_url('views/track.php'));
}
if ($section === 'gift-cards') {
    redirect(app_url('views/gift_cards.php'));
}
if (in_array($section, ['terms', 'privacy'], true)) {
    require_login(auth_current_request_url());
}

$pages = [
    'shop' => ['Shop', 'The INRI collection is being prepared. Our product catalogue will appear here soon.'],
    'gift-cards' => ['Gift cards', 'INRI gift cards are coming soon.'],
    'wishlist' => ['Wishlist', 'Your saved pieces will live here once the INRI shop is ready.'],
    'cart' => ['Shopping bag', 'Your shopping bag is empty. The INRI collection is coming soon.'],
    'sign-in' => ['Sign in', 'Customer accounts are not available yet. Please check back soon.'],
    'google-sign-in' => ['Google sign-in', 'Google sign-in is not connected yet. Sign in with your INRI email and password instead.'],
    'search' => ['Search', 'Product search will be available when the INRI catalogue launches.'],
];

if (!isset($pages[$section])) {
    http_response_code(404);
    $section = 'shop';
}

[$sectionTitle, $sectionMessage] = $pages[$section];
$searchQuery = $section === 'search' && isset($_GET['search']) && is_string($_GET['search'])
    ? trim($_GET['search'])
    : '';
$pageTitle = $sectionTitle . ' — INRI';
$bodyClass = 'interior-page';

include __DIR__ . '/layout/header.php';
?>

<main class="placeholder-main">
    <p class="eyebrow">INRI / <?php echo htmlspecialchars(strtoupper(str_replace('-', ' ', $section)), ENT_QUOTES, 'UTF-8'); ?></p>
    <h1><?php echo htmlspecialchars($sectionTitle, ENT_QUOTES, 'UTF-8'); ?></h1>
    <?php if ($section === 'search' && $searchQuery !== ''): ?>
        <p class="search-query">Results for “<?php echo htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8'); ?>”</p>
    <?php endif; ?>
    <p><?php echo htmlspecialchars($sectionMessage, ENT_QUOTES, 'UTF-8'); ?></p>
    <a class="text-link" href="<?php echo htmlspecialchars(app_url('index.php'), ENT_QUOTES, 'UTF-8'); ?>">RETURN TO HOME</a>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
