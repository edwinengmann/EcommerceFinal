<details class="currency-picker-details">
    <summary class="currency-picker-summary" aria-label="Select currency">
        <span data-currency-country><?php echo htmlspecialchars($currencyOptions[$currentCurrency]['country'], ENT_QUOTES, 'UTF-8'); ?></span>
        <span class="currency-summary-value">
            <span data-currency-symbol><?php echo htmlspecialchars($currencyOptions[$currentCurrency]['symbol'], ENT_QUOTES, 'UTF-8'); ?></span>
            <span data-currency-code><?php echo htmlspecialchars($currentCurrency, ENT_QUOTES, 'UTF-8'); ?></span>
        </span>
        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="m3 6 5 5 5-5"></path></svg>
    </summary>
    <div class="currency-dropdown">
        <form method="get" action="<?php echo htmlspecialchars($currencyFormAction, ENT_QUOTES, 'UTF-8'); ?>" data-currency-form data-currency-endpoint="<?php echo htmlspecialchars(app_url('actions/currency_action.php'), ENT_QUOTES, 'UTF-8'); ?>">
            <?php foreach ($_GET as $queryName => $queryValue): ?>
                <?php if ($queryName !== 'currency' && is_string($queryName) && is_scalar($queryValue)): ?>
                    <input type="hidden" name="<?php echo htmlspecialchars($queryName, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars((string) $queryValue, ENT_QUOTES, 'UTF-8'); ?>">
                <?php endif; ?>
            <?php endforeach; ?>
            <?php foreach ($currencyOptions as $currencyCode => $currencyOption): ?>
                <button
                    class="currency-option<?php echo $currentCurrency === $currencyCode ? ' is-selected' : ''; ?>"
                    type="submit"
                    name="currency"
                    value="<?php echo htmlspecialchars($currencyCode, ENT_QUOTES, 'UTF-8'); ?>"
                    aria-pressed="<?php echo $currentCurrency === $currencyCode ? 'true' : 'false'; ?>"
                >
                    <span><?php echo htmlspecialchars($currencyOption['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                    <span class="currency-option-symbol"><?php echo htmlspecialchars($currencyOption['symbol'], ENT_QUOTES, 'UTF-8'); ?></span>
                </button>
            <?php endforeach; ?>
        </form>
        <p class="currency-rate-note" data-currency-rate-note role="status"><?php echo htmlspecialchars(currency_rate_status($currentCurrency), ENT_QUOTES, 'UTF-8'); ?></p>
    </div>
</details>
