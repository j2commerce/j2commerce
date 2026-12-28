/**
 * @package     J2Commerce
 * @subpackage  Plugin.J2Commerce.PaymentPaypal
 *
 * @copyright   Copyright (C) 2024-2026 J2Commerce, LLC. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

'use strict';

(function () {
    let sdkLoaded = false;
    let sdkLoading = false;
    let buttonsRendered = false;
    // The store's own refusal (an unavailable voucher, a closed order) is shown as it is. The SDK then
    // reports the same rejection to onError, which must not relabel it as a PayPal problem.
    let storeErrorShown = false;
    let debug = false;
    let observer = null;

    const debugLog = (...args) => {
        if (debug) {
            console.log('[PayPal Debug]', ...args);
        }
    };

    // Mirrors the same data contract the checkout template's generic payment-submit
    // handler reads (default.php) — required only when the box is actually shown.
    const isTermsSatisfied = () => {
        const confirmEl = document.querySelector('.j2commerce-checkout-confirm');

        if (!confirmEl || confirmEl.dataset.showTerms !== '1' || confirmEl.dataset.termsDisplayType !== 'checkbox') {
            return true;
        }

        const tosBox = document.getElementById('tos_check');

        return !!(tosBox && tosBox.checked);
    };

    /**
     * The order is already charged by the time a capture response is read, so a stray
     * PHP notice ahead of the payload must not read as a failed payment. Recovers the
     * JSON object from whatever precedes it; returns null when there is none.
     */
    const parseJsonResponse = (text) => {
        try {
            return JSON.parse(text);
        } catch {
            const start = text.indexOf('{');

            if (start < 1) {
                return null;
            }

            try {
                return JSON.parse(text.slice(start));
            } catch {
                return null;
            }
        }
    };

    const loadPayPalSDK = (sdkUrl) => {
        debugLog('Loading PayPal SDK from:', sdkUrl);
        return new Promise((resolve, reject) => {
            if (typeof paypal !== 'undefined') {
                sdkLoaded = true;
                debugLog('PayPal SDK already loaded');
                resolve();
                return;
            }

            if (sdkLoading) {
                debugLog('PayPal SDK loading in progress, waiting...');
                const checkInterval = setInterval(() => {
                    if (typeof paypal !== 'undefined') {
                        clearInterval(checkInterval);
                        debugLog('PayPal SDK loaded (while waiting)');
                        resolve();
                    }
                }, 100);
                return;
            }

            sdkLoading = true;

            const script = document.createElement('script');
            script.src = sdkUrl;

            script.onload = () => {
                sdkLoaded = true;
                sdkLoading = false;
                debugLog('PayPal SDK loaded successfully');
                resolve();
            };

            script.onerror = (e) => {
                sdkLoading = false;
                console.error('[PayPal] Failed to load SDK:', e);
                reject(new Error(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_BUTTON_LOAD_FAILED')));
            };

            document.head.appendChild(script);
        });
    };

    // The order endpoints and the post-payment redirect must be URLs on this site.
    const sameOriginUrl = (value) => {
        try {
            const url = new URL(String(value || ''), window.location.href);

            return value && url.origin === window.location.origin && /^https?:$/.test(url.protocol) ? url.href : null;
        } catch {
            return null;
        }
    };

    const initializePayPalButtons = (container) => {
        if (!container || container.dataset.paypalInitialized === 'true' || buttonsRendered) {
            debugLog('Skipping init — already initialized');
            return;
        }

        debug = container.dataset.debug === 'true';
        debugLog('Initializing PayPal buttons');

        // Stop observing once we found the container
        if (observer) {
            observer.disconnect();
            observer = null;
        }

        const orderId = container.dataset.orderId;
        const createOrderUrl = sameOriginUrl(container.dataset.createOrderUrl);
        const captureOrderUrl = sameOriginUrl(container.dataset.captureOrderUrl);
        const csrfToken = container.dataset.csrfToken;
        const currency = container.dataset.currency || 'USD';
        const amount = container.dataset.amount;
        const sandbox = container.dataset.sandbox === 'true';
        const clientId = container.dataset.clientId;
        const isSubscription = container.dataset.isSubscription === 'true';

        debugLog('Configuration:', { orderId, currency, amount, sandbox, isSubscription });

        const errorContainer = document.getElementById('paypal-error-message');
        const processingContainer = document.getElementById('paypal-processing-message');

        if (!clientId) {
            console.error('[PayPal] No client ID found in data attributes');
            return;
        }

        const showError = (message) => {
            if (errorContainer) {
                errorContainer.textContent = message;
                errorContainer.classList.remove('d-none');
            }
            if (processingContainer) {
                processingContainer.classList.add('d-none');
            }
        };

        if (!createOrderUrl || !captureOrderUrl) {
            console.error('[PayPal] Checkout endpoints are missing or not on this site');
            showError(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_BUTTON_LOAD_FAILED'));
            return;
        }

        const showProcessing = () => {
            if (processingContainer) {
                processingContainer.classList.remove('d-none');
            }
            if (errorContainer) {
                errorContainer.classList.add('d-none');
            }
        };

        const hideMessages = () => {
            if (errorContainer) {
                errorContainer.classList.add('d-none');
            }
            if (processingContainer) {
                processingContainer.classList.add('d-none');
            }
        };

        const baseUrl = sandbox ? 'https://www.sandbox.paypal.com/sdk/js' : 'https://www.paypal.com/sdk/js';
        // A subscription order only asks the buyer to save PayPal, so the SDK is loaded without a
        // purchase intent; the store charges the order itself once the buyer has approved.
        const sdkUrl = isSubscription
            ? `${baseUrl}?client-id=${encodeURIComponent(clientId)}&components=buttons`
            : `${baseUrl}?client-id=${encodeURIComponent(clientId)}&currency=${encodeURIComponent(currency)}&intent=capture&components=buttons`;

        container.dataset.paypalInitialized = 'true';
        buttonsRendered = true;

        loadPayPalSDK(sdkUrl)
            .then(() => {
                if (typeof paypal === 'undefined') {
                    throw new Error(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_BUTTON_LOAD_FAILED'));
                }

                debugLog('Rendering PayPal buttons (' + (isSubscription ? 'subscription' : 'one-off') + ')');

                const buttonConfig = {
                    style: {
                        layout: 'vertical',
                        color: 'gold',
                        shape: 'rect',
                        label: isSubscription ? 'subscribe' : 'paypal',
                        height: 45
                    },

                    onCancel: () => {
                        debugLog('onCancel: Payment cancelled by user');
                        showError(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_CANCELLED'));
                    },

                    onError: (err) => {
                        console.error('[PayPal] Button error:', err);

                        if (storeErrorShown) {
                            storeErrorShown = false;
                            return;
                        }

                        const msg = err?.message || (typeof err === 'string' ? err : Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_TRY_AGAIN'));
                        showError(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_ERROR').replace('%s', () => msg));
                    },

                    // Called before createOrder/createVaultSetupToken — the SDK's own hook for
                    // blocking the flow (the popup/iframe) from starting at all.
                    onClick: (data, actions) => {
                        if (!isTermsSatisfied()) {
                            debugLog('onClick: blocked — terms not accepted');
                            showError(Joomla.Text._('COM_J2COMMERCE_CHECKOUT_ERROR_AGREE_TERMS'));
                            return actions.reject();
                        }

                        return actions.resolve();
                    }
                };

                if (isSubscription) {
                    buttonConfig.createVaultSetupToken = async () => {
                        storeErrorShown = false;

                        try {
                            debugLog('createVaultSetupToken: Starting');
                            hideMessages();

                            const requestBody = {
                                order_id: orderId,
                                currency: currency,
                                amount: amount,
                                tos_check: document.getElementById('tos_check')?.checked ? '1' : '0',
                                [csrfToken]: '1'
                            };

                            const response = await fetch(createOrderUrl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify(requestBody)
                            });

                            const data = parseJsonResponse(await response.text());

                            if (!data) {
                                throw new Error(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_TRY_AGAIN'));
                            }

                            debugLog('createVaultSetupToken: Response:', { status: response.status, data });

                            if (!response.ok || !data.success || !data.vault_setup_token) {
                                if (data.pending) {
                                    container.hidden = true;
                                }
                                throw new Error(data.error || Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_TRY_AGAIN'));
                            }

                            return data.vault_setup_token;
                        } catch (error) {
                            console.error('[PayPal] createVaultSetupToken error:', error);
                            showError(error.message || Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_TRY_AGAIN'));
                            storeErrorShown = true;

                            // The buttons that held focus are gone, so focus moves to the message.
                            if (container.hidden) {
                                errorContainer?.setAttribute('tabindex', '-1');
                                errorContainer?.focus();
                            }

                            throw error;
                        }
                    };

                    buttonConfig.onApprove = async (data) => {
                        try {
                            debugLog('onApprove (subscription): PayPal saved, charging the order');
                            showProcessing();

                            const requestBody = {
                                vault_setup_token: data.vaultSetupToken,
                                order_id: orderId,
                                [csrfToken]: '1'
                            };

                            const response = await fetch(captureOrderUrl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify(requestBody)
                            });

                            const result = parseJsonResponse(await response.text());

                            // This request charges: an unreadable answer may still be a payment.
                            if (!result) {
                                throw new Error(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_CONTACT_SUPPORT'));
                            }

                            debugLog('onApprove (subscription): Finalize response:', { status: response.status, result });

                            if (!response.ok || !result.success) {
                                // The first payment is still unconfirmed, so the buttons are hidden and only the message stays.
                                if (result.pending) {
                                    container.hidden = true;
                                    showError(result.error);
                                    // The buttons that held focus are gone, so focus moves to the message.
                                    errorContainer?.setAttribute('tabindex', '-1');
                                    errorContainer?.focus();
                                    return;
                                }
                                if (result.code === 'INSTRUMENT_DECLINED') {
                                    throw new Error(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_DECLINED'));
                                }
                                throw new Error(result.error || Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_CONTACT_SUPPORT'));
                            }

                            const redirectUrl = sameOriginUrl(result.redirect);

                            if (redirectUrl) {
                                window.location.href = redirectUrl;
                            } else {
                                showError(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_REDIRECT_MISSING'));
                            }
                        } catch (error) {
                            console.error('[PayPal] onApprove (subscription) error:', error);
                            // A dropped connection carries the browser's own untranslated text.
                            showError(error instanceof TypeError || !error.message
                                ? Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_CONTACT_SUPPORT')
                                : error.message);
                        }
                    };
                } else {
                    buttonConfig.createOrder = async () => {
                        storeErrorShown = false;

                        try {
                            debugLog('createOrder: Starting order creation');
                            hideMessages();


                            const requestBody = {
                                order_id: orderId,
                                currency: currency,
                                amount: amount,
                                tos_check: document.getElementById('tos_check')?.checked ? '1' : '0',
                                [csrfToken]: '1'
                            };

                            const response = await fetch(createOrderUrl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify(requestBody)
                            });

                            const data = parseJsonResponse(await response.text());

                            if (!data) {
                                throw new Error(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_TRY_AGAIN'));
                            }

                            debugLog('createOrder: Response:', { status: response.status, data });

                            if (!response.ok || !data.success) {
                                if (data.pending) {
                                    container.hidden = true;
                                }
                                throw new Error(data.error || Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_TRY_AGAIN'));
                            }

                            debugLog('createOrder: PayPal order ID:', data.paypal_order_id);
                            return data.paypal_order_id;
                        } catch (error) {
                            console.error('[PayPal] createOrder error:', error);
                            showError(error.message || Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_TRY_AGAIN'));
                            storeErrorShown = true;
                            throw error;
                        }
                    };

                    buttonConfig.onApprove = async (data) => {
                        try {
                            debugLog('onApprove: Capturing payment for order:', data.orderID);
                            showProcessing();

                            const requestBody = {
                                paypal_order_id: data.orderID,
                                order_id: orderId,
                                [csrfToken]: '1'
                            };

                            const response = await fetch(captureOrderUrl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify(requestBody)
                            });

                            const result = parseJsonResponse(await response.text());

                            if (!result) {
                                throw new Error(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_TRY_AGAIN'));
                            }

                            debugLog('onApprove: Capture response:', { status: response.status, result });

                            if (!response.ok || !result.success) {
                                // PayPal holds the payment for review: paying again would charge twice.
                                if (result.pending) {
                                    container.hidden = true;
                                    showError(result.error);
                                    return;
                                }
                                if (result.code === 'INSTRUMENT_DECLINED') {
                                    showError(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_DECLINED'));
                                    return data.restart();
                                }
                                throw new Error(result.error || Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_CONTACT_SUPPORT'));
                            }

                            const redirectUrl = sameOriginUrl(result.redirect);

                            if (redirectUrl) {
                                debugLog('onApprove: Redirecting to:', redirectUrl);
                                window.location.href = redirectUrl;
                            } else {
                                showError(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_REDIRECT_MISSING'));
                            }
                        } catch (error) {
                            console.error('[PayPal] onApprove error:', error);
                            showError(error.message || Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_CONTACT_SUPPORT'));
                        }
                    };
                }

                return paypal.Buttons(buttonConfig).render('#paypal-button-container');
            })
            .catch((err) => {
                console.error('[PayPal] Initialization failed:', err);
                showError(Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_BUTTON_LOAD_FAILED'));
                container.dataset.paypalInitialized = 'false';
                buttonsRendered = false;
            });
    };

    const observeForPayPalContainer = () => {
        observer = new MutationObserver((mutations) => {
            for (const mutation of mutations) {
                for (const node of mutation.addedNodes) {
                    if (node.nodeType !== 1) continue;

                    if (node.id === 'paypal-button-container') {
                        initializePayPalButtons(node);
                        return;
                    }

                    if (node.querySelector) {
                        const container = node.querySelector('#paypal-button-container');
                        if (container) {
                            initializePayPalButtons(container);
                            return;
                        }
                    }
                }
            }
        });

        observer.observe(document.body, {
            childList: true,
            subtree: true
        });
    };

    document.addEventListener('DOMContentLoaded', () => {
        const container = document.getElementById('paypal-button-container');
        if (container) {
            initializePayPalButtons(container);
        }

        observeForPayPalContainer();
    });
})();
