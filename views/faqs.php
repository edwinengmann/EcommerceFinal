<?php
require_once __DIR__ . '/../core/core.php';

require_login(auth_current_request_url());

$pageTitle = 'FAQs — INRI';
$bodyClass = 'interior-page information-page';
$shopUrl = app_url(is_logged_in() ? 'views/all_products.php' : 'views/login.php');

include __DIR__ . '/layout/header.php';
?>

<main class="information-main faq-main">
    <header class="information-heading">
        <p class="eyebrow information-eyebrow">1NRI WORLDWIDE / HELP</p>
        <h1>FREQUENTLY ASKED QUESTIONS</h1>
        <p>Helpful details about shopping, sizing, delivery and payment.</p>
    </header>

    <section class="faq-list" aria-label="Frequently asked questions">
        <details class="faq-item">
            <summary>Do I need an account to shop?</summary>
            <p>Yes. Choose SHOP to sign in or create an account before browsing and using the shopping bag, wishlist or checkout.</p>
        </details>

        <details class="faq-item">
            <summary>Where can I find the size guide?</summary>
            <p>Open a product page and select SIZE GUIDE. You can compare chest, waist and length measurements, switch between centimetres and inches, and use Find My Size to get a closest chart match. You can also view the <a href="<?php echo htmlspecialchars(app_url('views/sizing.php'), ENT_QUOTES, 'UTF-8'); ?>">size guide here</a>.</p>
        </details>

        <details class="faq-item" id="shipping-faq">
            <summary>How does delivery work in Ghana?</summary>
            <p>For Greater Accra, choose the delivery zone that matches your area at checkout; its fee is shown in your order summary. For other regions in Ghana, delivery takes up to 3 working days; we will contact you, and the delivery fee is paid separately upon delivery. Orders shipped outside Ghana take about 7 working days.</p>
        </details>

        <details class="faq-item">
            <summary>How does international shipping work?</summary>
            <p>International shipping is handled by DHL. DHL shipping costs are arranged and paid separately from your order total.</p>
        </details>

        <details class="faq-item">
            <summary>How do I pay for my order?</summary>
            <p>Complete your delivery details and save your changes, then select PLACE ORDER. You will continue to Paystack to complete payment. Your order is confirmed after successful payment.</p>
        </details>

        <details class="faq-item">
            <summary>How do I use a promo code?</summary>
            <p>Enter the promo code in the order summary at checkout and apply it before placing your order. The discount is included in your total when the code is valid and active.</p>
        </details>

        <details class="faq-item">
            <summary>Can I save an address for next time?</summary>
            <p>Yes. Select SAVE THIS ADDRESS FOR FUTURE PURCHASES during checkout, or manage saved addresses from your profile. Saved addresses can be selected at a future checkout.</p>
        </details>
    </section>

    <p class="information-shop-link"><a class="text-link" href="<?php echo htmlspecialchars($shopUrl, ENT_QUOTES, 'UTF-8'); ?>">SHOP THE COLLECTION</a></p>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
