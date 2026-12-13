/*
 * Fallbacks so the site behaves the same in older browsers (mainly Safari on
 * older iPhones/Macs, which lack a few newer features).
 */
(function () {
    // Which button sent a form (event.submitter): Safari added it in 15.4.
    let hasSubmitter = false;
    try {
        hasSubmitter = typeof window.SubmitEvent === 'function' && 'submitter' in window.SubmitEvent.prototype;
    } catch (error) {
        hasSubmitter = false;
    }
    if (hasSubmitter) {
        return;
    }
    let lastButton = null;
    document.addEventListener('click', function (event) {
        const button = event.target instanceof Element
            ? event.target.closest('button, input[type="submit"], input[type="image"]')
            : null;
        lastButton = button && button.form && (button.type === 'submit' || button.type === 'image') ? button : null;
    }, true);
    window.addEventListener('submit', function (event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || 'submitter' in event) {
            return;
        }
        let button = lastButton && lastButton.form === form ? lastButton : null;
        if (!button) {
            // Pressing Enter uses the form's first submit button.
            button = form.querySelector('button:not([type]), button[type="submit"], input[type="submit"]');
        }
        try {
            Object.defineProperty(event, 'submitter', { value: button, configurable: true });
        } catch (error) {
            // Forms still send; only the button's value would be missing.
        }
        window.setTimeout(function () {
            lastButton = null;
        }, 0);
    }, true);
})();

// Pop-up windows (<dialog>) for browsers that do not support them.
const inriPrepareDialogs = function () {
    if (typeof window.HTMLDialogElement === 'function') {
        return;
    }
    document.querySelectorAll('dialog').forEach(function (dialog) {
        if (typeof dialog.showModal === 'function') {
            return;
        }
        dialog.classList.add('dialog-fallback');
        dialog.show = function () {
            dialog.setAttribute('open', '');
        };
        dialog.showModal = dialog.show;
        dialog.close = function () {
            dialog.removeAttribute('open');
            dialog.dispatchEvent(new Event('close'));
        };
        dialog.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                dialog.close();
            }
        });
    });
};

