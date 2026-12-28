const { test, expect, isDevApi } = require('../utils/test');
const { THREE_DS_SKIP_REASON, supportsThreeDs } = require('../utils/env');
const {
    ADDRESS,
    CARDS,
    CARD_CVC,
    COMPONENT_FRAME,
    acceptTerms,
    addToCartAndCheckout,
    completeThreeDs,
    expectCardFieldsReady,
    expectCreatePayload,
    expectOrderConfirmation,
    fillAddress,
    fillCard,
    fillPersonalInformation,
} = require('../utils/checkout');
const { isMethodOffered } = require('../utils/customers');
const {
    deleteEntry,
    seedAccountMethods,
    sha256,
    testKeyHash,
} = require('../utils/payment-methods');
const {
    deleteConfig,
    mysql,
    orderStateId,
    restoreConfig,
    setConfig,
    snapshotConfig,
} = require('../utils/ps-cli');
const {
    PRODUCT_NAME,
    addStoreFixture,
    callTool,
    collectMoneiWarnings,
    countOrders,
    keepCheckoutAdapter,
    listToolNames,
    recordMoneiCalls,
    removeStoreFixture,
    waitForCheckoutTools,
} = require('../utils/webmcp');

/**
 * WebMCP checkout tools on the PrestaShop checkout: the conformance scenarios of
 * docs/checkout-tools-contract.md in MONEI/monei-js, by their exact names, with
 * the multi-step recipes, plus the test mode the summary must carry.
 *
 * Runs against the released monei.js, or the build in MONEI_JS_LOCAL when set.
 * Expected run with a real MONEI test key on an HTTPS store: 19 passed, 1 skipped,
 * the row where MONEI refuses the create. One more skips when the account offers no
 * Apple Pay, and scenario 6 skips on a store that is not HTTPS (3D Secure). With
 * MONEI_E2E_FAKE_KEY=1 (a key MONEI refuses, on a MONEI account): 18 passed, 2
 * skipped, scenario 4 with the MONEI payment page and scenario 6. The card token is
 * real either way, and every other createPayment answer a test needs is routed.
 * MONEI gives no list of methods to a refused key, so the spec stores one for it.
 *
 * Every test fails on a `console.warn` from monei.js: it means the adapter
 * returned a shape the contract refuses.
 */

const HAS_FAKE_KEY = process.env.MONEI_E2E_FAKE_KEY === '1';
const FAKE_KEY_SKIP_REASON =
    'MONEI_E2E_FAKE_KEY=1: MONEI refuses the key, so no MONEI payment page opens';

/**
 * The first answer when the store refuses the card payment. The createPayment
 * request already went out, so the adapter answers `submitted` and the store
 * error shows on the page, as in WooCommerce (2026-12-21, PrestaShop 9.1.4).
 */
const STORE_REFUSAL_STATUS = 'submitted';

const BUSY_RESULT = {
    status: 'error',
    message: 'The store checkout is busy. Try again in a moment.',
};
const CARD_BUTTON = '#monei-card-buttons-container button[type="submit"]';
const DELIVERY_UPDATE = '**/order?ajax=1&action=selectDeliveryOption*';
const isCreatePaymentUrl = (url) => url.pathname.endsWith('/module/monei/createPayment');

let fixture;
let warnings;

/**
 * Pick a carrier at the delivery step and wait for the store to save it.
 *
 * @param {import('@playwright/test').Page} page      - Page under test
 * @param {number}                          carrierId - Carrier id
 */
const chooseCarrier = async (page, carrierId) => {
    // The step is in the HTML before the theme scripts bind the carrier change,
    // most of all with "Combine, Compress and Cache" on.
    await page.waitForLoadState('load');
    const carrier = page.locator(`[name^="delivery_option"][value="${carrierId},"]`);
    // A carrier the store already selected sends no update.
    if (await carrier.isChecked()) {
        return;
    }
    const saved = page.waitForResponse((response) =>
        response.url().includes('action=selectDeliveryOption')
    );
    await carrier.check({ force: true });
    await saved;
};

