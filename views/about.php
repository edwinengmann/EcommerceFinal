<?php
require_once __DIR__ . '/../core/core.php';

require_login(auth_current_request_url());

$pageTitle = 'About 1NRI Worldwide — INRI';
$bodyClass = 'interior-page information-page';
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

include __DIR__ . '/layout/header.php';
?>

<main class="information-main about-main">
    <p class="eyebrow information-eyebrow">1NRI WORLDWIDE</p>
    <section class="about-layout" aria-labelledby="about-title">
        <div class="about-image-wrap">
            <img
                src="<?php echo $escape(app_url('images/about-1nri.jpg')); ?>"
                alt="Two models wearing 1NRI Worldwide streetwear"
                loading="lazy"
            >
        </div>
        <div class="about-copy">
            <h1 id="about-title">ABOUT 1NRI WORLDWIDE</h1>
            <p class="about-tagline">Faith in our identity. Purpose in what we wear.</p>
            <p>1NRI Worldwide is a Ghanaian Christian streetwear brand built on the intersection of faith, fashion and self-expression.</p>
            <p>We believe that what you wear can communicate more than style. It can reflect your identity, your values and what you stand for. Inspired by our faith in Christ, we create contemporary apparel that brings together thoughtful design, quality craftsmanship and meaningful expression.</p>
            <p>Rooted in Accra, Ghana, our vision extends beyond borders. We are building a brand that connects people through a shared appreciation for faith, individuality and style, while showcasing the creativity and potential of local production.</p>
            <p>At 1NRI, we are more than what we wear. We are what we represent.</p>
            <p class="about-signoff">1NRI Worldwide. Faith. Identity. Expression.</p>
        </div>
    </section>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
