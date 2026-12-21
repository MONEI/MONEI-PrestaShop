/**
 * MONEI checkout tools for browser agents (WebMCP) on the PrestaShop checkout.
 *
 * Contract v1: docs/checkout-tools-contract.md in MONEI/monei-js. monei.js owns the
 * tools, validates every answer and refuses saved cards, wallets and non-MONEI
 * methods before it calls placeOrder. This file only reads and drives the
 * checkout. Amounts, methods and the test mode come from the module's
 * `checkouttools` controller, which builds them as the payment is built, so the
 * summary equals the charge.
 *
 * Loaded only while "WebMCP for browser agents" is on. A monei.js build without
 * `registerCheckoutTools` gets nothing from this file.
 */
(() => {
    /**
     * getCheckout waits at most 10 s for settled totals, placeOrder waits at most
     * 15 s for a clear reaction. monei.js stops at 20 s.
     */
    const SETTLE_TIMEOUT_MS = 10000;
    const REACTION_TIMEOUT_MS = 15000;
    const POLL_MS = 100;
    // Summary reads before giving up while the buyer keeps changing the delivery.
    const MAX_SUMMARY_READS = 3;

    const BUSY_MESSAGE = 'The store checkout is busy. Try again in a moment.';
    const METHOD_CHANGED_MESSAGE =
        'The payment method selected on the page changed. Read the summary again.';
    const SAVED_CARD_MESSAGE = 'A saved card is selected on the page. The buyer must confirm it.';
    const NOT_SHOWN_MESSAGE = 'This payment method is not shown on the store checkout.';
    const NOT_SELECTED_MESSAGE = 'The store did not select this payment method. Read the page.';
    const NO_BUTTON_MESSAGE = 'The place order button is not available. Read the page.';
    const PAYMENT_STEP_MESSAGE =
        'The payment step of the store checkout is not open. Complete the earlier steps first.';
    const RECALCULATING_MESSAGE = 'The store checkout is still recalculating. Reload the page.';
    const NO_REACTION_RESULT = {
        status: 'unknown',
        message: 'No clear reaction from the store. Read the page and do not submit again.',
    };
    const CREATE_UNKNOWN_RESULT = {
        status: 'unknown',
        message: 'The store may have created the payment. Read the page and do not submit again.',
    };

    const OPTION = 'input[name="payment-option"]';
    const MONEI_OPTION_PREFIX = 'monei-';
    const SAVED_CARD_OPTION = 'monei-tokenized_card';
    const PAYMENT_STEP_ID = 'checkout-payment-step';
    /**
     * The open checkout step: `js-current-step` on 8 and 9 (classic and
     * hummingbird), `-current` on the classic theme of older versions.
     */
    const CURRENT_STEP = '.js-current-step, .checkout-step.-current';
    const CARD_BUTTON = '#monei-card-buttons-container button[type="submit"]';
    const CARD_ERRORS_ID = 'monei-card-errors';
    const CONFIRMATION_BUTTON = '#payment-confirmation button[type="submit"]';

    const getDeliveryForm = () =>
        document.querySelector(
            window.prestashop?.selectors?.checkout?.deliveryFormSelector || '#js-delivery'
        );

    /**
     * Follow the delivery-form updates. PrestaShop core posts the form to its
     * `data-url-update` with jQuery and has no "update started" event, so the
     * requests are counted, and each one started bumps the generation. jQuery
     * events only: the post dispatches no native one.
     * @param {Function} $ - jQuery
     * @return {Object} Update state
     */
    const watchDeliveryUpdates = ($) => {
        const requests = new Set();
        const listeners = new Set();
        let generation = 0;
        // The form holds a protocol-relative URL; jQuery sends it absolute.
        const toAbsoluteUrl = (url) => new URL(url, window.location.href).href;
        const isUpdateRequest = (settings) => {
            const url = getDeliveryForm()?.dataset.urlUpdate;
            return (
                Boolean(url && settings?.url) && toAbsoluteUrl(settings.url) === toAbsoluteUrl(url)
            );
        };

        $(document).on('ajaxSend', (event, xhr, settings) => {
            if (isUpdateRequest(settings)) {
                generation += 1;
                requests.add(xhr);
            }
        });
        // Success or failure, the server cart is what the controller reads next.
        $(document).on('ajaxComplete', (event, xhr) => {
            if (requests.delete(xhr)) {
                listeners.forEach((listener) => listener());
            }
        });

        return {
            isPending: () => requests.size > 0,
            readGeneration: () => generation,
            subscribe: (listener) => {
                listeners.add(listener);
                return () => listeners.delete(listener);
            },
        };
    };

    /**
     * @param {Object} deliveryUpdates - From watchDeliveryUpdates
     * @return {Promise<void>} Rejects at the timeout
     */
    const waitForSettledTotals = (deliveryUpdates) =>
        new Promise((resolve, reject) => {
            if (!deliveryUpdates.isPending()) {
                resolve();
                return;
            }
            const timer = setTimeout(() => {
                unsubscribe();
                reject(new Error(RECALCULATING_MESSAGE));
            }, SETTLE_TIMEOUT_MS);
            const unsubscribe = deliveryUpdates.subscribe(() => {
                if (!deliveryUpdates.isPending()) {
                    clearTimeout(timer);
                    unsubscribe();
                    resolve();
                }
            });
        });

    /**
     * @param {string} endpoint - The checkouttools controller
     * @return {Promise<Object>} Amounts, methods and test mode of the session cart
     */
    const fetchCheckoutData = async (endpoint) => {
        // Until the body is read: a stalled body would hold the summary too.
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), SETTLE_TIMEOUT_MS);
        try {
            const response = await fetch(endpoint, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`The store answered ${response.status}.`);
            }
            return await response.json();
        } catch (error) {
            throw controller.signal.aborted ? new Error(RECALCULATING_MESSAGE) : error;
        } finally {
            clearTimeout(timer);
        }
    };

    const findOptionRadio = (method) =>
        document.querySelector(
            `${OPTION}[data-module-name="${MONEI_OPTION_PREFIX}${CSS.escape(method)}"]`
        );

    /**
     * Whether payment.js hid the option because this browser cannot pay with it
     * (Apple Pay without a usable Apple Pay). It hides the option's container, so
     * a theme that hides only the radio still counts as shown.
     * @param {HTMLElement} radio - The option's radio
     * @return {boolean} Hidden for this browser
     */
    const isOptionHidden = (radio) => {
        const container = radio.closest('.payment-option, .payment__option');
        return Boolean(container) && getComputedStyle(container).display === 'none';
    };

    /**
     * @return {{method: ?string, isSavedCard: boolean}} The checked payment option
     */
    const readSelectedOption = () => {
        const moduleName = document.querySelector(`${OPTION}:checked`)?.dataset.moduleName || '';
        if (moduleName === SAVED_CARD_OPTION) {
            return { method: 'card', isSavedCard: true };
        }
        if (!moduleName.startsWith(MONEI_OPTION_PREFIX)) {
            return { method: null, isSavedCard: false };
        }
        return { method: moduleName.slice(MONEI_OPTION_PREFIX.length), isSavedCard: false };
    };

    const isPaymentStepOpen = () =>
        Boolean(document.getElementById(PAYMENT_STEP_ID)?.matches(CURRENT_STEP));

    const isVisible = (element) => element.getClientRects().length > 0;

    const isFieldEmpty = (field) =>
        field.type === 'checkbox' ? !field.checked : !String(field.value).trim();

    const readFieldLabel = (field) => {
        const label = field.id
            ? document.querySelector(`label[for="${CSS.escape(field.id)}"]`)
            : null;
        const text = label?.textContent.replace(/\s+/g, ' ').trim();
        return (
            text || field.getAttribute('aria-label') || field.placeholder || field.name || field.id
        );
    };

    /**
     * Required fields with no value, touched or not, in the open checkout step:
     * at the payment step the terms checkbox and the MONEI cardholder name of the
     * selected embedded card. PrestaShop validates the earlier steps when the buyer
     * continues. Radios are left out: the selected method is reported apart, and a
     * carrier is always selected.
     * @return {Array<{field: string, label: string}>} Missing fields
     */
    const findMissingFields = () => {
        const step = document.querySelector(CURRENT_STEP);
        if (!step) {
            return [];
        }
        return [...step.querySelectorAll('input[required], select[required], textarea[required]')]
            .filter((field) => field.type !== 'radio' && isVisible(field) && isFieldEmpty(field))
            .map((field) => ({ field: field.id || field.name, label: readFieldLabel(field) }));
    };

    const describeMissingFields = (missing) =>
        `Fill these fields first: ${missing.map((entry) => entry.label).join(', ')}.`;

    /**
     * The card submit state of payment.js (a global of a classic script), or null
     * when payment.js is not on the page.
     * @return {?Object} moneiCardSubmitState
     */
    const readCardSubmitState = () => window.moneiCardSubmitState || null;

    const isMoneiBusy = () =>
        Boolean(readCardSubmitState()?.isSubmitting) ||
        window.processingMoneiBizumPayment === true ||
        window.processingMoneiPayPalPayment === true;

    /**
     * The button that places the order for a method: the card's own Pay button
     * when the card is on the page, else the checkout's confirmation button, which
     * posts the option's form to the MONEI payment page. Never a raw form submit:
     * the terms gate of the checkout must still apply.
     * @param {string} method - Payment method
     * @return {?HTMLButtonElement} The button
     */
    const findPlaceOrderButton = (method) =>
        (method === 'card' && document.querySelector(CARD_BUTTON)) ||
        document.querySelector(CONFIRMATION_BUTTON);

    /**
     * Why the page must not be submitted for `expected`, read in the same tick as
     * the click: the buyer can change the page while monei.js reads the summary.
     * @param {Object}           deliveryUpdates - From watchDeliveryUpdates
     * @param {{method: string}} expected        - What monei.js validated
     * @return {?string} The reason, or null when the click may go ahead
     */
    const findPlaceOrderProblem = (deliveryUpdates, expected) => {
        if (isMoneiBusy() || deliveryUpdates.isPending()) {
            return BUSY_MESSAGE;
        }
        if (!isPaymentStepOpen()) {
            return PAYMENT_STEP_MESSAGE;
        }
        const selected = readSelectedOption();
        if (selected.method !== expected.method) {
            return METHOD_CHANGED_MESSAGE;
        }
        if (selected.isSavedCard) {
            return SAVED_CARD_MESSAGE;
        }
        const missing = findMissingFields();
        if (missing.length) {
            return describeMissingFields(missing);
        }
        const button = findPlaceOrderButton(expected.method);
        if (!button || button.disabled || !isVisible(button)) {
            return NO_BUTTON_MESSAGE;
        }
        return null;
    };

    /**
     * Resolve with the first reaction to the click.
     *
     * Card on the page: the card step validates the holder name and tokenizes
     * first; an error it shows means the store got nothing: `error`. Once the
     * createPayment request went out: `submitted` when it created the payment, and
     * also when the store refused it (the store error shows on the page, as in
     * WooCommerce); `unknown` when it gave no clear answer. Any other method: the
     * confirmation button posts the option's form, so a navigation is `submitted`.
     * @param {boolean} isCardOnPage - Whether the card's own button was clicked
     * @return {Promise<Object>} PlaceOrderResult
     */
    const watchPlaceOrderReaction = (isCardOnPage) =>
        new Promise((resolve) => {
            const cardErrors = document.getElementById(CARD_ERRORS_ID);
            // An error left by an earlier attempt must not read as this one's.
            if (isCardOnPage && cardErrors) {
                cardErrors.innerHTML = '';
            }
            const startedAt = Date.now();

            const settle = (result) => {
                clearInterval(poller);
                window.removeEventListener('beforeunload', onLeave);
                window.removeEventListener('pagehide', onLeave);
                resolve(result);
            };
            const onLeave = () => settle({ status: 'submitted' });
            const readCardReaction = () => {
                const state = readCardSubmitState();
                if (!state) {
                    return null;
                }
                if (state.isPaymentCreated || state.createFailure === 'refused') {
                    return { status: 'submitted' };
                }
                if (state.createFailure === 'unknown') {
                    return CREATE_UNKNOWN_RESULT;
                }
                const errorText = cardErrors?.textContent.trim() || '';
                if (!state.isSubmitting && errorText) {
                    return { status: 'error', message: errorText };
                }
                return null;
            };

            window.addEventListener('beforeunload', onLeave);
            window.addEventListener('pagehide', onLeave);
            const poller = setInterval(() => {
                const reaction = isCardOnPage ? readCardReaction() : null;
                if (reaction) {
                    settle(reaction);
                } else if (Date.now() - startedAt >= REACTION_TIMEOUT_MS) {
                    settle(NO_REACTION_RESULT);
                }
            }, POLL_MS);
        });

    /**
     * Read the endpoint once no delivery update runs, and again when one started
     * during the read: the endpoint may have read the cart before it was saved.
     * @param {Object} deliveryUpdates - From watchDeliveryUpdates
     * @param {string} endpoint        - The checkouttools controller
     * @return {Promise<Object>} The data of the settled cart
     */
    const fetchSettledCheckoutData = async (deliveryUpdates, endpoint) => {
        for (let read = 0; read < MAX_SUMMARY_READS; read += 1) {
            await waitForSettledTotals(deliveryUpdates);
            const generation = deliveryUpdates.readGeneration();
            const data = await fetchCheckoutData(endpoint);
            if (deliveryUpdates.readGeneration() === generation) {
                return data;
            }
        }
        throw new Error(RECALCULATING_MESSAGE);
    };

    /**
     * @param {Function}           $        - jQuery
     * @param {{endpoint: string}} settings - Printed by the module
     * @return {Object} CheckoutToolsAdapter
     */
    const createCheckoutAdapter = ($, { endpoint }) => {
        const deliveryUpdates = watchDeliveryUpdates($);

        return {
            version: 1,
            getCheckout: async () => {
                const data = await fetchSettledCheckoutData(deliveryUpdates, endpoint);
                const selected = readSelectedOption();

                return {
                    currency: data.currency,
                    amountTotal: data.amountTotal,
                    amountShipping: data.amountShipping,
                    amountTax: data.amountTax,
                    lineItems: data.lineItems,
                    paymentMethods: data.paymentMethods.filter(({ method }) => {
                        const radio = findOptionRadio(method);
                        return !radio || !isOptionHidden(radio);
                    }),
                    selectedPaymentMethod: selected.method,
                    isSavedCardSelected: selected.isSavedCard,
                    testMode: data.testMode,
                    missing: findMissingFields(),
                };
            },
            selectPaymentMethod: async (method) => {
                if (isMoneiBusy() || deliveryUpdates.isPending()) {
                    return { error: BUSY_MESSAGE };
                }
                const radio = findOptionRadio(method);
                if (!radio || isOptionHidden(radio)) {
                    return { error: NOT_SHOWN_MESSAGE };
                }
                // A click, as the buyer: PrestaShop shows the option's form on its change event.
                radio.click();
                return radio.checked ? { ok: true } : { error: NOT_SELECTED_MESSAGE };
            },
            placeOrder: (expected) => {
                const problem = findPlaceOrderProblem(deliveryUpdates, expected);
                if (problem) {
                    return Promise.resolve({ status: 'error', message: problem });
                }
                const button = findPlaceOrderButton(expected.method);
                // Watching before the click, so no reaction is missed.
                const reaction = watchPlaceOrderReaction(button.matches(CARD_BUTTON));
                button.click();
                return reaction;
            },
        };
    };

    const registerAdapter = () => {
        const settings = window.moneiCheckoutTools;
        if (
            !settings ||
            !window.jQuery ||
            typeof window.monei?.registerCheckoutTools !== 'function'
        ) {
            return;
        }
        window.monei.registerCheckoutTools(createCheckoutAdapter(window.jQuery, settings));
    };

    // As front.js: the module's js_def values are read after the page parsed.
    document.addEventListener('DOMContentLoaded', registerAdapter);
})();