/**
 * Drive a guest cart with the fixture product to the delivery step.
 *
 * @param {import('@playwright/test').Page} page - Page under test
 * @return {Promise<string>} The guest email
 */
const openDeliveryStep = async (page) => {
    const email = `e2e-webmcp-${Date.now()}@example.com`;
    await addToCartAndCheckout(page, fixture.productPath);
    await fillPersonalInformation(page, email);
    await fillAddress(page);
    await chooseCarrier(page, fixture.carrierIds[0]);
    return email;
};

/**
 * Drive a guest cart with the fixture product and the 5.00 carrier to the
 * payment step, and wait for the MONEI checkout tools.
 *
 * @param {import('@playwright/test').Page} page - Page under test
 * @return {Promise<string>} The guest email
 */
const openPaymentStep = async (page) => {
    const email = await openDeliveryStep(page);
    await page.locator('#checkout-delivery-step [type="submit"]').first().click();
    await expect(page.locator('#checkout-payment-step')).toHaveClass(/-current/, {
        timeout: 30000,
    });
    await waitForCheckoutTools(page);
    return email;
};

const selectOption = (page, moduleName) =>
    page.locator(`input[name="payment-option"][data-module-name="${moduleName}"]`).check();

/**
 * Select the embedded card, fill it and accept the terms.
 *
 * @param {import('@playwright/test').Page} page - Page under test
 */
const fillEmbeddedCard = async (page) => {
    await selectOption(page, 'monei-card');
    await expectCardFieldsReady(page);
    await fillCard(page, '4444444444444414');
    await acceptTerms(page);
    await expect(page.locator(CARD_BUTTON)).toBeEnabled();
};

/**
 * Record the requests a test must count.
 *
 * @param {import('@playwright/test').Page} page - Page under test
 * @param {Function}                        isMatch - Takes the request URL
 * @return {string[]} Request URLs, filled while the page runs
 */
const watchRequests = (page, isMatch) => {
    const requests = [];
    page.on('request', (request) => {
        if (isMatch(new URL(request.url()))) {
            requests.push(request.url());
        }
    });
    return requests;
};

const readSummary = (page) => callTool(page, 'monei_get_checkout_summary');

const findMethod = (summary, method) =>
    summary.paymentMethods.find((entry) => entry.method === method);

test.beforeEach(({ page }) => {
    setConfig('MONEI_WEBMCP_ENABLED', '1');
    setConfig('PS_JS_THEME_CACHE', '0');
    setConfig('MONEI_CARD_LAYOUT', 'single');
    setConfig('MONEI_CARD_WITH_REDIRECT', '0');
    setConfig('MONEI_BIZUM_WITH_REDIRECT', '0');
    setConfig('MONEI_PAYPAL_WITH_REDIRECT', '0');
    setConfig('MONEI_EXPRESS_ENABLED', '0');
    warnings = collectMoneiWarnings(page);
});

test.afterEach(() => {
    expect(warnings, 'console.warn from monei.js').toEqual([]);
});

