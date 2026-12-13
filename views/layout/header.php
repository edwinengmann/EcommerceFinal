<?php
// AI DECLARATION
// My Contribution: 65%
// AI Contribution: 35%

require_once __DIR__ . '/../../core/currency_helpers.php';

$currentCurrency = currency_current();
$currencyOptions = currency_options();
$currencyFormAction = $_SERVER['SCRIPT_NAME'] ?? app_url('index.php');
$pageTitle = $pageTitle ?? 'INRI';
$bodyClass = $bodyClass ?? 'interior-page';
$logoImage = app_url('images/inri-logo.png');
$styleUrl = app_url('css/style.css') . '?v=' . filemtime(__DIR__ . '/../../css/style.css');
$homeScriptUrl = app_url('js/home.js') . '?v=' . filemtime(__DIR__ . '/../../js/home.js');
$currencyScriptUrl = app_url('js/currency.js') . '?v=' . filemtime(__DIR__ . '/../../js/currency.js');
$homeUrl = app_url('index.php');
$shopUrl = app_url(is_logged_in() ? 'views/all_products.php' : 'views/login.php');
$accountUrl = app_url('views/account/my_account.php');
$adminUrl = app_url('views/admin/index.php');
$logoutUrl = app_url('logout.php');
$galleryUrl = app_url('views/gallery.php');
$giftCardsUrl = app_url('views/gift_cards.php');
$infoUrl = app_url('views/about.php');
$cartUrl = app_url(is_logged_in() ? 'views/cart.php' : 'views/login.php');
$wishlistUrl = app_url(is_logged_in() ? 'views/wishlist.php' : 'views/login.php');
$signInUrl = app_url('views/login.php');
$searchUrl = app_url('views/search_results.php');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#111111">
    <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?></title>
    <?php if (is_logged_in() && empty($skipTabGuard)): ?>
        <?php
        // Each tab must be signed into separately (see auth_start_tab_session).
        if (empty($_SESSION['tab_key']) || !is_string($_SESSION['tab_key'])) {
            // Signed in before this check existed: this tab must sign in again.
            $_SESSION['tab_key'] = bin2hex(random_bytes(16));
            unset($_SESSION['tab_claim']);
        }
        $tabClaim = !empty($_SESSION['tab_claim']);
        unset($_SESSION['tab_claim']);
        // A tab that was not signed into (e.g. a link opened from an email) signs out,
        // then goes to sign in and comes straight back to the page it was opening.
        $tabReturnTo = auth_current_request_url();
        $tabReauthUrl = app_url('logout.php')
            . ($tabReturnTo === null ? '' : '?' . http_build_query(['return' => $tabReturnTo]));
        $tabJson = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        ?>
        <script>
            (function () {
                var name = 'inri_tab_key';
                var key = <?php echo json_encode(hash('sha256', $_SESSION['tab_key']), $tabJson); ?>;
                try {
                    if (<?php echo $tabClaim ? 'true' : 'false'; ?>) {
                        window.sessionStorage.setItem(name, key);
                        return;
                    }
                    if (window.sessionStorage.getItem(name) !== key) {
                        document.documentElement.style.visibility = 'hidden';
                        window.location.replace(<?php echo json_encode($tabReauthUrl, $tabJson); ?>);
                    }
                } catch (error) {
                    // Storage blocked: the server-side inactivity sign-out still applies.
                }
            })();
        </script>
    <?php endif; ?>
    <link rel="stylesheet" href="<?php echo htmlspecialchars($styleUrl, ENT_QUOTES, 'UTF-8'); ?>">
    <script src="<?php echo htmlspecialchars($homeScriptUrl, ENT_QUOTES, 'UTF-8'); ?>" defer></script>
    <script src="<?php echo htmlspecialchars($currencyScriptUrl, ENT_QUOTES, 'UTF-8'); ?>" defer></script>
