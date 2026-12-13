// AI DECLARATION
// My Contribution: 65%
// AI Contribution: 35%




(() => {
    const form = document.querySelector('.cart-form');
    if (!form) {
        return;
    }

    let currencyRate = Number.parseFloat(form.dataset.currencyRate) || 1;
    let currencyPrefix = form.dataset.currencyPrefix || '₵ ';
    let currencySuffix = form.dataset.currencySuffix || '';
    const numberFormatter = new Intl.NumberFormat('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
    const formatAmount = (amount) => `${currencyPrefix}${numberFormatter.format(amount * currencyRate)}${currencySuffix}`;

    const updateTotals = () => {
        let subtotal = 0;

        form.querySelectorAll('[data-cart-line]').forEach((line) => {
            const input = line.querySelector('[data-cart-quantity]');
            const quantity = Number.parseInt(input.value, 10);
            const unitPrice = Number.parseFloat(line.dataset.unitPrice);
            const safeQuantity = Number.isFinite(quantity) && quantity > 0 ? quantity : 0;
            const lineTotal = Number.isFinite(unitPrice) ? unitPrice * safeQuantity : 0;
            const lineTotalElement = line.querySelector('[data-cart-line-total]');
            const updateHint = line.querySelector('[data-cart-update-hint]');

            lineTotalElement.textContent = formatAmount(lineTotal);
            lineTotalElement.dataset.currencyAmount = String(lineTotal);
            subtotal += lineTotal;

            if (updateHint) {
                updateHint.hidden = input.value === input.defaultValue;
            }
        });

        const subtotalElement = form.querySelector('[data-cart-subtotal]');
        if (subtotalElement) {
            subtotalElement.textContent = formatAmount(subtotal);
            subtotalElement.dataset.currencyAmount = String(subtotal);
        }
    };

    const showFeedback = (message, type) => {
        let feedback = document.querySelector('.cart-feedback');
        if (!feedback) {
            feedback = document.createElement('p');
            feedback.className = 'cart-feedback';
            feedback.setAttribute('role', 'status');
            form.parentElement.insertBefore(feedback, form);
        }
        feedback.className = `cart-feedback cart-feedback--${type}`;
        feedback.textContent = message;
    };

    const showEmptyCart = () => {
        const availabilityNote = form.parentElement.querySelector('.cart-availability-note');
        if (availabilityNote) {
            availabilityNote.remove();
        }
        const emptyState = document.createElement('section');
        emptyState.className = 'cart-empty';
        const heading = document.createElement('h2');
        heading.textContent = 'YOUR BAG IS EMPTY';
        const description = document.createElement('p');
        description.textContent = 'Discover the INRI collection and add a piece to your bag.';
        const link = document.createElement('a');
        link.className = 'cart-secondary-link';
        link.href = form.dataset.continueShoppingUrl;
        link.textContent = 'CONTINUE SHOPPING';
        emptyState.append(heading, description, link);
        form.replaceWith(emptyState);
    };

    form.querySelectorAll('[data-cart-quantity]').forEach((input) => {
        input.addEventListener('input', updateTotals);
    });

    form.addEventListener('submit', async (event) => {
        const submitter = event.submitter;
        if (!submitter || (submitter.name !== 'remove_line' && submitter.value !== 'update')) {
            return;
        }

        event.preventDefault();
        if (form.dataset.requestPending === 'true') {
            return;
        }

        form.dataset.requestPending = 'true';
        form.setAttribute('aria-busy', 'true');
        const buttons = Array.from(form.querySelectorAll('button[type="submit"]'));
        buttons.forEach((button) => {
            button.disabled = true;
        });

        try {
            const body = new FormData(form);
            body.append(submitter.name, submitter.value);
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                body,
            });
            const result = await response.json();
            if (!response.ok || typeof result.ok !== 'boolean') {
                throw new Error(result.message || 'Your bag could not be updated. Please try again.');
            }

            showFeedback(result.message, result.type);
            if (!result.ok) {
                return;
            }

            if (submitter.name === 'remove_line') {
                const line = Array.from(form.querySelectorAll('[data-cart-line]')).find((candidate) => {
                    const identity = candidate.querySelector('input[name$="[identity]"]');
                    return identity && identity.value === result.removedLine;
                });
                if (line) {
                    line.remove();
                }
                if (result.itemCount === 0) {
                    showEmptyCart();
                    return;
                }
            } else if (result.quantities) {
                form.querySelectorAll('[data-cart-line]').forEach((line) => {
                    const identity = line.querySelector('input[name$="[identity]"]');
                    const input = line.querySelector('[data-cart-quantity]');
                    if (identity && input && Object.prototype.hasOwnProperty.call(result.quantities, identity.value)) {
                        input.value = result.quantities[identity.value];
                        input.defaultValue = input.value;
                    }
                });
            }

            updateTotals();
            const subtotal = form.querySelector('[data-cart-subtotal]');
            if (subtotal && Number.isFinite(Number(result.subtotal))) {
                subtotal.dataset.currencyAmount = String(result.subtotal);
                subtotal.textContent = formatAmount(Number(result.subtotal));
            }
        } catch (error) {
            console.error('INRI cart update failed:', error);
            showFeedback(error.message || 'Your bag could not be updated. Please try again.', 'error');
        } finally {
            form.dataset.requestPending = 'false';
            form.removeAttribute('aria-busy');
            buttons.forEach((button) => {
                button.disabled = false;
            });
        }
    });

    window.addEventListener('inri:currencychange', (event) => {
        const currency = event.detail;
        if (!currency || !Number.isFinite(currency.rate)) {
            return;
        }

        currencyRate = currency.rate;
        currencyPrefix = currency.prefix;
        currencySuffix = currency.suffix;
        updateTotals();
    });
})();