test.describe('WebMCP checkout tools on the PrestaShop checkout', () => {
    let refusedKeyHash;

    test.beforeAll(() => {
        fixture = addStoreFixture();
        if (HAS_FAKE_KEY) {
            refusedKeyHash = testKeyHash(1);
            seedAccountMethods(refusedKeyHash);
        }
    });

    test.afterAll(() => {
        if (refusedKeyHash) {
            deleteEntry(refusedKeyHash);
        }
        removeStoreFixture(fixture);
    });

    // Bug: the summary differs from what the module charges, so an agent confirms
    // one amount and the buyer pays another. The literals are those of the
    // WooCommerce specs for the same cart.
    test('summary totals equal the MONEI amount', async ({ page }) => {
        await openPaymentStep(page);

        // 19.99 + 4.20 tax, 5.00 shipping + 1.05 tax.
        expect(await readSummary(page)).toMatchObject({
            currency: 'EUR',
            amountTotal: 3024,
            amountShipping: 605,
            amountTax: 525,
            lineItems: [{ name: PRODUCT_NAME, quantity: 1, amountTotal: 2419 }],
        });
    });

    // Bug: an agent refuses to pay a sandbox order it cannot tell is a test
    // (ChatGPT, 2026-12-21), or takes a live order for a test.
    test('summary testMode follows the MONEI mode', async ({ page }) => {
        await openPaymentStep(page);
        expect((await readSummary(page)).testMode).toBe(true);

        const liveKeys = ['MONEI_PRODUCTION_MODE', 'MONEI_API_KEY', 'MONEI_ACCOUNT_ID'];
        const liveKey = 'pk_live_00000000000000000000000000000000';
        const liveTable = snapshotConfig(liveKeys);
        try {
            // A fake live key on the same account: the store must offer MONEI.
            seedAccountMethods(sha256(liveKey));
            setConfig('MONEI_PRODUCTION_MODE', '1');
            setConfig('MONEI_API_KEY', liveKey);
            setConfig('MONEI_ACCOUNT_ID', process.env.MONEI_TEST_ACCOUNT_ID);
            expect((await readSummary(page)).testMode).toBe(false);
        } finally {
            restoreConfig(liveKeys, liveTable);
            deleteEntry(sha256(liveKey));
        }
    });

    // Bug: the agent selects another method than asked, or a flow ignores the
    // redirect setting of its method.
    test('select_payment_method selects Bizum', async ({ page }) => {
        await openPaymentStep(page);
        const summary = await readSummary(page);
        expect(findMethod(summary, 'card').flow).toBe('embedded');
        const isPayPalOffered = isMethodOffered('paypal');
        expect(findMethod(summary, 'paypal')?.flow).toBe(isPayPalOffered ? 'click' : undefined);

        expect(await callTool(page, 'monei_select_payment_method', { method: 'bizum' })).toEqual({
            selected: 'bizum',
            next: 'Call monei_get_checkout_summary again.',
        });
        expect((await readSummary(page)).selectedPaymentMethod).toBe('bizum');

        setConfig('MONEI_CARD_WITH_REDIRECT', '1');
        setConfig('MONEI_PAYPAL_WITH_REDIRECT', '1');
        const redirectSummary = await readSummary(page);
        expect(findMethod(redirectSummary, 'card').flow).toBe('redirect');
        expect(findMethod(redirectSummary, 'paypal')?.flow).toBe(
            isPayPalOffered ? 'redirect' : undefined
        );
    });

    test.describe('Safari that cannot pay with Apple Pay', () => {
        test.use({
            userAgent:
                'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15',
        });

        // Bug: the summary offers the Apple Pay option that payment.js hid, and
        // the select ticks its hidden radio, so the buyer sees no Apple Pay button.
        test('summary and select skip a hidden Apple Pay option', async ({ page }) => {
            test.skip(
                !isMethodOffered('applePay'),
                'environmental: the MONEI test account offers no Apple Pay.'
            );
            const keys = ['MONEI_ALLOW_APPLE'];
            const table = snapshotConfig(keys);
            try {
                setConfig('MONEI_ALLOW_APPLE', '1');
                await openPaymentStep(page);
                // The store offered it (Safari user agent); Chromium has no Apple Pay.
                const applePay = page.locator(
                    'input[name="payment-option"][data-module-name="monei-applePay"]'
                );
                await expect(applePay).toHaveCount(1);

                const methods = (await readSummary(page)).paymentMethods.map(
                    ({ method }) => method
                );
                expect(methods).toContain('card');
                expect(methods).not.toContain('applePay');
                expect(
                    await callTool(page, 'monei_select_payment_method', { method: 'applePay' })
                ).toHaveProperty('error');
                await expect(applePay).not.toBeChecked();
            } finally {
                restoreConfig(keys, table);
            }
        });
    });

    // Bug: an untouched empty field of the payment step is not reported, so the
    // agent submits and the store refuses it.
    test('place_order with an untouched empty required field returns not_ready', async ({
        page,
    }) => {
        await openPaymentStep(page);
        await selectOption(page, 'monei-card');

        expect(await callTool(page, 'monei_place_order')).toEqual({
            status: 'not_ready',
            message: 'Fill the missing fields first.',
            missing: [
                { field: 'monei-card-holder-name', label: 'Card holder name' },
                {
                    field: 'conditions_to_approve[terms-and-conditions]',
                    label: 'I agree to the terms of service and will adhere to them unconditionally.',
                },
            ],
        });
    });

    // Bug: the adapter clicks the hidden card button, or none, for a redirect
    // method, so the order never reaches the store.
    test('place_order on a redirect method posts the order to the store', async ({ page }) => {
        setConfig('MONEI_CARD_WITH_REDIRECT', '1');
        await openPaymentStep(page);
        await selectOption(page, 'monei-card');
        await acceptTerms(page);

        const posted = page.waitForRequest(
            (request) =>
                request.method() === 'POST' &&
                new URL(request.url()).pathname.endsWith('/module/monei/redirect')
        );
        expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
        await posted;
    });

    // Bug: a refused submit locks the agent out (the in-flight flag stays set),
    // or the retry never reaches the store. PrestaShop row 1 of scenario 5: the
    // embedded card, as its redirect methods are a plain form POST.
    test('place_order works again after a refused submit', async ({ page }) => {
        const createRequests = watchRequests(page, isCreatePaymentUrl);
        await openPaymentStep(page);
        await fillEmbeddedCard(page);
        await page.route(
            isCreatePaymentUrl,
            (route) =>
                route.fulfill({
                    status: 400,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        error: 'Payment creation failed',
                        message: 'Card refused by the store',
                    }),
                }),
            { times: 1 }
        );
        const ordersBefore = countOrders();

        expect((await callTool(page, 'monei_place_order')).status).toBe(STORE_REFUSAL_STATUS);
        await expect(page.locator('#notifications .monei-payment-alert')).toContainText(
            'Card refused by the store'
        );
        expect(countOrders()).toBe(ordersBefore);

        // The retry: the store creates the payment and the card step goes on to
        // confirm it. A fake id, as the suite has no real MONEI key.
        await page.route(
            isCreatePaymentUrl,
            (route) =>
                route.fulfill({
                    contentType: 'application/json',
                    body: JSON.stringify({ moneiPaymentId: 'e2e-webmcp-payment' }),
                }),
            { times: 1 }
        );
        const confirmRequest = page.waitForRequest((request) =>
            request.url().includes('e2e-webmcp-payment')
        );
        expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
        expect(createRequests).toHaveLength(2);
        await confirmRequest;
    });

    // Bug: a real MONEI refusal of the create reads as `unknown` (the store
    // answers 502), so the agent stops although no payment exists. The fake key
    // is what MONEI refuses here.
    test('place_order when MONEI refuses the create returns submitted', async ({ page }) => {
        test.skip(!HAS_FAKE_KEY, 'Needs a key that MONEI refuses (MONEI_E2E_FAKE_KEY=1).');
        await openPaymentStep(page);
        await fillEmbeddedCard(page);
        const created = page.waitForResponse((response) =>
            isCreatePaymentUrl(new URL(response.url()))
        );

        expect((await callTool(page, 'monei_place_order')).status).toBe(STORE_REFUSAL_STATUS);
        expect((await created).status()).toBe(400);
    });

    // Bug: a createPayment answer that does not say what happened reads as
    // `submitted` or `error`, and the agent pays twice or never.
    test('place_order after a createPayment server error returns unknown', async ({ page }) => {
        await openPaymentStep(page);
        await fillEmbeddedCard(page);
        await page.route(isCreatePaymentUrl, (route) => route.fulfill({ status: 500, body: '' }), {
            times: 1,
        });

        expect(await callTool(page, 'monei_place_order')).toMatchObject({
            status: 'unknown',
            message:
                'The store may have created the payment. Read the page and do not submit again.',
        });
    });

    // Bug: a card refused in the browser reads as sent, so the agent waits for a
    // payment that never started.
    test('place_order with a cardholder name the card step refuses returns error', async ({
        page,
    }) => {
        const createRequests = watchRequests(page, isCreatePaymentUrl);
        await openPaymentStep(page);
        await fillEmbeddedCard(page);
        await page.fill('#monei-card-holder-name', '12');

        expect(await callTool(page, 'monei_place_order')).toMatchObject({ status: 'error' });
        expect(createRequests).toEqual([]);
    });

    // Bug: a second submit while the card payment is created sends a second
    // payment: from the agent, or from the buyer who ticks the terms again and
    // clicks.
    test('place_order refuses while the card payment is created', async ({ page }) => {
        await keepCheckoutAdapter(page);
        const createRequests = watchRequests(page, isCreatePaymentUrl);
        await openPaymentStep(page);
        await fillEmbeddedCard(page);
        let release;
        const released = new Promise((resolve) => (release = resolve));
        await page.route(isCreatePaymentUrl, async (route) => {
            await released;
            await route.fulfill({ status: 500, body: '' });
        });

        await page.locator(CARD_BUTTON).click();
        await expect.poll(() => createRequests.length).toBe(1);

        expect(
            await page.evaluate(() => window.moneiTestAdapter.placeOrder({ method: 'card' }))
        ).toEqual(BUSY_RESULT);

        // From the keyboard: the loading overlay takes the pointer. PrestaShop core
        // enables the buttons of a binary option again when the terms change, so
        // the submit guard of payment.js is what stops the second payment.
        await page.evaluate(() => {
            const terms = document.querySelector(
                '#conditions-to-approve input[type="checkbox"][required]'
            );
            terms.click();
            terms.click();
            document.querySelector('#monei-card-buttons-container form').requestSubmit();
        });

        release();
        await page.waitForTimeout(1000);
        expect(createRequests).toHaveLength(1);
    });

    // Bug: the adapter clicks for a method the buyer changed after monei.js
    // validated the summary.
    test('place_order refuses when the live method differs from the validated one', async ({
        page,
    }) => {
        setConfig('MONEI_CARD_WITH_REDIRECT', '1');
        await keepCheckoutAdapter(page);
        const orderRequests = watchRequests(page, (url) =>
            /\/module\/(monei\/(redirect|createPayment)|ps_wirepayment\/validation)$/.test(
                url.pathname
            )
        );
        await openPaymentStep(page);
        await selectOption(page, 'ps_wirepayment');
        await acceptTerms(page);
        const ordersBefore = countOrders();

        expect(
            // As monei.js does: a settled summary read, then placeOrder.
            await page.evaluate(async () => {
                await window.moneiTestAdapter.getCheckout();
                return window.moneiTestAdapter.placeOrder({ method: 'card' });
            })
        ).toEqual({
            status: 'error',
            message: 'The payment method selected on the page changed. Read the summary again.',
        });
        await page.waitForTimeout(1000);
        expect(orderRequests).toEqual([]);
        expect(countOrders()).toBe(ordersBefore);
    });

    // Bug: the summary answers with the old total while the store saves the new
    // carrier.
    test('summary during a shipping change waits for the new total', async ({ page }) => {
        await openDeliveryStep(page);
        await waitForCheckoutTools(page);
        expect((await readSummary(page)).amountTotal).toBe(3024);

        let markHeld;
        let release;
        const isHeld = new Promise((resolve) => (markHeld = resolve));
        const released = new Promise((resolve) => (release = resolve));
        await page.route(DELIVERY_UPDATE, async (route) => {
            markHeld();
            await released;
            await route.continue();
        });
        await page
            .locator(`[name^="delivery_option"][value="${fixture.carrierIds[1]},"]`)
            .check({ force: true });
        await isHeld;

        let isAnswered = false;
        const summary = readSummary(page).then((answer) => {
            isAnswered = true;
            return answer;
        });
        await page.waitForTimeout(1000);
        expect(isAnswered).toBe(false);

        release();
        // 19.99 + 4.20 tax, 9.00 shipping + 1.89 tax.
        expect((await summary).amountTotal).toBe(3508);
    });

    // Bug: the endpoint reads the cart before a carrier change saves, and the
    // summary answers with that old total.
    test('summary read during a shipping change reads again', async ({ page }) => {
        await openDeliveryStep(page);
        await waitForCheckoutTools(page);

        let markRead;
        let release;
        const isRead = new Promise((resolve) => (markRead = resolve));
        const released = new Promise((resolve) => (release = resolve));
        await page.route(
            (url) => url.href.includes('checkouttools'),
            async (route) => {
                const response = await route.fetch();
                markRead();
                await released;
                await route.fulfill({ response });
            },
            { times: 1 }
        );
        const summary = readSummary(page);
        await isRead;

        const isUpdated = page.waitForResponse(DELIVERY_UPDATE);
        await page
            .locator(`[name^="delivery_option"][value="${fixture.carrierIds[1]},"]`)
            .check({ force: true });
        await isUpdated;
        release();
        // 19.99 + 4.20 tax, 9.00 shipping + 1.89 tax; the held read said 3024.
        expect((await summary).amountTotal).toBe(3508);
    });

    for (const isCacheOn of [false, true]) {
        test.describe(`"Combine, Compress and Cache" ${isCacheOn ? 'on' : 'off'}`, () => {
            // Bug: the opt-out leaks the tools, the origin-trial token, or `tools`
            // in the card frame; with the cache on, the combined bundle lands
            // before monei.js. The first load shows each one is there, with no
            // setting row as on a store upgraded from an older module, so their
            // absence is not a page that never rendered.
            test('setting off: no checkout tools, no origin-trial meta, no tools in the card frame allow attribute', async ({
                page,
            }) => {
                setConfig('PS_JS_THEME_CACHE', isCacheOn ? '1' : '0');
                deleteConfig('MONEI_WEBMCP_ENABLED');
                const cardFrame = page
                    .locator(`${COMPONENT_FRAME.cardNumber}, ${COMPONENT_FRAME.card}`)
                    .first();
                const readCardFrameAllow = async () => {
                    await selectOption(page, 'monei-card');
                    await expect(cardFrame).toBeVisible({ timeout: 60000 });
                    return cardFrame.getAttribute('allow');
                };
                const countOriginTrialMeta = () =>
                    page.locator('meta[http-equiv="origin-trial"]').count();

                await openPaymentStep(page);
                expect(await readCardFrameAllow()).toContain('tools');
                expect(await countOriginTrialMeta()).toBe(1);

                setConfig('MONEI_WEBMCP_ENABLED', '0');
                await page.reload();
                await expect(page.locator('#checkout-payment-step')).toHaveClass(/-current/);
                expect(await readCardFrameAllow()).not.toContain('tools');
                expect(
                    (await listToolNames(page)).filter((name) => name.startsWith('monei_'))
                ).toEqual([]);
                expect(await countOriginTrialMeta()).toBe(0);
            });

            // Bug: the express buttons render before the opt-out, so their frames
            // keep the tools a later monei.js gives them. They carry none today, so
            // the order of the calls is what the contract can pin.
            test('setting off: disableWebMCP runs before the express buttons render', async ({
                page,
            }) => {
                setConfig('PS_JS_THEME_CACHE', isCacheOn ? '1' : '0');
                test.skip(
                    !isMethodOffered('paypal') && !isMethodOffered('googlePay'),
                    'environmental: the MONEI test account offers no PayPal and no Google Pay.'
                );
                setConfig('MONEI_WEBMCP_ENABLED', '0');
                setConfig('MONEI_EXPRESS_ENABLED', '1');
                setConfig('MONEI_EXPRESS_LOCATIONS', 'product');
                // An account without PayPal renders the Google Pay button.
                const [method, component] = isMethodOffered('paypal')
                    ? ['paypal', 'PayPal']
                    : ['googlePay', 'PaymentRequest'];
                setConfig(`MONEI_ALLOW_${component === 'PayPal' ? 'PAYPAL' : 'GOOGLE'}`, '1');
                setConfig('MONEI_EXPRESS_METHODS', method);
                await recordMoneiCalls(page, ['disableWebMCP', component]);

                await page.goto(fixture.productPath);
                await expect
                    .poll(() => page.evaluate(() => window.moneiCalls))
                    .toEqual(['disableWebMCP', component]);
            });
        });
    }
});

