<?php
require_once __DIR__ . '/../core/core.php';
require_once __DIR__ . '/../core/product_helpers.php';

require_login(auth_current_request_url());

$pageTitle = 'Sizing and Size Guide — INRI';
$bodyClass = 'interior-page information-page';
$shopUrl = app_url(is_logged_in() ? 'views/all_products.php' : 'views/login.php');
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

include __DIR__ . '/layout/header.php';
?>

<main class="information-main sizing-main">
    <header class="information-heading">
        <p class="eyebrow information-eyebrow">1NRI WORLDWIDE / SIZING</p>
        <h1>FIND YOUR FIT</h1>
        <p>Use the size guide to compare measurements and choose the closest fit for your 1NRI pieces.</p>
    </header>

    <section class="sizing-intro" aria-labelledby="sizing-help-title">
        <h2 id="sizing-help-title">A MORE CONFIDENT FIT</h2>
        <p>Checking measurements before you order helps you choose a size that feels right and reduces guesswork. Compare the chart with your own measurements or with a similar garment that fits you well. Measure in the same way each time for a more accurate comparison.</p>
        <p>This general chart is a helpful starting point. For the best match, open the SIZE GUIDE on the product page you are viewing and use its Find My Size tool.</p>
    </section>

    <section class="sizing-chart" id="size-guide" aria-labelledby="size-chart-title">
        <div class="sizing-chart-heading">
            <div>
                <p class="eyebrow">MEASUREMENTS</p>
                <h2 id="size-chart-title">SIZE GUIDE</h2>
            </div>
            <span>CM</span>
        </div>
        <div class="size-guide-table-wrap">
            <table class="size-guide-table">
                <thead>
                    <tr>
                        <th scope="col">SIZE</th>
                        <th scope="col">CHEST (CM)</th>
                        <th scope="col">WAIST (CM)</th>
                        <th scope="col">LENGTH (CM)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (product_size_guide_rows() as $guideSize): ?>
                        <tr>
                            <th scope="row"><?php echo $escape($guideSize[0]); ?></th>
                            <td><?php echo (int) $guideSize[1]; ?></td>
                            <td><?php echo (int) $guideSize[2]; ?></td>
                            <td><?php echo (int) $guideSize[3]; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="sizing-chart-note">Measurements are shown in centimetres. The product-page guide also includes inch conversion and a measurement-based size finder.</p>
    </section>

    <p class="information-shop-link"><a class="text-link" href="<?php echo $escape($shopUrl); ?>">SHOP THE COLLECTION</a></p>
</main>

<?php include __DIR__ . '/layout/footer.php'; ?>
