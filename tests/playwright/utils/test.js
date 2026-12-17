const base = require('@playwright/test');
const { baseUrl, isNgrok } = require('./env');
const { psEval } = require('./ps-cli');

let devApi;

/**
 * Does the store send its MONEI calls to the dev API (MONEI_API_ENVIRONMENT=dev)?
 *
 * @return {boolean} Whether it does
 */
const isDevApi = () => {
    if (devApi === undefined) {
        devApi =
            psEval(
                "echo defined('MONEI_API_ENVIRONMENT') ? MONEI_API_ENVIRONMENT : (string) getenv('MONEI_API_ENVIRONMENT');"
            ) === 'dev';
    }

    return devApi;
};

/**
 * Serve the dev build of monei.js when the store uses the dev API.
 *
 * ⚠️ The module always loads the prod build from js.monei.com, which confirms
 * payments on api.monei.com. A payment created on the dev API does not exist there,
 * so the card form sits still after "Pay" and the spec waits out its timeout. A
 * route registered later, such as a spec's own monei.js stub, still wins.
 *
 * @param {import('@playwright/test').Page} page - Page
 */
const useDevMoneiJs = async (page) => {
    if (!isDevApi()) {
        return;
    }

    await page.route('https://js.monei.com/v3/monei.js', async (route) =>
        route.fulfill({
            response: await route.fetch({ url: 'https://js.monei-dev.com/v3/monei.js' }),
        })
    );
};

/**
 * Playwright test with the ngrok interstitial bypass scoped to the store.
 *
 * ⚠️ The `ngrok-skip-browser-warning` header must reach the store and nothing
 * else. Setting it globally through `extraHTTPHeaders` looks equivalent and is
 * not: a custom header on a cross origin request turns that request into a CORS
 * preflight, and `api.monei.com` does not list this header in
 * `access-control-allow-headers`. Every browser side MONEI call then fails with a
 * bare `net::ERR_FAILED`, the card form reports "Failed to fetch", and nothing in
 * the store logs explains it — the API itself is perfectly healthy.
 */
const test = base.test.extend({
    page: async ({ page }, use) => {
        await useDevMoneiJs(page);

        if (isNgrok()) {
            const { origin } = new URL(baseUrl());

            await page.route(`${origin}/**`, (route) =>
                route.continue({
                    headers: {
                        ...route.request().headers(),
                        'ngrok-skip-browser-warning': 'true',
                    },
                })
            );
        }

        await use(page);
    },
});

module.exports = { expect: base.expect, isDevApi, test, useDevMoneiJs };
