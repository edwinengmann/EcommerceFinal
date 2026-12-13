// AI DECLARATION
// My Contribution: 65%
// AI Contribution: 35%



(() => {
    const numberFormatter = new Intl.NumberFormat('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
    let updateInProgress = false;

    const setUpdateStatus = (message) => {
        document.querySelectorAll('[data-currency-rate-note]').forEach((note) => {
            note.textContent = message;
        });
    };

    const setCurrencySelection = (currency) => {
        document.querySelectorAll('.currency-option').forEach((option) => {
            const isSelected = option.value === currency.currency;
            option.classList.toggle('is-selected', isSelected);
            option.setAttribute('aria-pressed', String(isSelected));
        });

        document.querySelectorAll('.currency-picker-details').forEach((picker) => {
            const country = picker.querySelector('[data-currency-country]');
            const symbol = picker.querySelector('[data-currency-symbol]');
            const code = picker.querySelector('[data-currency-code]');
            if (country) country.textContent = currency.country;
            if (symbol) symbol.textContent = currency.symbol;
            if (code) code.textContent = currency.currency;
            picker.open = false;
        });

        document.querySelectorAll('[data-currency-location]').forEach((location) => {
            const language = location.dataset.currencyLanguage || 'English';
            location.textContent = `${currency.country} / ${currency.currency} / ${language}`;
        });
    };

    const updatePrices = (currency) => {
        document.querySelectorAll('[data-currency-amount]').forEach((price) => {
            const amount = Number.parseFloat(price.dataset.currencyAmount);
            if (Number.isFinite(amount)) {
                price.textContent = `${currency.prefix}${numberFormatter.format(amount * currency.rate)}${currency.suffix}`;
            }
        });
    };

    document.addEventListener('click', async (event) => {
        const target = event.target;
        if (!(target instanceof Element)) {
            return;
        }

        const option = target.closest('.currency-option');
        if (!option) {
            return;
        }

        const form = option.closest('[data-currency-form]');
        if (!form) {
            return;
        }

        event.preventDefault();
        if (updateInProgress) {
            return;
        }

        const endpoint = form.dataset.currencyEndpoint;
        if (!endpoint) {
            setUpdateStatus('Could not update currency. Please try again.');
            return;
        }

        updateInProgress = true;
        document.querySelectorAll('.currency-option').forEach((button) => {
            button.disabled = true;
        });

        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                },
                body: new URLSearchParams({ currency: option.value }),
            });
            const currency = await response.json();
            if (!response.ok || !currency.currency || !Number.isFinite(Number(currency.rate))) {
                throw new Error(currency.error || 'Could not update currency. Please try again.');
            }

            currency.rate = Number(currency.rate);
            setCurrencySelection(currency);
            updatePrices(currency);
            setUpdateStatus(currency.rateStatus);
            window.dispatchEvent(new CustomEvent('inri:currencychange', { detail: currency }));
        } catch (error) {
            console.error('INRI currency update failed:', error);
            setUpdateStatus(error.message || 'Could not update currency. Please try again.');
        } finally {
            updateInProgress = false;
            document.querySelectorAll('.currency-option').forEach((button) => {
                button.disabled = false;
            });
        }
    });
})();
