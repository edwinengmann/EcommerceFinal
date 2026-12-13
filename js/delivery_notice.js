// Shows the delivery-time notice before the customer is sent to Paystack.
document.addEventListener('DOMContentLoaded', function () {
    const form = document.querySelector('#checkout-delivery-form');
    const dialog = document.querySelector('[data-delivery-notice]');
    if (!form || !dialog) {
        return;
    }

    const country = form.querySelector('[data-delivery-country]');
    const title = dialog.querySelector('[data-delivery-notice-title]');
    const message = dialog.querySelector('[data-delivery-notice-message]');
    const confirmButton = dialog.querySelector('[data-delivery-notice-confirm]');
    const cancelButtons = dialog.querySelectorAll('[data-delivery-notice-cancel]');
    const inlineEstimate = document.querySelector('[data-delivery-estimate]');
    let confirmed = false;
    let pendingSubmitter = null;
    let lastFocus = null;

    const estimateFor = function (countryValue) {
        if (countryValue === 'Ghana') {
            return {
                title: 'DELIVERY WITHIN GHANA',
                message: 'Your order will be delivered in up to 3 working days or less.',
                short: 'Estimated delivery: up to 3 working days or less within Ghana.',
            };
        }

        return {
            title: 'INTERNATIONAL DELIVERY',
            message: 'Orders shipped outside Ghana take about 7 working days to arrive. International shipping is handled by DHL and paid separately.',
            short: 'Estimated delivery: about 7 working days for orders outside Ghana.',
        };
    };

    const updateInlineEstimate = function () {
        if (!inlineEstimate || !country) {
            return;
        }
        if (country.value === '') {
            inlineEstimate.hidden = true;
            return;
        }
        inlineEstimate.textContent = estimateFor(country.value).short;
        inlineEstimate.hidden = false;
    };

    const closeDialog = function () {
        dialog.hidden = true;
        document.body.classList.remove('delivery-notice-open');
        if (lastFocus) {
            lastFocus.focus();
        }
    };

    const openDialog = function () {
        const estimate = estimateFor(country ? country.value : '');
        title.textContent = estimate.title;
        message.textContent = estimate.message;
        lastFocus = document.activeElement;
        dialog.hidden = false;
        document.body.classList.add('delivery-notice-open');
        confirmButton.focus();
    };

    if (country) {
        country.addEventListener('change', updateInlineEstimate);
        updateInlineEstimate();
    }

    form.addEventListener('submit', function (event) {
        // Only the PLACE ORDER button triggers the notice, not "save details".
        if (event.submitter && event.submitter.hasAttribute('data-save-checkout')) {
            return;
        }
        if (confirmed) {
            confirmed = false;
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        pendingSubmitter = event.submitter || null;
        openDialog();
    });

    confirmButton.addEventListener('click', function () {
        confirmed = true;
        confirmButton.disabled = true;
        confirmButton.textContent = 'REDIRECTING TO PAYMENT…';
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(pendingSubmitter && pendingSubmitter.form === form ? pendingSubmitter : undefined);
        } else {
            form.submit();
        }
    });

    cancelButtons.forEach(function (button) {
        button.addEventListener('click', closeDialog);
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !dialog.hidden) {
            closeDialog();
        }
    });
});
