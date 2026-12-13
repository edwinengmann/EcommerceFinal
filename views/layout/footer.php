<?php
// AI DECLARATION
// My Contribution: 65%
// AI Contribution: 35%
?><footer class="site-footer">
    <div class="footer-columns">
        <section class="footer-column" aria-labelledby="footer-services">
            <h2 id="footer-services">CLIENT SERVICES</h2>
            <a href="<?php echo htmlspecialchars(app_url('views/track.php'), ENT_QUOTES, 'UTF-8'); ?>">Track Order</a>
        </section>
        <section class="footer-column" aria-labelledby="footer-company">
            <h2 id="footer-company">COMPANY</h2>
            <a href="<?php echo htmlspecialchars(app_url('views/faqs.php'), ENT_QUOTES, 'UTF-8'); ?>">FAQs</a>
            <a href="<?php echo htmlspecialchars(app_url('views/sizing.php'), ENT_QUOTES, 'UTF-8'); ?>">Sizing</a>
            <a href="<?php echo htmlspecialchars(app_url('views/about.php'), ENT_QUOTES, 'UTF-8'); ?>">About</a>
        </section>
        <section class="footer-column" aria-labelledby="footer-social">
            <h2 id="footer-social">SOCIAL</h2>
            <a href="<?php echo htmlspecialchars(app_url('views/social_redirect.php?network=instagram'), ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">Instagram</a>
            <a href="<?php echo htmlspecialchars(app_url('views/social_redirect.php?network=tiktok'), ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">TikTok</a>
        </section>
        <section class="footer-column" aria-labelledby="footer-country">
            <h2 id="footer-country">COUNTRY</h2>
            <p data-currency-location data-currency-language="English"><?php echo htmlspecialchars($currencyOptions[$currentCurrency]['country'] . ' / ' . $currentCurrency . ' / English', ENT_QUOTES, 'UTF-8'); ?></p>
        </section>
    </div>

    <div class="footer-bottom">
        <p>© <?php echo date('Y'); ?> INRI</p>
        <nav aria-label="Legal">
            <a href="<?php echo htmlspecialchars(app_url('views/terms.php'), ENT_QUOTES, 'UTF-8'); ?>">Terms and Conditions</a>
            <a href="<?php echo htmlspecialchars(app_url('views/privacy.php'), ENT_QUOTES, 'UTF-8'); ?>">Privacy Policy</a>
        </nav>
    </div>
</footer>
</body>
</html>