const inriInitPage = function (isSoftSwap) {
    inriPrepareDialogs();

    // Admin product form: hide the size boxes when "has sizes" is off
    // (CSS :has() does this in newer browsers; this covers the rest).
    document.querySelectorAll('.admin-size-group').forEach(function (group) {
        const toggle = group.querySelector('.admin-has-sizes input[type="checkbox"]');
        if (!toggle) {
            return;
        }
        const sync = function () {
            group.classList.toggle('is-sizes-off', !toggle.checked);
        };
        toggle.addEventListener('change', sync);
        sync();
    });

    // Google device sign-in: check with the server every few seconds until approved.
    const googleDevice = document.querySelector('[data-google-device]');
    if (googleDevice) {
        const statusLine = googleDevice.querySelector('[data-google-device-status]');
        const copyButton = googleDevice.querySelector('[data-google-device-copy]');
        const codeText = googleDevice.querySelector('[data-google-device-code]');
        let interval = Math.max(5, Number(googleDevice.dataset.interval) || 5) * 1000;
        const giveUpAt = Date.now() + (Number(googleDevice.dataset.expiresIn) || 900) * 1000;
        let stopped = false;
        const setStatus = function (text, isError) {
            if (statusLine) {
                statusLine.textContent = text;
                statusLine.classList.toggle('is-error', !!isError);
            }
        };
        const poll = async function () {
            // Stop if this page was swapped for another one.
            if (stopped || !googleDevice.isConnected) {
                return;
            }
            if (Date.now() > giveUpAt) {
                setStatus('The code expired. Go back and press Continue with Google again.', true);
                return;
            }
            try {
                const body = new FormData();
                body.append('csrf_token', googleDevice.dataset.csrf || '');
                const response = await fetch(googleDevice.dataset.pollUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    body: body,
                });
                const result = await response.json();
                if (result.status === 'done' && result.redirect) {
                    stopped = true;
                    setStatus('Signed in! Taking you to the shop…', false);
                    window.location.assign(result.redirect);
                    return;
                }
                if (result.status === 'error') {
                    stopped = true;
                    setStatus(result.message || 'Google sign-in did not complete. Please try again.', true);
                    return;
                }
                if (result.interval) {
                    interval = Math.max(5, Number(result.interval)) * 1000;
                }
            } catch (error) {
                // Network hiccup: keep trying until the code expires.
            }
            window.setTimeout(poll, interval);
        };
        window.setTimeout(poll, interval);
        if (copyButton && codeText) {
            copyButton.addEventListener('click', function () {
                const done = function () {
                    copyButton.textContent = 'COPIED';
                    window.setTimeout(function () { copyButton.textContent = 'COPY'; }, 1800);
                };
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(codeText.textContent.trim()).then(done).catch(function () {});
                } else {
                    const range = document.createRange();
                    range.selectNodeContents(codeText);
                    const selection = window.getSelection();
                    selection.removeAllRanges();
                    selection.addRange(range);
                    try {
                        document.execCommand('copy');
                        done();
                    } catch (error) {
                        // The code stays selected so it can be copied by hand.
                    }
                }
            });
        }
    }

    // Gift card: turn the card over to see the back (buy page and confirmation page).
    document.querySelectorAll('[data-gift-card-flip]').forEach(function (flip) {
        const inner = flip.querySelector('[data-gift-card-flip-inner]');
        const controls = flip.nextElementSibling;
        if (!inner || !controls || !controls.classList.contains('gift-card-flip-controls')) {
            return;
        }
        const toggle = controls.querySelector('[data-gift-card-flip-toggle]');
        const label = controls.querySelector('[data-gift-card-flip-label]');
        const front = flip.querySelector('[data-gift-card-face="front"]');
        const back = flip.querySelector('[data-gift-card-face="back"]');
        let turns = 0;
        const render = function () {
            const showingBack = Math.abs(turns) % 2 === 1;
            inner.style.transform = 'rotateY(' + (turns * 180) + 'deg)';
            if (label) {
                label.textContent = showingBack ? 'SHOW FRONT' : 'SHOW BACK';
            }
            if (toggle) {
                toggle.setAttribute('aria-pressed', showingBack ? 'true' : 'false');
            }
            if (front) {
                front.setAttribute('aria-hidden', showingBack ? 'true' : 'false');
            }
            if (back) {
                back.setAttribute('aria-hidden', showingBack ? 'false' : 'true');
            }
        };
        if (toggle) {
            toggle.addEventListener('click', function () {
                turns += 1;
                render();
            });
        }
        controls.querySelectorAll('[data-gift-card-turn]').forEach(function (button) {
            button.addEventListener('click', function () {
                turns += Number(button.getAttribute('data-gift-card-turn')) < 0 ? -1 : 1;
                render();
            });
        });
    });

    // Gift card page: live amount on the card, custom amount and recipient fields.
    const giftBuyForm = document.querySelector('[data-gift-card-buy-form]');
    if (giftBuyForm) {
        const giftPreviews = Array.prototype.slice.call(document.querySelectorAll('[data-gift-card-preview]'));
        const giftArts = Array.prototype.slice.call(document.querySelectorAll('[data-gift-card-flip] [data-gift-card-art]'));
        const giftVisual = document.querySelector('[data-gift-card-visual]');
        const giftThemeHolder = document.querySelector('[data-gift-card-themes]');
        let giftThemes = [];
        try {
            giftThemes = giftThemeHolder ? JSON.parse(giftThemeHolder.getAttribute('data-gift-card-themes') || '[]') : [];
        } catch (error) {
            giftThemes = [];
        }
        const customBox = giftBuyForm.querySelector('[data-gift-card-custom]');
        const customInput = customBox ? customBox.querySelector('input') : null;
        const amountInputs = Array.prototype.slice.call(giftBuyForm.querySelectorAll('input[name="amount"]'));
        const sendToInputs = Array.prototype.slice.call(giftBuyForm.querySelectorAll('[data-gift-card-send-to]'));
        const recipientBox = giftBuyForm.querySelector('[data-gift-card-recipient]');
        const recipientRequired = recipientBox
            ? Array.prototype.slice.call(recipientBox.querySelectorAll('input[name="recipient_name"], input[name="recipient_email"]'))
            : [];

        const updateGiftAmount = function () {
            const chosen = amountInputs.find(function (input) { return input.checked; });
            const isCustom = !!chosen && chosen.value === 'custom';
            if (customBox) {
                customBox.hidden = !isCustom;
            }
            if (customInput) {
                customInput.required = isCustom;
            }
            let amount = 0;
            if (isCustom) {
                amount = customInput ? Number(customInput.value) || 0 : 0;
            } else if (chosen) {
                amount = Number(chosen.value) || 0;
            }
            const amountText = 'GHS ' + new Intl.NumberFormat('en-US', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            }).format(amount);
            giftPreviews.forEach(function (preview) {
                preview.textContent = amountText;
            });
            if (giftArts.length > 0) {
                let themeName = '';
                giftThemes.forEach(function (step) {
                    if (themeName === '' || amount >= Number(step[1])) {
                        themeName = String(step[0]);
                    }
                });
                giftArts.forEach(function (art) {
                    giftThemes.forEach(function (step) {
                        art.classList.toggle('gift-card-art--' + step[0], String(step[0]) === themeName);
                    });
                });
                if (giftVisual) {
                    giftThemes.forEach(function (step) {
                        giftVisual.classList.toggle('gift-card-visual--' + step[0], String(step[0]) === themeName);
                    });
                }
            }
        };
        const updateGiftRecipient = function () {
            const chosen = sendToInputs.find(function (input) { return input.checked; });
            const forSomeone = !!chosen && chosen.value === 'someone';
            if (recipientBox) {
                recipientBox.hidden = !forSomeone;
            }
            recipientRequired.forEach(function (input) {
                input.required = forSomeone;
            });
        };

        amountInputs.forEach(function (input) {
            input.addEventListener('change', function () {
                updateGiftAmount();
                if (input.value === 'custom' && customInput) {
                    customInput.focus();
                }
            });
        });
        if (customInput) {
            customInput.addEventListener('input', updateGiftAmount);
        }
        sendToInputs.forEach(function (input) {
            input.addEventListener('change', updateGiftRecipient);
        });
        updateGiftAmount();
        updateGiftRecipient();
    }

    // Tracking page: DHL Express pop-up, shown once per order in this browser.
    const dhlNotice = document.querySelector('[data-dhl-notice]');
    if (dhlNotice) {
        const dhlKey = dhlNotice.getAttribute('data-dhl-notice-key') || 'inri-dhl-notice';
        let dhlSeen = false;
        try {
            dhlSeen = window.localStorage.getItem(dhlKey) === '1';
        } catch (error) {
            dhlSeen = false;
        }
        const closeDhlNotice = function () {
            dhlNotice.hidden = true;
            document.body.classList.remove('delivery-notice-open');
            try {
                window.localStorage.setItem(dhlKey, '1');
            } catch (error) {
                // Storage blocked: the pop-up simply shows again next visit.
            }
        };
        if (!dhlSeen) {
            dhlNotice.hidden = false;
            document.body.classList.add('delivery-notice-open');
            const dhlButton = dhlNotice.querySelector('button[data-dhl-notice-close]');
            if (dhlButton) {
                dhlButton.focus();
            }
        }
        dhlNotice.querySelectorAll('[data-dhl-notice-close]').forEach(function (element) {
            element.addEventListener('click', closeDhlNotice);
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !dhlNotice.hidden) {
                closeDhlNotice();
            }
        });
    }

    // Forms (or single buttons) that need an "are you sure?" first, e.g. newsletter
    // send, delete, remove. Buttons are locked after submitting so a double
    // click can never send twice.
    Array.prototype.filter.call(document.querySelectorAll('form'), function (form) {
        return form.hasAttribute('data-confirm') || form.querySelector('[data-confirm-submit]') !== null;
    }).forEach(function (form) {
        form.addEventListener('submit', function (event) {
            const submitter = event.submitter || null;
            const question = submitter && submitter.hasAttribute('data-confirm-submit')
                ? submitter.getAttribute('data-confirm-submit')
                : form.getAttribute('data-confirm');
            if (question && !window.confirm(question)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }
            if (form.dataset.submitting === '1') {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }
            form.dataset.submitting = '1';
            // Disable after the browser has read the clicked button's value.
            window.setTimeout(function () {
                form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                    button.disabled = true;
                });
                if (submitter && submitter.getAttribute('value') === 'send_now') {
                    submitter.textContent = 'SENDING…';
                }
            }, 0);
        });
    });

    // Admin newsletter: sends a campaign in small batches while the page is open.
    const newsletterSender = document.querySelector('[data-newsletter-sender]');
    if (newsletterSender) {
        const startButton = newsletterSender.querySelector('[data-newsletter-start]');
        const pauseButton = newsletterSender.querySelector('[data-newsletter-pause]');
        const bar = newsletterSender.querySelector('[data-newsletter-bar]');
        const counts = newsletterSender.querySelector('[data-newsletter-counts]');
        const statusLine = newsletterSender.querySelector('[data-newsletter-status]');
        let running = false;
        let failures = 0;

        const setStatus = function (text) {
            if (statusLine) {
                statusLine.textContent = text;
            }
        };
        const setRunning = function (value) {
            running = value;
            if (startButton) {
                startButton.hidden = value;
            }
            if (pauseButton) {
                pauseButton.hidden = !value;
            }
        };
        const showProgress = function (progress) {
            const done = progress.sent + progress.failed + progress.skipped;
            const percent = progress.total > 0 ? Math.floor(done / progress.total * 100) : 0;
            if (bar) {
                bar.style.width = percent + '%';
            }
            if (counts) {
                counts.textContent = progress.sent + ' sent · ' + (progress.pending + progress.sending) + ' waiting · '
                    + progress.failed + ' failed · ' + progress.skipped + ' skipped (unsubscribed) — ' + progress.total + ' in total';
            }
        };
        const warnBeforeLeaving = function (event) {
            if (running) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', warnBeforeLeaving);

        const sendNext = function () {
            if (!newsletterSender.isConnected) {
                return;
            }
            if (!running) {
                setStatus('Paused. Press Continue sending to carry on.');
                return;
            }
            const body = new FormData();
            body.append('csrf_token', newsletterSender.getAttribute('data-csrf'));
            body.append('campaign_id', newsletterSender.getAttribute('data-campaign-id'));
            window.fetch(newsletterSender.getAttribute('data-endpoint'), {
                method: 'POST',
                body: body,
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            }).then(function (response) {
                return response.json();
            }).then(function (data) {
                if (!data.ok) {
                    setRunning(false);
                    setStatus(data.message || 'Sending paused because of an error.');
                    return;
                }
                failures = 0;
                showProgress(data.progress);
                if (data.state === 'done') {
                    setRunning(false);
                    setStatus('Finished.');
                    const banner = document.querySelector('[data-newsletter-sent-banner]');
                    const summary = document.querySelector('[data-newsletter-sent-summary]');
                    if (summary) {
                        summary.textContent = 'Sent to ' + data.progress.sent + ' subscriber' + (data.progress.sent === 1 ? '' : 's')
                            + (data.progress.failed > 0 ? ' (' + data.progress.failed + ' failed: reload the page to retry them).' : '.');
                    }
                    if (banner) {
                        banner.hidden = false;
                        banner.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                    if (startButton) {
                        startButton.remove();
                    }
                    if (pauseButton) {
                        pauseButton.remove();
                    }
                    return;
                }
                if (data.state === 'limit') {
                    setRunning(false);
                    setStatus('Daily limit reached so your Gmail account stays safe. Come back tomorrow and press Continue sending.');
                    return;
                }
                setStatus('Sending… keep this page open. ' + data.remaining_today + ' more can be sent today.');
                window.setTimeout(sendNext, 1500);
            }).catch(function () {
                failures += 1;
                if (failures >= 3) {
                    setRunning(false);
                    setStatus('Sending paused: the connection kept failing. Press Continue sending to try again.');
                    return;
                }
                window.setTimeout(sendNext, 5000);
            });
        };

        if (startButton) {
            startButton.addEventListener('click', function () {
                setRunning(true);
                setStatus('Sending… keep this page open.');
                sendNext();
            });
        }
        if (pauseButton) {
            pauseButton.addEventListener('click', function () {
                setRunning(false);
                setStatus('Pausing after the current batch…');
            });
        }
        if (newsletterSender.getAttribute('data-autostart') === '1' && startButton) {
            startButton.click();
        }
    }

    // Product cards: quick "+" add to bag without leaving the page.
    const quickAddForms = document.querySelectorAll('form[data-quick-add]');
    if (quickAddForms.length > 0) {
        let quickAddToast = null;
        let quickAddToastTimer = null;
        const showQuickAddToast = function (message, cartUrl, isError) {
            if (!quickAddToast) {
                quickAddToast = document.createElement('div');
                quickAddToast.className = 'quick-add-toast';
                quickAddToast.setAttribute('role', 'status');
                quickAddToast.setAttribute('aria-live', 'polite');
                document.body.appendChild(quickAddToast);
            }
            quickAddToast.textContent = '';
            const text = document.createElement('span');
            text.textContent = message;
            quickAddToast.appendChild(text);
            if (!isError && cartUrl) {
                const link = document.createElement('a');
                link.href = cartUrl;
                link.textContent = 'VIEW BAG';
                quickAddToast.appendChild(link);
            }
            quickAddToast.classList.toggle('is-error', Boolean(isError));
            quickAddToast.classList.add('is-visible');
            window.clearTimeout(quickAddToastTimer);
            quickAddToastTimer = window.setTimeout(function () {
                quickAddToast.classList.remove('is-visible');
            }, 4000);
        };
        const closeQuickAdd = function (form) {
            const panel = form.querySelector('[data-quick-add-panel]');
            const toggle = form.querySelector('[data-quick-add-open]');
            if (panel) {
                panel.hidden = true;
            }
            form.classList.remove('is-open');
            if (toggle && toggle.hasAttribute('aria-expanded')) {
                toggle.setAttribute('aria-expanded', 'false');
            }
        };
        const closeAllQuickAdds = function (except) {
            quickAddForms.forEach(function (form) {
                if (form !== except) {
                    closeQuickAdd(form);
                }
            });
        };

        quickAddForms.forEach(function (form) {
            const panel = form.querySelector('[data-quick-add-panel]');
            const toggle = form.querySelector('[data-quick-add-open]');
            const qtyInput = form.querySelector('[data-quick-add-qty]');
            const message = form.querySelector('[data-quick-add-message]');
            const submitButton = form.querySelector('.quick-add-submit') || toggle;

            if (panel && toggle) {
                toggle.addEventListener('click', function (event) {
                    event.preventDefault();
                    event.stopPropagation();
                    const opening = panel.hidden;
                    closeAllQuickAdds(form);
                    panel.hidden = !opening;
                    form.classList.toggle('is-open', opening);
                    toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
                    if (opening) {
                        const firstChoice = panel.querySelector('input[type="radio"]');
                        if (firstChoice) {
                            firstChoice.focus();
                        }
                    }
                });
            }
            form.querySelectorAll('[data-quick-add-close]').forEach(function (button) {
                button.addEventListener('click', function () {
                    closeQuickAdd(form);
                    if (toggle) {
                        toggle.focus();
                    }
                });
            });
            form.querySelectorAll('[data-quick-add-step]').forEach(function (button) {
                button.addEventListener('click', function () {
                    if (!qtyInput) {
                        return;
                    }
                    const max = parseInt(qtyInput.max, 10) || 99;
                    const current = parseInt(qtyInput.value, 10) || 1;
                    const next = current + parseInt(button.getAttribute('data-quick-add-step'), 10);
                    qtyInput.value = String(Math.min(max, Math.max(1, next)));
                });
            });

            form.addEventListener('submit', function (event) {
                event.preventDefault();
                if (message) {
                    message.hidden = true;
                }
                if (panel && !form.checkValidity()) {
                    const missing = form.querySelector('input[type="radio"]:invalid');
                    if (message) {
                        message.textContent = missing && missing.name === 'selected_color'
                            ? 'Please choose a colour.'
                            : 'Please choose a size.';
                        message.hidden = false;
                    }
                    return;
                }
                if (!window.fetch || !window.FormData) {
                    form.submit();
                    return;
                }
                if (submitButton) {
                    submitButton.disabled = true;
                }
                form.classList.add('is-busy');
                window.fetch(form.action, {
                    method: 'POST',
                    body: new FormData(form),
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                }).then(function (response) {
                    return response.json().then(function (data) {
                        return { status: response.status, data: data };
                    });
                }).then(function (result) {
                    const data = result.data || {};
                    if (result.status === 401 && data.loginUrl) {
                        window.location.href = data.loginUrl;
                        return;
                    }
                    if (data.ok) {
                        closeQuickAdd(form);
                        form.querySelectorAll('input[type="radio"]').forEach(function (input) {
                            input.checked = false;
                        });
                        if (qtyInput) {
                            qtyInput.value = '1';
                        }
                        showQuickAddToast(data.message || 'Piece added to your bag.', form.getAttribute('data-cart-url'), false);
                    } else if (message && panel && !panel.hidden) {
                        message.textContent = data.message || 'This piece could not be added. Please try again.';
                        message.hidden = false;
                    } else {
                        showQuickAddToast(data.message || 'This piece could not be added. Please try again.', '', true);
                    }
                }).catch(function () {
                    // Unexpected response: fall back to the normal page submit.
                    form.submit();
                }).finally(function () {
                    if (submitButton) {
                        submitButton.disabled = false;
                    }
                    form.classList.remove('is-busy');
                });
            });
        });

        document.addEventListener('click', function (event) {
            const target = event.target instanceof Element ? event.target : null;
            if (target && target.closest('form[data-quick-add]')) {
                return;
            }
            closeAllQuickAdds(null);
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeAllQuickAdds(null);
            }
        });
    }

    // Admin order details: keep what was typed in the tracking forms when the page
    // reloads after saving a different form (or after an error).
    const draftScope = document.querySelector('[data-draft-scope]');
    if (draftScope) {
        const draftKey = draftScope.getAttribute('data-draft-scope');
        const lastResult = draftScope.getAttribute('data-last-result') || '';
        const draftForms = draftScope.querySelectorAll('form[data-keep-draft]');
        const readForm = function (form) {
            const values = {};
            form.querySelectorAll('input, select, textarea').forEach(function (field) {
                if (!field.name || field.type === 'hidden' || field.type === 'submit') {
                    return;
                }
                values[field.name] = field.type === 'checkbox' ? field.checked : field.value;
            });
            return values;
        };
        const fillForm = function (form, values) {
            form.querySelectorAll('input, select, textarea').forEach(function (field) {
                if (!field.name || field.type === 'hidden' || !(field.name in values)) {
                    return;
                }
                if (field.type === 'checkbox') {
                    field.checked = Boolean(values[field.name]);
                } else if (field.tagName === 'SELECT') {
                    const exists = Array.prototype.some.call(field.options, function (option) {
                        return option.value === values[field.name];
                    });
                    if (exists) {
                        field.value = values[field.name];
                    }
                } else {
                    field.value = values[field.name];
                }
            });
        };

        let saved = null;
        try {
            saved = JSON.parse(window.sessionStorage.getItem(draftKey) || 'null');
            window.sessionStorage.removeItem(draftKey);
        } catch (error) {
            saved = null;
        }
        if (saved && saved.forms) {
            draftForms.forEach(function (form) {
                const name = form.getAttribute('data-keep-draft');
                const values = saved.forms[name];
                // The form that was just saved successfully starts fresh;
                // every other form gets back what was typed.
                if (!values || (name === saved.submitted && lastResult !== 'error')) {
                    return;
                }
                fillForm(form, values);
            });
        }

        // Any form on the page reloads it, so remember the tracking forms first.
        document.addEventListener('submit', function (event) {
            const submittedForm = event.target instanceof HTMLFormElement ? event.target : null;
            // The courier form saves in the background, so nothing reloads.
            if (submittedForm && submittedForm.hasAttribute('data-ajax-courier')) {
                return;
            }
            const forms = {};
            draftForms.forEach(function (form) {
                forms[form.getAttribute('data-keep-draft')] = readForm(form);
            });
            try {
                window.sessionStorage.setItem(draftKey, JSON.stringify({
                    submitted: submittedForm ? submittedForm.getAttribute('data-keep-draft') || '' : '',
                    forms: forms,
                }));
            } catch (error) {
                // Storage blocked: the page just reloads as before.
            }
        }, true);
    }

    // Admin order details: save the courier & delivery date without reloading,
    // so the tracking update being typed on the left is left exactly as it is.
    const ajaxCourierForm = document.querySelector('form[data-ajax-courier]');
    if (ajaxCourierForm && window.fetch && window.FormData) {
        const courierButton = ajaxCourierForm.querySelector('button[type="submit"]');
        const courierStatus = ajaxCourierForm.querySelector('[data-courier-save-status]');
        const courierButtonText = courierButton ? courierButton.textContent : '';
        let courierStatusTimer = null;
        const showCourierStatus = function (text, type) {
            if (!courierStatus) {
                if (type === 'error') {
                    window.alert(text);
                }
                return;
            }
            window.clearTimeout(courierStatusTimer);
            courierStatus.textContent = (type === 'success' ? '✓ ' : '') + text;
            courierStatus.className = 'admin-save-status admin-save-status--' + type;
            courierStatus.hidden = false;
            if (type === 'success') {
                courierStatusTimer = window.setTimeout(function () {
                    courierStatus.hidden = true;
                }, 5000);
            }
        };

        ajaxCourierForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (ajaxCourierForm.dataset.saving === '1') {
                return;
            }
            ajaxCourierForm.dataset.saving = '1';
            if (courierButton) {
                courierButton.disabled = true;
                courierButton.textContent = 'SAVING…';
            }
            if (courierStatus) {
                courierStatus.hidden = true;
            }

            try {
                const response = await fetch(ajaxCourierForm.action, {
                    method: 'POST',
                    body: new FormData(ajaxCourierForm),
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });
                let data = null;
                try {
                    data = await response.json();
                } catch (parseError) {
                    data = null;
                }
                if (!data || typeof data.message !== 'string') {
                    showCourierStatus('The delivery details could not be saved. Please try again.', 'error');
                } else {
                    showCourierStatus(data.message, data.ok ? 'success' : 'error');
                }
            } catch (networkError) {
                showCourierStatus('No connection. Check your internet and try again — nothing was lost.', 'error');
            } finally {
                ajaxCourierForm.dataset.saving = '';
                if (courierButton) {
                    courierButton.disabled = false;
                    courierButton.textContent = courierButtonText;
                }
            }
        });
    }

    // Admin order details: the contact number label follows the chosen courier.
    const courierSelect = document.querySelector('[data-courier-select]');
    if (courierSelect) {
        const contactLabel = document.querySelector('[data-courier-contact-label]');
        const contactInput = document.querySelector('[data-courier-contact]');
        const dhlNote = document.querySelector('[data-courier-dhl-note]');
        const updateCourierFields = function () {
            const option = courierSelect.options[courierSelect.selectedIndex];
            const kind = option ? option.getAttribute('data-kind') || '' : '';
            if (contactLabel) {
                contactLabel.textContent = kind === 'rider'
                    ? "RIDER'S PHONE NUMBER"
                    : (kind === 'dhl' ? 'DHL SUPPORT NUMBER' : 'COURIER CONTACT NUMBER');
            }
            if (contactInput) {
                contactInput.placeholder = kind === 'dhl' ? 'DHL Ghana support line' : 'e.g. 024 123 4567';
            }
            if (dhlNote) {
                dhlNote.hidden = kind !== 'dhl';
            }
        };
        courierSelect.addEventListener('change', updateCourierFields);
        updateCourierFields();
    }

    const paymentTrackDialog = document.querySelector('[data-payment-track-dialog]');
    const paymentTrackClose = document.querySelector('[data-payment-track-close]');
    if (paymentTrackDialog && typeof paymentTrackDialog.showModal === 'function') {
        paymentTrackDialog.showModal();

        if (paymentTrackClose) {
            paymentTrackClose.addEventListener('click', function () {
                paymentTrackDialog.close();
            });
        }

        paymentTrackDialog.addEventListener('click', function (event) {
            if (event.target === paymentTrackDialog) {
                paymentTrackDialog.close();
            }
        });
    }

    const sizeGuide = document.querySelector('.size-guide-dialog');
    const sizeGuideOpen = document.querySelector('[data-size-guide-open]');
    const sizeGuideClose = document.querySelector('[data-size-guide-close]');

    if (sizeGuide && sizeGuideOpen && typeof sizeGuide.showModal === 'function') {
        sizeGuideOpen.addEventListener('click', function () {
            sizeGuide.showModal();
        });

        if (sizeGuideClose) {
            sizeGuideClose.addEventListener('click', function () {
                sizeGuide.close();
            });
        }

        sizeGuide.addEventListener('click', function (event) {
            if (event.target === sizeGuide) {
                sizeGuide.close();
            }
        });

        const unitButtons = sizeGuide.querySelectorAll('[data-size-unit]');
        const measurementInputs = sizeGuide.querySelectorAll('[data-size-finder] input');
        const unitLabels = sizeGuide.querySelectorAll('[data-size-unit-label]');
        const finder = sizeGuide.querySelector('[data-size-finder]');
        const finderResult = sizeGuide.querySelector('[data-size-finder-result]');

        unitButtons.forEach(function (button) {
            button.addEventListener('click', function () {
                const nextUnit = button.dataset.sizeUnit;
                const currentUnit = sizeGuide.dataset.unit || 'cm';
                if (nextUnit === currentUnit) {
                    return;
                }

                measurementInputs.forEach(function (input) {
                    const value = Number.parseFloat(input.value);
                    if (Number.isFinite(value)) {
                        const converted = nextUnit === 'in' ? value / 2.54 : value * 2.54;
                        input.value = String(Math.round(converted * 10) / 10);
                    }

                    const placeholder = Number.parseFloat(input.placeholder.replace('e.g. ', ''));
                    if (Number.isFinite(placeholder)) {
                        const convertedPlaceholder = nextUnit === 'in' ? placeholder / 2.54 : placeholder * 2.54;
                        input.placeholder = `e.g. ${Math.round(convertedPlaceholder * 10) / 10}`;
                    }
                });

                sizeGuide.querySelectorAll('[data-size-row] td[data-cm]').forEach(function (cell) {
                    const centimeters = Number(cell.dataset.cm);
                    const displayedValue = nextUnit === 'in' ? centimeters / 2.54 : centimeters;
                    cell.textContent = nextUnit === 'in'
                        ? String(Math.round(displayedValue * 10) / 10)
                        : String(centimeters);
                });

                unitLabels.forEach(function (label) {
                    const isTableHeading = Boolean(label.closest('th'));
                    label.textContent = isTableHeading
                        ? nextUnit.toUpperCase()
                        : nextUnit;
                });
                unitButtons.forEach(function (unitButton) {
                    unitButton.setAttribute('aria-pressed', String(unitButton === button));
                });
                sizeGuide.dataset.unit = nextUnit;
                if (finderResult) {
                    finderResult.hidden = true;
                }
            });
        });

        if (finder && finderResult) {
            finder.addEventListener('input', function () {
                finderResult.hidden = true;
            });

            finder.addEventListener('submit', function (event) {
                event.preventDefault();
                const unitFactor = sizeGuide.dataset.unit === 'in' ? 2.54 : 1;
                const measurements = ['chest', 'waist', 'length'].map(function (name) {
                    return Number.parseFloat(finder.elements.namedItem(name).value) * unitFactor;
                });
                const rows = Array.from(sizeGuide.querySelectorAll('[data-size-row]'));
                const ranges = [25, 25, 8];
                let closestRow = null;
                let closestScore = Number.POSITIVE_INFINITY;

                rows.forEach(function (row) {
                    const sizeMeasurements = Array.from(row.querySelectorAll('td[data-cm]'))
                        .map(function (cell) { return Number(cell.dataset.cm); });
                    const score = sizeMeasurements.reduce(function (total, sizeMeasurement, index) {
                        return total + Math.pow((measurements[index] - sizeMeasurement) / ranges[index], 2);
                    }, 0);

                    if (score < closestScore) {
                        closestScore = score;
                        closestRow = row;
                    }
                });

                if (!closestRow) {
                    finderResult.textContent = 'The size guide is unavailable right now. Please try again later.';
                    finderResult.hidden = false;
                    return;
                }

                const recommendedSize = closestRow.dataset.size;
                let availableSizes;
                try {
                    availableSizes = JSON.parse(sizeGuide.dataset.availableSizes || '[]');
                } catch (error) {
                    console.error('INRI size guide data could not be read:', error);
                    finderResult.textContent = 'We could not check the available sizes. Please choose from the size options on the product page.';
                    finderResult.hidden = false;
                    return;
                }

                if (availableSizes.includes(recommendedSize)) {
                    const sizeInput = Array.from(document.querySelectorAll('.product-size-choice input[name="selected_size"]'))
                        .find(function (input) { return input.value === recommendedSize; });
                    if (sizeInput) {
                        sizeInput.checked = true;
                    }
                    finderResult.textContent = `Your closest match is ${recommendedSize}. It is now selected for this piece.`;
                } else {
                    finderResult.textContent = `Your closest chart match is ${recommendedSize}, but that size is not currently offered for this piece.`;
                }
                finderResult.hidden = false;
            });
        }
    }

    const promoForm = document.querySelector('[data-promo-form]');
    const savedPromoCode = document.querySelector('[data-applied-promo-code]');
    const promoFeedback = document.querySelector('[data-promo-feedback]');
    const discountRow = document.querySelector('[data-checkout-discount-row]');
    const discountAmount = document.querySelector('[data-checkout-discount]');
    const checkoutSubtotal = document.querySelector('[data-checkout-subtotal]');
    const checkoutTotal = document.querySelector('[data-checkout-total]');
    const checkoutSummary = document.querySelector('.checkout-summary');
    const deliveryForm = document.querySelector('#checkout-delivery-form');
    const deliveryCountry = deliveryForm ? deliveryForm.elements.namedItem('country') : null;
    const regionGhana = deliveryForm ? deliveryForm.querySelector('[data-region-ghana]') : null;
    const regionInternational = deliveryForm ? deliveryForm.querySelector('[data-region-international]') : null;
    const zoneFieldset = document.querySelector('[data-checkout-zones]');
    const zoneInputs = zoneFieldset ? Array.from(zoneFieldset.querySelectorAll('input[name="delivery_zone"]')) : [];
    const shippingAmount = document.querySelector('[data-checkout-shipping]');
    const promoCountry = promoForm ? promoForm.querySelector('[data-promo-country]') : null;
    const promoRegion = promoForm ? promoForm.querySelector('[data-promo-region]') : null;
    const promoZone = promoForm ? promoForm.querySelector('[data-promo-zone]') : null;
    const dhlShippingNote = document.querySelector('[data-dhl-shipping-note]');
    const dhlSummaryNote = document.querySelector('[data-dhl-summary-note]');
    const regionalShippingNote = document.querySelector('[data-gh-regional-shipping-note]');
    const regionalSummaryNote = document.querySelector('[data-gh-regional-summary-note]');
    const missingGhanaRegionNote = document.querySelector('[data-gh-region-missing-note]');
    const missingGhanaRegionSummaryNote = document.querySelector('[data-gh-region-missing-summary-note]');

    const syncRegionControls = function (form) {
        const country = form.querySelector('[data-delivery-country]');
        const ghanaSelect = form.querySelector('[data-region-ghana]');
        const internationalInput = form.querySelector('[data-region-international]');
        const regionLabel = form.querySelector('[data-region-label-text]');
        if (!country || !ghanaSelect || !internationalInput) {
            return;
        }

        const isGhana = country.value === 'Ghana';
        ghanaSelect.hidden = !isGhana;
        ghanaSelect.disabled = !isGhana;
        ghanaSelect.required = false;
        internationalInput.hidden = isGhana;
        internationalInput.disabled = isGhana;
        internationalInput.required = !isGhana;
        if (regionLabel) {
            regionLabel.textContent = isGhana
                ? 'REGION (OPTIONAL)'
                : 'STATE / PROVINCE / REGION (REQUIRED)';
        }
    };

    document.querySelectorAll('[data-region-form]').forEach(function (form) {
        syncRegionControls(form);
        const country = form.querySelector('[data-delivery-country]');
        if (country) {
            country.addEventListener('change', function () {
                syncRegionControls(form);
                if (form === deliveryForm && typeof updateCheckoutSummary === 'function') {
                    updateCheckoutSummary();
                }
            });
        }
    });

    if (
        promoForm
        && savedPromoCode
        && promoFeedback
        && discountRow
        && discountAmount
        && checkoutSubtotal
        && checkoutTotal
        && checkoutSummary
        && deliveryForm
        && deliveryCountry
        && regionGhana
        && regionInternational
        && shippingAmount
    ) {
        const promoInput = promoForm.querySelector('[name="promo_code"]');
        const applyButton = promoForm.querySelector('button[type="submit"]');
        const baseSubtotal = Number(checkoutSubtotal.dataset.currencyAmount);
        let checkoutCurrency = {
            rate: Number(checkoutSummary.dataset.checkoutCurrencyRate),
            prefix: checkoutSummary.dataset.checkoutCurrencyPrefix || '',
            suffix: checkoutSummary.dataset.checkoutCurrencySuffix || '',
        };
        const formatCheckoutAmount = function (amount, currency) {
            return `${currency.prefix}${new Intl.NumberFormat('en-US', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            }).format(amount * Number(currency.rate))}${currency.suffix}`;
        };

        const selectedZoneInput = function () {
            return zoneInputs.find(function (input) { return input.checked; }) || null;
        };

        // Gift card: balance comes off the order total (delivery included).
        const giftForm = document.querySelector('[data-gift-card-form]');
        const giftRow = document.querySelector('[data-checkout-gift-row]');
        const giftAmount = document.querySelector('[data-checkout-gift]');
        const giftCodeLabel = document.querySelector('[data-gift-card-code-label]');
        const giftFeedback = document.querySelector('[data-gift-card-feedback]');
        const giftRemoveForm = document.querySelector('[data-gift-card-remove]');
        const giftCovered = document.querySelector('[data-gift-card-covered]');
        const appliedGiftCard = deliveryForm.querySelector('[data-applied-gift-card]');
        const totalLabel = document.querySelector('[data-checkout-total-label]');
        const giftBalance = function () {
            return giftRow && !giftRow.hidden ? Number(giftRow.dataset.giftCardBalance) || 0 : 0;
        };

        const updateCheckoutSummary = function () {
            const country = deliveryCountry.value;
            const isGhana = country === 'Ghana';
            const region = isGhana ? regionGhana.value : regionInternational.value.trim();
            const isGreaterAccra = isGhana && region === 'Greater Accra';
            const selectedZone = isGreaterAccra ? selectedZoneInput() : null;
            const deliveryFee = selectedZone ? Number(selectedZone.dataset.zoneFee) : 0;
            const discount = Number(discountAmount.dataset.currencyAmount) || 0;
            const orderTotal = Math.max(0, baseSubtotal - discount) + deliveryFee;
            const giftApplied = Math.min(giftBalance(), orderTotal);
            const total = Math.max(0, Math.round((orderTotal - giftApplied) * 100) / 100);
            if (giftAmount) {
                giftAmount.dataset.currencyAmount = String(giftApplied);
                giftAmount.textContent = '− ' + formatCheckoutAmount(giftApplied, checkoutCurrency);
            }
            if (totalLabel) {
                totalLabel.textContent = giftApplied > 0 ? 'LEFT TO PAY' : 'ORDER TOTAL';
            }
            if (giftCovered) {
                giftCovered.hidden = !(giftApplied > 0 && total < 0.01);
            }

            if (zoneFieldset) {
                zoneFieldset.hidden = !isGreaterAccra;
                zoneInputs.forEach(function (input) {
                    input.required = isGreaterAccra;
                    if (!isGreaterAccra) {
                        input.checked = false;
                    }
                    const option = input.closest('.checkout-zone-option');
                    if (option) {
                        option.classList.toggle('is-selected', input.checked);
                    }
                });
            }
            if (promoCountry) {
                promoCountry.value = country;
            }
            if (promoRegion) {
                promoRegion.value = region;
            }
            if (promoZone) {
                promoZone.value = selectedZone ? selectedZone.value : '';
            }

            if (isGhana && selectedZone) {
                shippingAmount.dataset.currencyAmount = String(deliveryFee);
                shippingAmount.textContent = formatCheckoutAmount(deliveryFee, checkoutCurrency);
            } else {
                shippingAmount.removeAttribute('data-currency-amount');
                shippingAmount.textContent = isGhana
                    ? (isGreaterAccra
                        ? 'SELECT DELIVERY ZONE'
                        : (region === '' ? 'DELIVERY FEE TO BE CONFIRMED' : 'PAID ON DELIVERY'))
                    : 'DHL · PAID SEPARATELY';
            }

            checkoutTotal.dataset.currencyAmount = String(total);
            checkoutTotal.textContent = formatCheckoutAmount(total, checkoutCurrency);
            const deliveryDetailsValid = deliveryForm.checkValidity();
            if (dhlSummaryNote) {
                dhlSummaryNote.hidden = isGhana;
            }
            if (dhlShippingNote) {
                dhlShippingNote.hidden = isGhana || !deliveryDetailsValid;
            }
            if (regionalSummaryNote) {
                regionalSummaryNote.hidden = !isGhana || isGreaterAccra || region === '';
            }
            if (regionalShippingNote) {
                regionalShippingNote.hidden = !isGhana || isGreaterAccra || region === '' || !deliveryDetailsValid;
            }
            if (missingGhanaRegionSummaryNote) {
                missingGhanaRegionSummaryNote.hidden = !isGhana || isGreaterAccra || region !== '';
            }
            if (missingGhanaRegionNote) {
                missingGhanaRegionNote.hidden = !isGhana || isGreaterAccra || region !== '' || !deliveryDetailsValid;
            }
        };

        const clearAppliedPromo = function () {
            savedPromoCode.value = '';
            discountAmount.dataset.currencyAmount = '0';
            discountAmount.textContent = formatCheckoutAmount(0, checkoutCurrency);
            discountRow.hidden = true;
            updateCheckoutSummary();
        };

        const showPromoMessage = function (message, type) {
            promoFeedback.className = `checkout-promo-feedback checkout-promo-feedback--${type}`;
            promoFeedback.textContent = message;
            promoFeedback.hidden = false;
        };

        promoInput.addEventListener('input', function () {
            if (promoInput.value.trim().toUpperCase() !== savedPromoCode.value) {
                clearAppliedPromo();
                promoFeedback.hidden = true;
            }
        });

        promoForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (applyButton.disabled) {
                return;
            }

            applyButton.disabled = true;
            try {
                const response = await fetch(promoForm.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    body: new FormData(promoForm),
                });
                const result = await response.json();
                if (!response.ok || typeof result.ok !== 'boolean') {
                    throw new Error(result.message || 'The promo code could not be checked. Please try again.');
                }

                if (!result.ok) {
                    clearAppliedPromo();
                    showPromoMessage(result.message, 'error');
                    return;
                }

                savedPromoCode.value = result.promo_code;
                promoInput.value = result.promo_code;
                discountAmount.dataset.currencyAmount = String(result.discount);
                discountAmount.textContent = result.discount_display;
                discountRow.hidden = false;
                updateCheckoutSummary();
                showPromoMessage(result.message, 'success');
            } catch (error) {
                console.error('INRI promo code validation failed:', error);
                clearAppliedPromo();
                showPromoMessage(error.message || 'The promo code could not be checked. Please try again.', 'error');
            } finally {
                applyButton.disabled = false;
            }
        });

        document.addEventListener('inri:currencychange', function (event) {
            const currency = event.detail;
            if (!currency || !Number.isFinite(Number(currency.rate))) {
                return;
            }
            checkoutCurrency = currency;

            [discountAmount, shippingAmount, checkoutTotal].forEach(function (amount) {
                const value = Number(amount.dataset.currencyAmount);
                if (Number.isFinite(value)) {
                    amount.textContent = formatCheckoutAmount(value, currency);
                }
            });
            if (giftAmount) {
                const giftValue = Number(giftAmount.dataset.currencyAmount);
                if (Number.isFinite(giftValue)) {
                    giftAmount.textContent = '− ' + formatCheckoutAmount(giftValue, currency);
                }
            }
        });

        const showGiftMessage = function (message, type) {
            if (giftFeedback) {
                giftFeedback.className = `checkout-promo-feedback checkout-promo-feedback--${type}`;
                giftFeedback.textContent = message;
                giftFeedback.hidden = false;
            }
        };
        const setGiftCard = function (code, balance) {
            if (appliedGiftCard) {
                appliedGiftCard.value = code;
            }
            if (giftRow) {
                giftRow.dataset.giftCardBalance = String(balance);
                giftRow.hidden = code === '';
            }
            if (giftCodeLabel) {
                giftCodeLabel.textContent = code;
            }
            updateCheckoutSummary();
        };
        const sendGiftCardForm = async function (form) {
            const button = form.querySelector('button[type="submit"]');
            if (button) {
                button.disabled = true;
            }
            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    body: new FormData(form),
                });
                const result = await response.json();
                if (typeof result.ok !== 'boolean') {
                    throw new Error('The gift card could not be checked. Please try again.');
                }
                if (!result.ok) {
                    setGiftCard('', 0);
                    showGiftMessage(result.message, 'error');
                    return;
                }
                setGiftCard(result.gift_card_code || '', Number(result.balance) || 0);
                const giftInput = giftForm ? giftForm.querySelector('[name="gift_card_code"]') : null;
                if (giftInput) {
                    giftInput.value = result.gift_card_code || '';
                }
                if (result.gift_card_code) {
                    showGiftMessage(result.message, 'success');
                } else if (giftFeedback) {
                    giftFeedback.hidden = true;
                }
            } catch (error) {
                console.error('INRI gift card check failed:', error);
                showGiftMessage(error.message || 'The gift card could not be checked. Please try again.', 'error');
            } finally {
                if (button) {
                    button.disabled = false;
                }
            }
        };
        if (giftForm) {
            giftForm.addEventListener('submit', function (event) {
                event.preventDefault();
                sendGiftCardForm(giftForm);
            });
        }
        if (giftRemoveForm) {
            giftRemoveForm.addEventListener('submit', function (event) {
                event.preventDefault();
                sendGiftCardForm(giftRemoveForm);
            });
        }

        regionGhana.addEventListener('change', updateCheckoutSummary);
        regionInternational.addEventListener('input', updateCheckoutSummary);
        zoneInputs.forEach(function (input) {
            input.addEventListener('change', function () {
                zoneInputs.forEach(function (zoneInput) {
                    const option = zoneInput.closest('.checkout-zone-option');
                    if (option) {
                        option.classList.toggle('is-selected', zoneInput.checked);
                    }
                });
                updateCheckoutSummary();
            });
        });
        deliveryForm.addEventListener('input', updateCheckoutSummary);
        deliveryForm.addEventListener('change', updateCheckoutSummary);

        const saveCheckoutButton = deliveryForm.querySelector('[data-save-checkout]');
        const saveFeedback = deliveryForm.querySelector('[data-delivery-save-feedback]');
        if (saveCheckoutButton && saveFeedback) {
            deliveryForm.addEventListener('submit', async function (event) {
                if (event.submitter !== saveCheckoutButton) {
                    return;
                }

                event.preventDefault();
                saveCheckoutButton.disabled = true;
                saveFeedback.hidden = true;
                try {
                    const response = await fetch(saveCheckoutButton.formAction, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json' },
                        body: new FormData(deliveryForm),
                    });
                    const result = await response.json();
                    if (!response.ok || typeof result.ok !== 'boolean') {
                        throw new Error(result.message || 'Your delivery details could not be saved.');
                    }

                    saveFeedback.textContent = result.message;
                    saveFeedback.className = result.ok
                        ? 'checkout-save-feedback checkout-save-feedback--success'
                        : 'checkout-save-feedback checkout-save-feedback--error';
                    saveFeedback.hidden = false;
                } catch (error) {
                    console.error('INRI checkout delivery save failed:', error);
                    saveFeedback.textContent = error.message || 'Your delivery details could not be saved.';
                    saveFeedback.className = 'checkout-save-feedback checkout-save-feedback--error';
                    saveFeedback.hidden = false;
                } finally {
                    saveCheckoutButton.disabled = false;
                }
            });
        }
        updateCheckoutSummary();
    }

    const savedAddressSelect = document.querySelector('[data-saved-address-select]');
    if (savedAddressSelect) {
        const deliveryForm = document.querySelector('#checkout-delivery-form');
        const getField = function (name) {
            return deliveryForm ? deliveryForm.elements.namedItem(name) : null;
        };
        const setFieldValue = function (name, value) {
            if (name === 'region') {
                return;
            }
            const field = getField(name);
            if (field) {
                field.value = value;
            }
        };
        const setRegionValue = function (value) {
            const countryField = getField('country');
            const regionSelect = deliveryForm ? deliveryForm.querySelector('[data-region-ghana]') : null;
            const regionInput = deliveryForm ? deliveryForm.querySelector('[data-region-international]') : null;
            if (!countryField || !regionSelect || !regionInput) {
                return;
            }

            if (countryField.value === 'Ghana') {
                const normalizedValue = value === 'Greater Accra Region' ? 'Greater Accra' : value;
                regionSelect.value = Array.from(regionSelect.options).some(function (option) {
                    return option.value === normalizedValue;
                }) ? normalizedValue : '';
                regionInput.value = '';
                regionSelect.dispatchEvent(new Event('change', { bubbles: true }));
            } else {
                regionInput.value = value;
                regionSelect.value = '';
                regionInput.dispatchEvent(new Event('input', { bubbles: true }));
            }
        };

        savedAddressSelect.addEventListener('change', function () {
            const selectedAddress = savedAddressSelect.options[savedAddressSelect.selectedIndex];
            if (!selectedAddress || !selectedAddress.value) {
                setFieldValue('first_name', '');
                setFieldValue('last_name', '');
                setFieldValue('country', 'Ghana');
                setFieldValue('address', '');
                setFieldValue('apartment', '');
                setFieldValue('phone_country_code', '+233');
                setFieldValue('phone_number', '');
                const countryField = getField('country');
                if (countryField) {
                    countryField.dispatchEvent(new Event('change', { bubbles: true }));
                }
                setRegionValue('');
                const saveAddress = getField('save_address');
                if (saveAddress) {
                    saveAddress.checked = false;
                }
                return;
            }

            setFieldValue('first_name', selectedAddress.dataset.firstName || '');
            setFieldValue('last_name', selectedAddress.dataset.lastName || '');
            setFieldValue('country', selectedAddress.dataset.country || 'Ghana');
            setFieldValue('address', selectedAddress.dataset.address || '');
            setFieldValue('apartment', selectedAddress.dataset.apartment || '');
            const countryField = getField('country');
            if (countryField) {
                countryField.dispatchEvent(new Event('change', { bubbles: true }));
            }
            setRegionValue(selectedAddress.dataset.region || '');
            const phone = selectedAddress.dataset.phone || '';
            const phonePrefixSelect = getField('phone_country_code');
            const phonePrefix = phonePrefixSelect
                ? Array.from(phonePrefixSelect.options).map(function (option) { return option.value; })
                    .find(function (prefix) { return phone.indexOf(prefix) === 0; })
                : null;
            if (phonePrefix) {
                setFieldValue('phone_country_code', phonePrefix);
                setFieldValue('phone_number', phone.slice(phonePrefix.length).trim());
            } else {
                setFieldValue('phone_country_code', '+233');
                setFieldValue('phone_number', phone);
            }
            const saveAddress = getField('save_address');
            if (saveAddress) {
                saveAddress.checked = false;
            }
        });
    }

    const addressFormToggle = document.querySelector('[data-address-form-toggle]');
    if (addressFormToggle) {
        const addressForm = document.querySelector('#add-address');
        addressFormToggle.addEventListener('click', function () {
            if (!addressForm) {
                return;
            }
            addressForm.open = true;
            addressFormToggle.setAttribute('aria-expanded', 'true');
            addressForm.scrollIntoView({ block: 'center', behavior: 'smooth' });
            const firstInput = addressForm.querySelector('input:not([type="hidden"])');
            if (firstInput) {
                firstInput.focus();
            }
        });

        if (addressForm) {
            addressForm.addEventListener('toggle', function () {
                addressFormToggle.setAttribute('aria-expanded', String(addressForm.open));
            });
        }
    }

    const menuToggle = document.querySelector('.menu-toggle');
    const mobileMenu = document.querySelector('.mobile-menu');
    const searchDialog = document.querySelector('#search-dialog');
    const searchToggle = document.querySelector('.search-toggle');
    const closeSearch = document.querySelector('.dialog-close');
    const searchInput = document.querySelector('#site-search');
    const passwordToggles = document.querySelectorAll('.password-toggle');

    if (menuToggle && mobileMenu) {
        menuToggle.addEventListener('click', function () {
            const isExpanded = menuToggle.getAttribute('aria-expanded') === 'true';
            menuToggle.setAttribute('aria-expanded', String(!isExpanded));
            menuToggle.setAttribute('aria-label', isExpanded ? 'Open menu' : 'Close menu');
            mobileMenu.hidden = isExpanded;
        });

        mobileMenu.addEventListener('click', function (event) {
            if (event.target.closest('a')) {
                mobileMenu.hidden = true;
                menuToggle.setAttribute('aria-expanded', 'false');
                menuToggle.setAttribute('aria-label', 'Open menu');
            }
        });
    }

    if (searchToggle && searchDialog && typeof searchDialog.showModal === 'function') {
        searchToggle.addEventListener('click', function () {
            searchDialog.showModal();
            if (searchInput) {
                searchInput.focus();
            }
        });

        if (closeSearch) {
            closeSearch.addEventListener('click', function () {
                searchDialog.close();
            });
        }

        searchDialog.addEventListener('click', function (event) {
            if (event.target === searchDialog) {
                searchDialog.close();
            }
        });
    }

    passwordToggles.forEach(function (toggle) {
        toggle.addEventListener('click', function () {
            const password = document.getElementById(toggle.getAttribute('aria-controls'));
            if (!password) {
                return;
            }

            const showPassword = password.type === 'password';
            password.type = showPassword ? 'text' : 'password';
            toggle.setAttribute('aria-label', showPassword ? 'Hide password' : 'Show password');
        });
    });

    const passwordPolicyForms = document.querySelectorAll('[data-password-policy-form]');
    passwordPolicyForms.forEach(function (form) {
        const passwordInput = form.querySelector('[data-password-input]');
        const confirmInput = form.querySelector('[data-password-confirm]');
        const strengthIndicator = form.querySelector('[data-password-strength]');
        const passwordFeedback = form.querySelector('[data-password-feedback]');
        const confirmFeedback = form.querySelector('[data-password-confirm-feedback]');
        const requirementItems = form.querySelectorAll('[data-password-rule]');

        if (!passwordInput || !confirmInput) {
            return;
        }

        const requirementMessages = {
            length: 'Use 8 to 64 characters',
            lowercase: 'add a lowercase letter',
            uppercase: 'add an uppercase letter',
            number: 'add a number',
            special: 'add a special character',
            mixed: 'do not use only letters or only numbers',
            spaces: 'remove spaces',
            characters: 'use only English letters, numbers and keyboard symbols',
        };
        const checkPassword = function () {
            const password = passwordInput.value;
            const passwordBytes = new TextEncoder().encode(password).length;
            const checks = {
                length: passwordBytes >= 8 && passwordBytes <= 64,
                lowercase: /[a-z]/.test(password),
                uppercase: /[A-Z]/.test(password),
                number: /[0-9]/.test(password),
                special: /[!-\/:-@[-`{-~]/.test(password),
                mixed: password !== '' && !(/^[0-9]+$/.test(password) || /^[A-Za-z]+$/.test(password)),
                spaces: !/\s/.test(password),
                characters: password === '' || /^[\x21-\x7E]+$/.test(password.replace(/\s/g, '!')),
            };
            const failedRules = Object.keys(checks).filter(function (rule) {
                return !checks[rule];
            });
            const passwordIsValid = failedRules.length === 0;
            const passedCount = Object.keys(checks).length - failedRules.length;
            let strength = 'weak';
            if (passwordIsValid) {
                strength = 'strong';
            } else if (checks.length && checks.spaces && passedCount >= 4) {
                strength = 'medium';
            }

            requirementItems.forEach(function (item) {
                const rule = item.dataset.passwordRule;
                const satisfied = Boolean(checks[rule]);
                item.classList.toggle('is-satisfied', satisfied);
                item.classList.toggle('is-unsatisfied', !satisfied);
            });
            if (strengthIndicator) {
                strengthIndicator.dataset.strength = strength;
                strengthIndicator.textContent = 'Password strength: ' + strength.charAt(0).toUpperCase() + strength.slice(1);
            }
            if (passwordFeedback) {
                passwordFeedback.textContent = passwordIsValid
                    ? 'Password meets all requirements.'
                    : (password === ''
                        ? 'Enter a password that meets these requirements.'
                        : 'Please ' + failedRules.map(function (rule) {
                            return requirementMessages[rule];
                        }).join(', ') + '.');
            }

            const confirmation = confirmInput.value;
            const confirmationIsValid = confirmation !== '' && confirmation === password;
            if (confirmFeedback) {
                confirmFeedback.textContent = confirmation === ''
                    ? (password === '' ? '' : 'Re-enter your password to confirm it.')
                    : (confirmationIsValid ? 'Passwords match.' : 'Passwords do not match.');
                confirmFeedback.classList.toggle('is-error', confirmation !== '' && !confirmationIsValid);
                confirmFeedback.classList.toggle('is-success', confirmationIsValid);
            }
            confirmInput.setAttribute('aria-invalid', String(confirmation !== '' && !confirmationIsValid));

            return {
                passwordIsValid: passwordIsValid,
                isValid: passwordIsValid && confirmationIsValid,
            };
        };

        passwordInput.addEventListener('input', checkPassword);
        confirmInput.addEventListener('input', checkPassword);
        form.addEventListener('submit', function (event) {
            const result = checkPassword();
            if (!result.isValid) {
                event.preventDefault();
                (result.passwordIsValid ? confirmInput : passwordInput).focus();
            }
        });
        checkPassword();
    });

    // Field-by-field checks before submitting, so nothing typed is lost to a page reload.
    document.querySelectorAll('[data-inline-validate]').forEach(function (form) {
        const fields = Array.from(form.querySelectorAll('input[data-error-required], input[data-error-format]'));
        const fieldMessage = function (input) {
            const value = input.value.trim();
            if (value === '') {
                return input.hasAttribute('required') ? (input.dataset.errorRequired || 'This field is required.') : '';
            }
            if (input.type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value)) {
                return input.dataset.errorFormat || 'Enter a valid email address.';
            }
            if (input.dataset.validate === 'phone' && !/^\+?[0-9(][0-9 ()-]{5,28}$/.test(value)) {
                return input.dataset.errorFormat || 'Enter a valid phone number.';
            }
            return '';
        };
        const showFieldState = function (input) {
            const message = fieldMessage(input);
            const errorElement = form.querySelector('[data-field-error="' + input.name + '"]');
            input.setAttribute('aria-invalid', message === '' ? 'false' : 'true');
            input.classList.toggle('is-invalid', message !== '');
            if (errorElement) {
                errorElement.textContent = message;
                errorElement.hidden = message === '';
                if (message !== '') {
                    input.setAttribute('aria-describedby', errorElement.id);
                }
            }
            return message === '';
        };

        fields.forEach(function (input) {
            if (input.getAttribute('aria-invalid') === 'true') {
                input.classList.add('is-invalid');
            }
            input.addEventListener('blur', function () {
                if (input.value.trim() !== '' || input.classList.contains('is-invalid')) {
                    showFieldState(input);
                }
            });
            input.addEventListener('input', function () {
                if (input.classList.contains('is-invalid')) {
                    showFieldState(input);
                }
            });
        });

        form.addEventListener('submit', function (event) {
            const invalid = fields.filter(function (input) {
                return !showFieldState(input);
            });
            if (invalid.length > 0) {
                event.preventDefault();
                invalid[0].focus();
            }
        });
    });

    const catalogSearch = document.querySelector('[data-catalog-search]');
    if (catalogSearch) {
        const catalog = catalogSearch.closest('.shop-catalog');
        const productGrid = catalog ? catalog.querySelector('[data-product-grid]') : null;
        const productCards = productGrid
            ? Array.from(productGrid.querySelectorAll('[data-search-text]'))
            : [];
        const resultCount = catalog ? catalog.querySelector('.catalog-count') : null;
        const emptyState = catalog ? catalog.querySelector('[data-catalog-empty]') : null;

        if (productGrid) {
            const updateCatalogResults = function () {
                const query = catalogSearch.value.trim().toLowerCase();
                let visibleCount = 0;

                productCards.forEach(function (card) {
                    const searchText = (card.dataset.searchText || '').toLowerCase();
                    const matches = searchText.includes(query);
                    card.classList.toggle('is-search-hidden', !matches);
                    if (matches) {
                        visibleCount += 1;
                    }
                });

                productGrid.classList.toggle('is-search-empty', visibleCount === 0);
                if (resultCount) {
                    resultCount.textContent = query
                        ? `${visibleCount} RESULT${visibleCount === 1 ? '' : 'S'} FOR “${catalogSearch.value.trim()}”`
                        : `${visibleCount} PIECE${visibleCount === 1 ? '' : 'S'}`;
                }
                if (emptyState) {
                    emptyState.classList.toggle('is-search-hidden', visibleCount !== 0);
                }
            };

            catalogSearch.addEventListener('input', updateCatalogResults);
            catalogSearch.addEventListener('search', updateCatalogResults);
        }
    }

    document.querySelectorAll('[data-gallery-delete]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            const message = form.dataset.confirmMessage || 'Remove this gallery item?';
            if (!window.confirm(message)) {
                event.preventDefault();
            }
        });
    });

    const productSearch = document.querySelector('[data-product-admin-search]');
    if (productSearch) {
        const productItems = Array.from(document.querySelectorAll('[data-product-admin-item]'));
        const resultCount = document.querySelector('[data-product-result-count]');
        const noResults = document.querySelector('[data-product-admin-no-results]');
        const updateProductResults = function () {
            const query = productSearch.value.trim().toLowerCase();
            let visibleCount = 0;

            productItems.forEach(function (item) {
                const matches = item.dataset.searchText.includes(query) || item.hasAttribute('data-scroll-target');
                item.hidden = !matches;
                item.classList.toggle('is-filtered-out', !matches);
                if (matches) {
                    visibleCount += 1;
                }
            });

            if (resultCount) {
                resultCount.textContent = `${visibleCount} ${visibleCount === 1 ? 'product' : 'products'}`;
            }
            if (noResults) {
                noResults.hidden = visibleCount !== 0;
            }
            document.querySelectorAll('[data-product-catalog-query]').forEach(function (input) {
                input.value = productSearch.value;
            });
        };

        productSearch.addEventListener('input', updateProductResults);
        productSearch.addEventListener('search', updateProductResults);
        updateProductResults();
    }

    const productToEdit = document.querySelector('[data-scroll-target]');
    if (productToEdit) {
        productToEdit.scrollIntoView({ block: 'center' });
    }

    const showWishlistFeedback = function (form, response) {
        const main = form.closest('main');
        if (!main) {
            return;
        }

        let feedback = main.querySelector('.wishlist-feedback');
        if (!feedback) {
            feedback = document.createElement('p');
            feedback.className = 'wishlist-feedback';
            feedback.setAttribute('role', 'status');
            const catalog = main.querySelector('.shop-catalog');
            main.insertBefore(feedback, catalog || null);
        }
        feedback.className = `wishlist-feedback wishlist-feedback--${response.type}`;
        feedback.textContent = response.message;
    };

    const updateWishlistEmptyState = function (catalog) {
        const grid = catalog.querySelector('.product-grid');
        if (!grid || grid.children.length > 0) {
            return;
        }

        const message = document.createElement('div');
        message.className = 'catalog-message';
        const heading = document.createElement('h2');
        heading.textContent = 'YOUR WISHLIST IS EMPTY';
        const description = document.createElement('p');
        description.textContent = 'Save a piece from the shop and it will appear here during this browsing session.';
        const link = document.createElement('a');
        link.className = 'shop-reset-link';
        link.href = catalog.dataset.wishlistEmptyUrl;
        link.textContent = 'DISCOVER THE COLLECTION';
        message.append(heading, description, link);
        grid.replaceWith(message);
    };

    document.addEventListener('submit', async function (event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.matches('.wishlist-form, .product-add-form')) {
            return;
        }

        event.preventDefault();
        if (form.dataset.requestPending === 'true') {
            return;
        }

        form.dataset.requestPending = 'true';
        const submitButton = form.querySelector('button[type="submit"]');
        if (submitButton) {
            submitButton.disabled = true;
        }

        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                body: new FormData(form),
            });
            const result = await response.json();
            if (!response.ok || typeof result.ok !== 'boolean') {
                throw new Error(result.message || 'The request could not be completed. Please try again.');
            }

            if (form.matches('.wishlist-form')) {
                const button = form.querySelector('.wishlist-toggle');
                const action = form.querySelector('input[name="action"]');
                const isSaved = Boolean(result.isInWishlist);
                const productName = form.dataset.productName || 'piece';
                const label = isSaved
                    ? `Remove ${productName} from wishlist`
                    : `Add ${productName} to wishlist`;
                action.value = isSaved ? 'remove' : 'add';
                button.setAttribute('aria-pressed', String(isSaved));
                button.setAttribute('aria-label', label);
                button.title = label;
                showWishlistFeedback(form, result);
                const wishlistCatalog = form.closest('[data-wishlist-empty-url]');
                if (result.ok && !isSaved && wishlistCatalog) {
                    const card = form.closest('.product-card');
                    if (card) {
                        card.remove();
                    }
                    updateWishlistEmptyState(wishlistCatalog);
                }
            } else {
                let feedback = form.parentElement.querySelector('[data-cart-feedback]');
                if (!feedback) {
                    feedback = document.createElement('p');
                    feedback.className = 'cart-feedback';
                    feedback.setAttribute('role', 'status');
                    feedback.dataset.cartFeedback = '';
                    form.parentElement.insertBefore(feedback, form);
                }
                feedback.className = `cart-feedback cart-feedback--${result.type}`;
                feedback.textContent = result.message;
                if (result.ok && submitButton) {
                    submitButton.textContent = 'ADDED TO BAG';
                }
            }
        } catch (error) {
            console.error('INRI form submission failed:', error);
            if (form.matches('.wishlist-form')) {
                showWishlistFeedback(form, {
                    message: error.message || 'The request could not be completed. Please try again.',
                    type: 'error',
                });
            } else {
                let feedback = form.parentElement.querySelector('[data-cart-feedback]');
                if (!feedback) {
                    feedback = document.createElement('p');
                    feedback.setAttribute('role', 'status');
                    feedback.dataset.cartFeedback = '';
                    form.parentElement.insertBefore(feedback, form);
                }
                feedback.className = 'cart-feedback cart-feedback--error';
                feedback.textContent = error.message || 'The request could not be completed. Please try again.';
            }
        } finally {
            form.dataset.requestPending = 'false';
            if (submitButton) {
                submitButton.disabled = false;
            }
        }
    });

    const pageLoader = document.querySelector('[data-page-loader]');
    let loaderShownAt = 0;
    let loaderDisplayTimer = 0;
    let loaderHideTimer = 0;
    let loaderHasShown = false;
    const showPageLoader = function () {
        loaderDisplayTimer = 0;
        if (!pageLoader || loaderHasShown) {
            return;
        }

        loaderShownAt = performance.now();
        loaderHasShown = true;
        document.body.classList.remove('page-is-loaded');
        document.body.classList.add('page-is-loading');
        pageLoader.setAttribute('aria-hidden', 'false');
    };
    const schedulePageLoader = function () {
        if (!pageLoader || loaderHasShown || loaderDisplayTimer) {
            return;
        }

        loaderDisplayTimer = window.setTimeout(showPageLoader, 500);
    };
    const scheduleNavigationLoader = function (event) {
        schedulePageLoader();
        window.setTimeout(function () {
            if (event.defaultPrevented && loaderDisplayTimer) {
                window.clearTimeout(loaderDisplayTimer);
                loaderDisplayTimer = 0;
            }
        }, 0);
    };
    const hidePageLoader = function () {
        if (!pageLoader) {
            return;
        }

        if (loaderDisplayTimer) {
            window.clearTimeout(loaderDisplayTimer);
            loaderDisplayTimer = 0;
        }
        if (!loaderHasShown) {
            document.body.classList.remove('page-is-loading');
            document.body.classList.add('page-is-loaded');
            pageLoader.setAttribute('aria-hidden', 'true');
            return;
        }

        const minimumDisplayTime = 620;
        const remainingTime = Math.max(0, minimumDisplayTime - (performance.now() - loaderShownAt));
        loaderHideTimer = window.setTimeout(function () {
            loaderHideTimer = 0;
            document.body.classList.remove('page-is-loading');
            document.body.classList.add('page-is-loaded');
            pageLoader.setAttribute('aria-hidden', 'true');
            loaderHasShown = false;
        }, remainingTime);
    };

    if (isSoftSwap) {
        // Page content was swapped in place: there is nothing left to load.
        hidePageLoader();
    } else {
        schedulePageLoader();
        window.addEventListener('load', hidePageLoader, { once: true });
    }
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            window.clearTimeout(loaderDisplayTimer);
            window.clearTimeout(loaderHideTimer);
            loaderDisplayTimer = 0;
            loaderHideTimer = 0;
            loaderHasShown = false;
            document.body.classList.remove('page-is-loading');
            document.body.classList.add('page-is-loaded');
            if (pageLoader) {
                pageLoader.setAttribute('aria-hidden', 'true');
            }
        }
    });

    document.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const target = event.target;
        const link = target instanceof Element ? target.closest('a[href]') : null;
        if (!link || link.hasAttribute('download') || (link.target && link.target !== '_self')) {
            return;
        }

        const destination = new URL(link.href, window.location.href);
        if (destination.origin !== window.location.origin) {
            return;
        }
        if (
            destination.pathname === window.location.pathname
            && destination.search === window.location.search
            && destination.hash !== ''
        ) {
            return;
        }

        scheduleNavigationLoader(event);
    });

    document.addEventListener('submit', function (event) {
        if (event.defaultPrevented) {
            return;
        }

        scheduleNavigationLoader(event);
    });
};

/*
 * Smooth saving: ordinary forms (admin pages, account, newsletter, gift card
 * balance…) are sent in the background. The new page is swapped in where you
 * are, with no full reload, no jump to the top, and what you typed in the
 * other forms is kept. Forms that leave the site (Paystack, Google) or sign you
 * in or out still load normally.
 */
(function () {
    let pageListeners = [];
    let shownPage = window.location.pathname + window.location.search;

    // Run the page set-up, remembering every document/window listener it adds
    // so they can be removed before the next swap (nothing ever runs twice).
    const runPageSetup = function (isSoftSwap) {
        pageListeners.forEach(function (entry) {
            entry[0].removeEventListener(entry[1], entry[2], entry[3]);
        });
        pageListeners = [];
        const targets = [document, window];
        targets.forEach(function (target) {
            const original = EventTarget.prototype.addEventListener;
            target.addEventListener = function (type, listener, options) {
                pageListeners.push([target, type, listener, options]);
                return original.call(target, type, listener, options);
            };
        });
        try {
            inriInitPage(isSoftSwap);
        } finally {
            targets.forEach(function (target) {
                delete target.addEventListener;
            });
        }
    };

    document.addEventListener('DOMContentLoaded', function () {
        runPageSetup(false);
    });

    if (!window.fetch || !window.FormData || !window.DOMParser || !window.history || !window.history.pushState) {
        return;
    }

    // These go to Paystack or Google, or change who is signed in: load normally.
    const fullLoadActions = [
        'login_action.php', 'register_action.php', 'logout.php',
        'google_login_action.php', 'google_callback_action.php',
        'complete_password_reset_action.php', 'request_password_reset_action.php',
        'gift_card_purchase_action.php', 'place_order_action.php',
        'process_payment_action.php', 'save_checkout_action.php',
    ];
    // Pages with their own extra scripts (cart, checkout) load normally.
    const extraScripts = 'script[src*="cart.js"], script[src*="delivery_notice.js"]';
    const errorSelector = '.admin-message--error, .account-message--error, .cart-feedback--error, .auth-message--error';
    const messageSelector = '.admin-message, .account-message, .cart-feedback, .auth-message';

    const canSendInBackground = function (form, submitter) {
        const method = ((submitter && submitter.getAttribute('formmethod')) || form.getAttribute('method') || 'get').toLowerCase();
        if (method !== 'post' || form.hasAttribute('data-full-load')) {
            return false;
        }
        const target = (submitter && submitter.getAttribute('formtarget')) || form.getAttribute('target') || '';
        if (target !== '' && target !== '_self') {
            return false;
        }
        if (document.querySelector(extraScripts)) {
            return false;
        }
        let action;
        try {
            action = new URL((submitter && submitter.getAttribute('formaction')) || form.action || window.location.href, window.location.href);
        } catch (error) {
            return false;
        }
        if (action.origin !== window.location.origin) {
            return false;
        }
        const file = action.pathname.split('/').pop();
        return fullLoadActions.indexOf(file) === -1;
    };

    // A form is recognised on the new page by where it posts and its hidden ids.
    const formKeys = function (root) {
        const seen = {};
        return Array.prototype.map.call(root.querySelectorAll('form'), function (form) {
            const hidden = Array.prototype.filter.call(form.querySelectorAll('input[type="hidden"]'), function (input) {
                return input.name && input.name !== 'csrf_token';
            }).map(function (input) {
                return input.name + '=' + input.value;
            }).join('&');
            const base = (form.getAttribute('action') || '') + '|' + (form.getAttribute('data-keep-draft') || '') + '|' + hidden;
            seen[base] = (seen[base] || 0) + 1;
            return { form: form, key: base + '#' + seen[base] };
        });
    };
    const editableFields = function (form) {
        return Array.prototype.filter.call(form.elements, function (field) {
            return field.name && ['hidden', 'file', 'submit', 'button', 'reset', 'password', 'image'].indexOf(field.type) === -1;
        });
    };
    const fieldState = function (field) {
        if (field.type === 'checkbox' || field.type === 'radio') {
            return { now: field.checked ? field.value : null, start: field.defaultChecked ? field.value : null };
        }
        if (field.tagName === 'SELECT') {
            const startOption = Array.prototype.find.call(field.options, function (option) { return option.defaultSelected; })
                || field.options[0];
            return { now: field.value, start: startOption ? startOption.value : '' };
        }
        return { now: field.value, start: field.defaultValue };
    };
    // Remember only what was changed and not yet saved.
    const collectTyping = function (skipForm) {
        const typed = {};
        formKeys(document).forEach(function (entry) {
            if (entry.form === skipForm) {
                return;
            }
            const changes = [];
            const counter = {};
            editableFields(entry.form).forEach(function (field) {
                counter[field.name] = (counter[field.name] || 0) + 1;
                const state = fieldState(field);
                if (state.now !== state.start) {
                    changes.push({ name: field.name, index: counter[field.name], start: state.start, now: state.now, value: field.value, checked: field.checked });
                }
            });
            if (changes.length > 0) {
                typed[entry.key] = changes;
            }
        });
        return typed;
    };
    // Put it back, but only where the page still shows the same starting value.
    const restoreTyping = function (typed) {
        formKeys(document).forEach(function (entry) {
            const changes = typed[entry.key];
            if (!changes) {
                return;
            }
            const counter = {};
            editableFields(entry.form).forEach(function (field) {
                counter[field.name] = (counter[field.name] || 0) + 1;
                changes.forEach(function (change) {
                    if (change.name !== field.name) {
                        return;
                    }
                    if (field.type === 'checkbox' || field.type === 'radio') {
                        if (change.index === counter[field.name] && fieldState(field).start === change.start) {
                            field.checked = change.checked;
                        }
                        return;
                    }
                    if (change.index === counter[field.name] && fieldState(field).start === change.start) {
                        field.value = change.value;
                        field.dispatchEvent(new Event('input', { bubbles: true }));
                        field.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                });
            });
        });
    };

    let toastTimer = 0;
    const showToast = function (text, type) {
        let toast = document.querySelector('[data-soft-toast]');
        if (!toast) {
            toast = document.createElement('div');
            toast.setAttribute('data-soft-toast', '');
            toast.setAttribute('role', 'status');
            toast.setAttribute('aria-live', 'polite');
            document.body.appendChild(toast);
        }
        window.clearTimeout(toastTimer);
        toast.className = 'soft-toast soft-toast--' + (type === 'error' ? 'error' : 'success');
        toast.textContent = (type === 'error' ? '' : '✓ ') + text;
        toast.hidden = false;
        window.requestAnimationFrame(function () {
            toast.classList.add('is-visible');
        });
        toastTimer = window.setTimeout(function () {
            toast.classList.remove('is-visible');
        }, type === 'error' ? 7000 : 4500);
    };
    const isOnScreen = function (element) {
        const box = element.getBoundingClientRect();
        return box.bottom > 0 && box.top < window.innerHeight && box.width > 0;
    };

    const setBusy = function (form, busy) {
        if (busy) {
            form.setAttribute('aria-busy', 'true');
        } else {
            form.removeAttribute('aria-busy');
        }
        form.classList.toggle('is-soft-saving', busy);
        document.documentElement.classList.toggle('is-soft-saving', busy);
        Array.prototype.forEach.call(form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]'), function (button) {
            button.disabled = busy;
        });
    };

    const sendInBackground = async function (form, submitter) {
        const body = new FormData(form);
        if (submitter && submitter.name) {
            body.append(submitter.name, submitter.value);
        }
        const actionUrl = (submitter && submitter.getAttribute('formaction')) || form.action || window.location.href;
        const typing = collectTyping(form);
        const submittedTyping = collectTyping(null);
        const submitterText = submitter ? submitter.textContent : '';
        setBusy(form, true);

        let response;
        let html = '';
        try {
            response = await fetch(actionUrl, {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { Accept: 'text/html,application/xhtml+xml' },
            });
            html = await response.text();
        } catch (error) {
            setBusy(form, false);
            delete form.dataset.submitting;
            if (submitter && submitter.tagName === 'BUTTON') {
                submitter.textContent = submitterText;
            }
            showToast('Could not reach the server. Check your connection and try again — nothing you typed was lost.', 'error');
            return;
        }

        const finalUrl = new URL(response.url || window.location.href, window.location.href);
        const type = response.headers.get('Content-Type') || '';
        const page = type.indexOf('text/html') !== -1 ? new DOMParser().parseFromString(html, 'text/html') : null;
        if (!page || !page.body || page.body.children.length === 0 || page.querySelector(extraScripts)) {
            // Not a normal page (or one with its own scripts): just open it.
            window.location.assign(finalUrl.href);
            return;
        }

        const samePage = finalUrl.pathname === window.location.pathname;
        const scrollX = window.scrollX;
        const scrollY = window.scrollY;
        const failed = page.querySelector(errorSelector) !== null;

        if (page.title) {
            document.title = page.title;
        }
        document.documentElement.replaceChild(document.adoptNode(page.body), document.body);
        document.documentElement.classList.remove('is-soft-saving');
        shownPage = finalUrl.pathname + finalUrl.search;

        if (samePage) {
            window.history.replaceState({ inriSoft: true }, '', finalUrl.pathname + finalUrl.search + window.location.hash);
            window.scrollTo(scrollX, scrollY);
        } else {
            window.history.pushState({ inriSoft: true }, '', finalUrl.pathname + finalUrl.search);
            window.scrollTo(0, 0);
        }

        runPageSetup(true);
        restoreTyping(typing);
        if (failed) {
            // Saving failed: keep what was typed in the form that was sent too.
            restoreTyping(submittedTyping);
        }
        if (samePage) {
            window.scrollTo(scrollX, scrollY);
        }

        const message = document.querySelector(messageSelector);
        if (message && message.textContent.trim() !== '' && !isOnScreen(message)) {
            showToast(message.textContent.trim(), /--error\b/.test(message.className) ? 'error' : 'success');
        }
    };

    // Listening on window means every page script (wishlist, cart, confirm
    // boxes, the courier form…) has already had its say and can cancel first.
    window.addEventListener('submit', function (event) {
        const form = event.target;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement)) {
            return;
        }
        const submitter = event.submitter || null;
        if (!canSendInBackground(form, submitter)) {
            return;
        }
        event.preventDefault();
        if (form.classList.contains('is-soft-saving')) {
            return;
        }
        sendInBackground(form, submitter);
    });

    // Back/forward after a swap: if the address now points at another page
    // than the one on screen, load it properly. (# links on the page are ignored.)
    window.addEventListener('popstate', function () {
        if (window.location.pathname + window.location.search !== shownPage) {
            window.location.reload();
        }
    });
})();