test.describe('WebMCP checkout tools on the PrestaShop checkout, real MONEI key', () => {
    // Before beforeAll, so a run that skips never touches the store.
    test.skip(HAS_FAKE_KEY, FAKE_KEY_SKIP_REASON);

    test.beforeAll(() => {
        fixture = addStoreFixture();
    });

    test.afterAll(() => removeStoreFixture(fixture));

    // Bug: a redirect method never reaches the MONEI payment page.
    test('place_order on a redirect method opens the MONEI payment page', async ({ page }) => {
        setConfig('MONEI_CARD_WITH_REDIRECT', '1');
        await openPaymentStep(page);
        await selectOption(page, 'monei-card');
        await acceptTerms(page);

        expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
        const paymentPage = isDevApi()
            ? 'https://secure.monei-dev.com/payments/'
            : 'https://secure.monei.com/payments/';
        await page.waitForURL((url) => url.href.startsWith(paymentPage), { timeout: 60000 });
    });

    // Bug: the card an agent fills never becomes a paid order, or MONEI charges
    // another amount than the summary the agent confirmed.
    test('place_order after fill_card pays the test order', async ({ page }) => {
        test.skip(!supportsThreeDs(), THREE_DS_SKIP_REASON);
        const email = await openPaymentStep(page);
        expect(
            await callTool(page, 'monei_select_payment_method', { method: 'card' })
        ).toHaveProperty('selected', 'card');
        await expectCardFieldsReady(page);

        const cardElement = await page.locator(COMPONENT_FRAME.card).elementHandle();
        const cardFrame = await cardElement.contentFrame();
        await expect
            .poll(() => listToolNames(cardFrame), { timeout: 30000 })
            .toContain('fill_card');
        await callTool(cardFrame, 'fill_card', {
            number: CARDS.direct,
            expiry: '1234',
            cvc: CARD_CVC,
        });
        await page.fill('#monei-card-holder-name', `${ADDRESS.firstName} ${ADDRESS.lastName}`);
        await acceptTerms(page);

        // 19.99 + 4.20 tax, 5.00 shipping + 1.05 tax.
        expect(await readSummary(page)).toMatchObject({
            amountTotal: 3024,
            currency: 'EUR',
            missing: [],
            selectedPaymentMethod: 'card',
        });
        expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
        await completeThreeDs(page);

        const { reference } = await expectOrderConfirmation(page);
        expect(expectCreatePayload(email, 3024).status).toBe('SUCCEEDED');
        expect(
            mysql(
                'SELECT o.reference, o.current_state, o.total_paid, p.status, p.amount FROM ps_orders o ' +
                    'JOIN ps_customer c ON c.id_customer = o.id_customer ' +
                    `JOIN ps_monei2_payment p ON p.id_order = o.id_order WHERE c.email = '${email}';`
            ).split('\t')
        ).toEqual([reference, orderStateId('PS_OS_PAYMENT'), '30.240000', 'SUCCEEDED', '3024']);
    });
});