</head>
<body class="<?php echo htmlspecialchars($bodyClass, ENT_QUOTES, 'UTF-8'); ?>">
    <div class="page-loader" data-page-loader role="status" aria-live="polite" aria-hidden="true">
        <img class="page-loader-logo" src="<?php echo htmlspecialchars($logoImage, ENT_QUOTES, 'UTF-8'); ?>" alt="">
        <span class="visually-hidden">Loading INRI</span>
    </div>

    <header class="site-header">
        <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="mobile-menu" aria-label="Open menu">
            <span></span>
            <span></span>
        </button>

        <nav class="primary-nav" aria-label="Main navigation">
            <a href="<?php echo htmlspecialchars($shopUrl, ENT_QUOTES, 'UTF-8'); ?>">SHOP</a>
            <a href="<?php echo htmlspecialchars($galleryUrl, ENT_QUOTES, 'UTF-8'); ?>">GALLERY</a>
            <a href="<?php echo htmlspecialchars($giftCardsUrl, ENT_QUOTES, 'UTF-8'); ?>">GIFT CARDS</a>
            <a href="<?php echo htmlspecialchars($infoUrl, ENT_QUOTES, 'UTF-8'); ?>">INFO</a>
        </nav>

        <a class="wordmark" href="<?php echo htmlspecialchars($homeUrl, ENT_QUOTES, 'UTF-8'); ?>" aria-label="INRI home">
            <img src="<?php echo htmlspecialchars($logoImage, ENT_QUOTES, 'UTF-8'); ?>" alt="">
        </a>

        <div class="header-tools">
            <div class="currency-picker currency-picker--desktop">
                <?php include __DIR__ . '/currency_picker.php'; ?>
            </div>
            <a class="icon-link" href="<?php echo htmlspecialchars($cartUrl, ENT_QUOTES, 'UTF-8'); ?>" aria-label="Shopping bag">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 8h14l1 13H4L5 8Z"></path><path d="M9 9V6a3 3 0 0 1 6 0v3"></path></svg>
            </a>
            <?php if (is_logged_in()): ?>
                <button class="icon-link search-toggle" type="button" aria-label="Open search" aria-haspopup="dialog" aria-controls="search-dialog">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 5 5"></path></svg>
                </button>
            <?php else: ?>
                <a class="icon-link" href="<?php echo htmlspecialchars($signInUrl, ENT_QUOTES, 'UTF-8'); ?>" aria-label="Sign in to search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 5 5"></path></svg>
                </a>
            <?php endif; ?>
            <a class="icon-link wishlist-link" href="<?php echo htmlspecialchars($wishlistUrl, ENT_QUOTES, 'UTF-8'); ?>" aria-label="Wishlist">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.2 8.8c0 5-8.2 10-8.2 10s-8.2-5-8.2-10A4.3 4.3 0 0 1 12 6.3a4.3 4.3 0 0 1 8.2 2.5Z"></path></svg>
            </a>
            <?php if (is_logged_in()): ?>
                <a class="icon-link account-icon-link" href="<?php echo htmlspecialchars($accountUrl, ENT_QUOTES, 'UTF-8'); ?>" aria-label="My account" title="My account">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"></circle><path d="M4.5 21a7.5 7.5 0 0 1 15 0"></path></svg>
                </a>
            <?php else: ?>
                <a class="sign-in-link" href="<?php echo htmlspecialchars($signInUrl, ENT_QUOTES, 'UTF-8'); ?>">SIGN IN</a>
            <?php endif; ?>
        </div>

        <nav class="mobile-menu" id="mobile-menu" aria-label="Mobile navigation" hidden>
            <a href="<?php echo htmlspecialchars($shopUrl, ENT_QUOTES, 'UTF-8'); ?>">SHOP</a>
            <a href="<?php echo htmlspecialchars($galleryUrl, ENT_QUOTES, 'UTF-8'); ?>">GALLERY</a>
            <a href="<?php echo htmlspecialchars($giftCardsUrl, ENT_QUOTES, 'UTF-8'); ?>">GIFT CARDS</a>
            <a href="<?php echo htmlspecialchars($infoUrl, ENT_QUOTES, 'UTF-8'); ?>">INFO</a>
            <div class="mobile-menu-currency">
                <span>SHOP IN</span>
                <div class="currency-picker currency-picker--mobile">
                    <?php include __DIR__ . '/currency_picker.php'; ?>
                </div>
            </div>
            <a href="<?php echo htmlspecialchars($cartUrl, ENT_QUOTES, 'UTF-8'); ?>">SHOPPING BAG</a>
            <a href="<?php echo htmlspecialchars($wishlistUrl, ENT_QUOTES, 'UTF-8'); ?>">WISHLIST</a>
            <?php if (is_logged_in()): ?>
                <a href="<?php echo htmlspecialchars($accountUrl, ENT_QUOTES, 'UTF-8'); ?>">MY ACCOUNT</a>
                <?php if (is_admin()): ?>
                    <a href="<?php echo htmlspecialchars($adminUrl, ENT_QUOTES, 'UTF-8'); ?>">ADMIN DASHBOARD</a>
                <?php endif; ?>
                <a href="<?php echo htmlspecialchars($logoutUrl, ENT_QUOTES, 'UTF-8'); ?>">SIGN OUT</a>
            <?php else: ?>
                <a href="<?php echo htmlspecialchars($signInUrl, ENT_QUOTES, 'UTF-8'); ?>">SIGN IN</a>
            <?php endif; ?>
            <span data-currency-location data-currency-language="ENGLISH"><?php echo htmlspecialchars($currencyOptions[$currentCurrency]['country'] . ' / ' . $currentCurrency . ' / ENGLISH', ENT_QUOTES, 'UTF-8'); ?></span>
        </nav>
    </header>

    <?php if (is_logged_in()): ?>
    <dialog class="search-dialog" id="search-dialog" aria-labelledby="search-title">
        <form class="search-dialog-form" method="get" action="<?php echo htmlspecialchars($searchUrl, ENT_QUOTES, 'UTF-8'); ?>">
            <label id="search-title" for="site-search">SEARCH INRI</label>
            <div class="search-input-row">
                <input id="site-search" name="q" type="search" placeholder="Search products, collections, pages…" maxlength="100" autocomplete="off" required>
                <button type="submit">SEARCH</button>
            </div>
        </form>
        <button class="dialog-close" type="button" aria-label="Close search">×</button>
    </dialog>
    <?php endif; ?>