<?php
require_once __DIR__ . '/../core/core.php';
require_login(auth_current_request_url());

$pageTitle = 'Terms and Conditions — INRI';
$bodyClass = 'interior-page';

include __DIR__ . '/layout/header.php';
?>

<main class="information-main legal-main">
    <header class="information-heading">
        <p class="information-eyebrow">INRI / CUSTOMER INFORMATION</p>
        <h1>TERMS AND CONDITIONS</h1>
        <p>These terms explain how shopping with 1NRI Worldwide works.</p>
    </header>

    <div class="legal-content">
        <p><strong>Last updated:</strong> December 10, 2026</p>
        <section>
            <h2>Using the INRI store</h2>
            <p>1NRI Worldwide is a Ghanaian Christian streetwear brand. By using this website, you agree to these terms and to use the store lawfully. A customer account is required to use shopping features such as the product catalogue, shopping bag, checkout, saved addresses and order history. Keep your sign-in details secure and ensure the information in your account is accurate.</p>
        </section>
        <section>
            <h2>Products, prices and promotions</h2>
            <p>We aim to show products, descriptions, sizes, availability and prices accurately. Product colours may look different on individual screens. Prices, stock and product details may change; orders remain subject to availability and payment confirmation.</p>
            <p>Sale prices are shown alongside the original price where applicable. A promo code only applies when it is active and eligible; the discount shown in the order summary is the discount applied to that order. Review the final order total before continuing to payment.</p>
        </section>
        <section>
            <h2>Orders and payment</h2>
            <p>Submitting an order starts the checkout and payment process; it does not by itself confirm successful payment. Payments are processed by Paystack. An order is treated as paid only after payment has been confirmed. Payment-provider terms and processes also apply to your transaction.</p>
        </section>
        <section>
            <h2>Delivery</h2>
            <p>For Greater Accra deliveries, the delivery zone and fee selected at checkout apply. For other regions in Ghana, delivery is expected within 3 working days or less and the customer will be contacted with delivery details. International deliveries are arranged through DHL; DHL shipping costs are paid separately by the customer and delivery takes about 7 working days.</p>
            <p>Delivery estimates are guides and may be affected by circumstances outside our control. Please provide a complete and reachable delivery address and phone number.</p>
        </section>
        <section>
            <h2>Account and order information</h2>
            <p>You are responsible for keeping your profile, saved addresses and order information accurate. Contact 1NRI through the official contact channels linked on this website if you need help with an order or notice an issue with your account.</p>
        </section>
        <section>
            <h2>Website content and availability</h2>
            <p>Brand names, product imagery, designs, text and other store content belong to 1NRI Worldwide or their respective rights holders. Do not copy or reuse them commercially without permission. We may update the website or these terms as the store develops, and will publish the current version here.</p>
            <p>Nothing in these terms limits a right or remedy that cannot legally be excluded. These terms are subject to applicable laws.</p>
        </section>
    </div>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
