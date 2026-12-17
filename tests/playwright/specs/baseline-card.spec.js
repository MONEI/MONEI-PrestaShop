const { test, expect } = require('../utils/test');
const {
    CARDS,
    MOUNT,
    expectCardFieldsReady,
    completeThreeDs,
    expectCreatePayload,
    expectOrderConfirmation,
    fillCard,
    goToPaymentStep,
    placeOrder,
    selectPaymentOption,
} = require('../utils/checkout');
const { isMethodOffered, mappingsFor } = require('../utils/customers');
const { mysql } = require('../utils/ps-cli');

/**
 * The simple product (the mug, 11.90 with tax) with free shipping to Spain, in
 * minor units.
 */
const CART_TOTAL = 1190;

/**
 * Regression net for the JavaScript extraction in Task 4.
 *
 * These run against the module as it is today, with the payment JavaScript still
 * inline in `views/templates/hook/displayPaymentByBinaries.tpl`. Extracting it is
 * a behavioural rewrite of the dispatch between five payment methods, so it needs
 * specs that were green beforehand for "provably inert" to mean anything.
 */
test.describe('baseline: card', () => {
    test('MONEI payment options render at checkout', async ({ page }) => {
        await goToPaymentStep(page);

        const options = page.locator('.payment-option');
        await expect(options.first()).toBeVisible({ timeout: 30000 });

        const labels = (await page.locator('#checkout-payment-step').innerText()).toLowerCase();

        expect(labels).toContain('card');
        expect(labels).toContain('bizum');
        // The module shows PayPal only when the MONEI account offers it.
        if (isMethodOffered('paypal')) {
            expect(labels).toContain('paypal');
        } else {
            expect(labels).not.toContain('paypal');
        }
    });

    test('each MONEI component mounts its container', async ({ page }) => {
        await goToPaymentStep(page);
        await selectPaymentOption(page, /credit card/i);

        // The five init functions are what Task 4's extraction rewrites. A mounted
        // container is the observable proof each one ran.
        await expect(page.locator(MOUNT.card)).toBeAttached({ timeout: 30000 });
        await expect(page.locator(MOUNT.bizum)).toBeAttached();
        await expect(page.locator(MOUNT.paypal)).toHaveCount(isMethodOffered('paypal') ? 1 : 0);

        // Layout aware: split is the default from 2.1.0, so the card fields are
        // three iframes rather than one. card-layout.spec.js pins each layout
        // specifically; this only cares that the card component mounted at all.
        await expectCardFieldsReady(page);
    });

    test('card payment completes and reaches order confirmation', async ({ page }) => {
        const email = await goToPaymentStep(page);
        await selectPaymentOption(page, /credit card/i);

        await expectCardFieldsReady(page);
        await fillCard(page, CARDS.direct);
        await placeOrder(page);
        await completeThreeDs(page);

        const { details, reference } = await expectOrderConfirmation(page);

        expect(reference, 'order confirmation should carry a reference').not.toBe('');
        // Proves MONEI actually processed the card, rather than the order merely
        // being created and the confirmation page rendering.
        expect(details).toMatch(/4414/);

        // Sale mode charges at once: an AUTH create would end AUTHORIZED.
        expect(expectCreatePayload(email, CART_TOTAL).status).toBe('SUCCEEDED');

        // A guest has an id_customer too, but is never linked to a MONEI customer.
        const idGuest = mysql(`SELECT id_customer FROM ps_customer WHERE email = '${email}';`);
        expect(idGuest).not.toBe('');
        expect(mappingsFor(idGuest)).toEqual([]);
    });

    // The create's callbackUrl: the order must not depend on the shopper's browser
    // coming back to the shop.
    test('the webhook makes the order when the return to the shop is blocked', async ({ page }) => {
        let returned = false;
        await page.route(/\/module\/monei\/confirmation|controller=confirmation/, (route) => {
            returned = true;

            return route.abort();
        });

        const email = await goToPaymentStep(page);
        await selectPaymentOption(page, /credit card/i);
        await expectCardFieldsReady(page);
        await fillCard(page, CARDS.direct);
        await placeOrder(page);
        await completeThreeDs(page, 'Complete', () => returned);

        expect(returned, 'the browser never tried to return to the shop').toBe(true);
        await expect
            .poll(
                () =>
                    mysql(
                        `SELECT COUNT(*) FROM ps_orders o JOIN ps_customer c ON c.id_customer = o.id_customer ` +
                            `WHERE c.email = '${email}';`
                    ),
                { timeout: 90000, message: 'the webhook made no order' }
            )
            .toBe('1');
    });
});
