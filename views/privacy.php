<?php
require_once __DIR__ . '/../core/core.php';
require_login(auth_current_request_url());

$pageTitle = 'Privacy Policy — INRI';
$bodyClass = 'interior-page';

include __DIR__ . '/layout/header.php';
?>

<main class="information-main legal-main">
    <header class="information-heading">
        <p class="information-eyebrow">INRI / CUSTOMER INFORMATION</p>
        <h1>PRIVACY POLICY</h1>
        <p>How 1NRI Worldwide uses information to operate the store and fulfil orders.</p>
    </header>

    <div class="legal-content">
        <p><strong>Last updated:</strong> December 10, 2026</p>
        <section>
            <h2>Information we collect</h2>
            <p>When you create or use an account, we may handle your name, email address, phone number, profile image and password hash. For shopping and delivery, we may handle saved addresses, selected products and sizes, order details, delivery instructions, promo codes, totals and order status. We also use essential session information to keep sign-in and shopping flows working.</p>
        </section>
        <section>
            <h2>How we use information</h2>
            <ul>
                <li>To create and secure customer accounts, and support password resets.</li>
                <li>To process orders, apply eligible promotions, arrange delivery and provide order updates.</li>
                <li>To maintain payment and order records, prevent misuse and respond to customer requests.</li>
                <li>To operate, troubleshoot and improve the INRI website.</li>
            </ul>
        </section>
        <section>
            <h2>Payments and service providers</h2>
            <p>Paystack processes online payments. The store records transaction references, payment status and related order/payment details so that we can confirm and manage orders. Payment-card details are entered with the payment provider, not into INRI account forms. Delivery details may be shared with the relevant delivery provider, including DHL for international deliveries. Website hosting and email services may also process information when needed to operate the store and send account messages.</p>
        </section>
        <section>
            <h2>Sharing and security</h2>
            <p>We share information only as needed to provide the store, complete payments and deliveries, protect the service, or meet legal obligations. We do not sell customer personal information. Passwords are stored as secure hashes rather than readable passwords. We use reasonable safeguards, but no internet service can guarantee absolute security.</p>
        </section>
        <section>
            <h2>Retention and your choices</h2>
            <p>We keep account, order and payment records for as long as needed to operate the store, support customers, meet legal obligations and resolve disputes. You can review or update account details and saved addresses through your profile. For a privacy question or request to correct or delete information, contact 1NRI through the official contact channels linked on this website. Some records may need to be retained where required for legal, accounting or security purposes.</p>
        </section>
        <section>
            <h2>Updates and contact</h2>
            <p>We may update this policy as our services or legal obligations change. The latest version and its update date will be posted here. This policy is intended to describe the current INRI store and does not limit rights provided by applicable privacy laws.</p>
        </section>
    </div>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
