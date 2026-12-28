const crypto = require('crypto');
const { test, expect } = require('../utils/test');
const { login, moduleConfigureUrl, openModuleConfiguration } = require('../utils/admin');
const { ADMIN_PATH, baseUrl } = require('../utils/env');
const { deleteEntry, readRow, seedFreshEntry, testKeyHash } = require('../utils/payment-methods');
const {
    countRegisteredAgentShops,
    getConfig,
    mysql,
    psEval,
    restoreConfig,
    setConfig,
    snapshotConfig,
} = require('../utils/ps-cli');

/**
 * Connect with MONEI: the admin checks of the start and disconnect branches of
 * getContent, the callback route, and the Connect button.
 *
 * The suite branches on the URL the shop builds, not on whether
 * MONEI_E2E_BASE_URL is set: the broker refuses a callback URL that is not https,
 * so an http shop shows "Use manual keys" and an https shop the button.
 */
const HTTPS = baseUrl().startsWith('https://');

const CONNECT_SKIP_REASON =
    `Connect with MONEI needs an https callback URL; this run targets ${baseUrl()}. ` +
    'Run the stack with its tunnel to run it.';

const MANUAL_SKIP_REASON = `This run targets the https shop ${baseUrl()}, which shows the Connect button instead of "Use manual keys".`;

const CREDENTIALS = [
    'MONEI_ACCOUNT_ID',
    'MONEI_API_KEY',
    'MONEI_TEST_ACCOUNT_ID',
    'MONEI_TEST_API_KEY',
];

/**
 * The fake Live credentials a connect would leave. The shop stays in test mode, so
 * no request goes out with the fake key.
 */
const FAKE_LIVE = {
    MONEI_ACCOUNT_ID: 'e2e-live-account',
    MONEI_API_KEY: 'mk_live_e2e_not_a_key',
    MONEI_SIGNING_SECRET: 'mksec_live_e2e',
};

/**
 * A manual Test key, as a shop that never connected stores it. The shop may hold
 * a Connect key (mk_), so the rows about manual keys set one; nothing sends it.
 */
const MANUAL_TEST_KEY = 'pk_test_e2e_not_a_key';

// The rows a Disconnect writes for AI agent sales, per shop.
const AGENT_ROWS = [
    'MONEI_AGENT_ENABLED',
    'MONEI_AGENT_REGISTRATION_TEST',
    'MONEI_AGENT_REGISTRATION_LIVE',
];

/**
 * Names of the stored connect states.
 * @return {string} Newline separated names
 */
const stateRows = () =>
    mysql(
        "SELECT name FROM ps_configuration WHERE name LIKE 'MONEI\\_CONNECT\\_STATE\\_%' ORDER BY name;"
    );

/**
 * A digest of the stored credentials, so a failed comparison never prints a key.
 * @return {string} SHA-256 of the four values
 */
const credentialsDigest = () =>
    crypto
        .createHash('sha256')
        .update(JSON.stringify(CREDENTIALS.map(getConfig)))
        .digest('hex');

// No account has only this method, so a call to MONEI changes the entry.
const SEEDED_LIST = { methods: ['e2e'], cardBrands: [] };

/**
 * Keep configuration values, to put them back after a test changes them.
 * @param {string[]} keys - Configuration keys
 * @return {Function} Restores the values
 */
const keep = (keys) => {
    const before = Object.fromEntries(keys.map((key) => [key, getConfig(key)]));

    return () => Object.entries(before).forEach(([key, value]) => setConfig(key, value));
};

/**
 * The module configure URL, with its token replaced or removed.
 * @param {string|null} token - Token to send, null for none
 * @return {string} Back office URL
 */
const configureUrlWithToken = (token) => {
    const url = `${ADMIN_PATH}/${moduleConfigureUrl()}`.replace(/&token=[^&]*/, '');

    return token === null ? url : `${url}&token=${token}`;
};

const NO_PERMISSION = 'You do not have permission to edit this.';

/**
 * ⚠️ PrestaShop 8 refuses an employee without edit on Modules or configure on the
 * module before getContent, with this message. PrestaShop 9 runs getContent.
 */
const PS8_NO_PERMISSION = 'You do not have permission to configure this module.';

const PS8 = psEval('echo _PS_VERSION_;').split('\n').pop().startsWith('8.');

/**
 * The refusal of a request without a valid admin or form token: the module's own
 * on PrestaShop 9, PrestaShop's "Invalid security token" page on PrestaShop 8.
 */
const TOKEN_REFUSAL = /security token is not valid|Invalid token|Invalid security token/i;

// A throwaway employee: the test creates and deletes it.
const LIMITED = {
    email: 'e2e-limited@monei.test',
    password: `${crypto.randomBytes(12).toString('hex')}Aa1`,
};

/**
 * An employee whose profile reads Modules, and nothing more unless asked.
 * @return {string} "<id_profile>,<id_employee>"
 */
const createLimitedEmployee = () =>
    psEval(
        "$lang = (int) Configuration::get('PS_LANG_DEFAULT');" +
            "$profile = new Profile(); $profile->name = [$lang => 'e2e limited']; $profile->add();" +
            '$access = new Access();' +
            "foreach (['AdminDashboard', 'AdminParentModulesSf', 'AdminModulesSf'] as $tab) {" +
            "  $access->updateLgcAccess($profile->id, Tab::getIdFromClassName($tab), 'view', true);" +
            '}' +
            "$access->updateLgcModuleAccess($profile->id, Module::getModuleIdByName('monei'), 'view', true);" +
            // A failed add must not leave the profile behind.
            'try {' +
            "$employee = new Employee(); $employee->firstname = 'Limited'; $employee->lastname = 'Employee';" +
            `$employee->email = '${LIMITED.email}';` +
            `$employee->passwd = (new PrestaShop\\PrestaShop\\Core\\Crypto\\Hashing())->hash('${LIMITED.password}');` +
            '$employee->id_profile = $profile->id; $employee->id_lang = $lang; $employee->active = 1;' +
            "$employee->default_tab = Tab::getIdFromClassName('AdminDashboard'); $employee->add();" +
            '} catch (Throwable $e) { $profile->delete(); throw $e; }' +
            "echo $profile->id . ',' . $employee->id;"
    );

/**
 * Grant or revoke the two rights a connect needs: edit on Modules, configure on MONEI.
 * @param {string}  idProfile      - Profile id
 * @param {boolean} editModules    - Edit on Modules
 * @param {boolean} configureMonei - Configure on the MONEI module
 */
const setLimitedRights = (idProfile, editModules, configureMonei) =>
    psEval(
        '$access = new Access();' +
            `$access->updateLgcAccess(${idProfile}, Tab::getIdFromClassName('AdminModulesSf'), 'edit', ${editModules}, false);` +
            `$access->updateLgcModuleAccess(${idProfile}, Module::getModuleIdByName('monei'), 'configure', ${configureMonei});`
    );

/**
 * The configure URL with an admin token of the given employee. PrestaShop 9 swaps any
 * token for its own; PrestaShop 8 checks it.
 * @param {string} idEmployee - Employee id
 * @return {string} Back office URL
 */
const configureUrlFor = (idEmployee) =>
    `${ADMIN_PATH}/index.php?controller=AdminModules&configure=monei&token=${psEval(
        `Context::getContext()->employee = new Employee(${idEmployee}); echo Tools::getAdminTokenLite('AdminModules');`
    )
        .split('\n')
        .pop()}`;

/**
 * Post a getContent branch three ways: with no employee session, and signed in with
 * a missing and with a wrong token.
 * @param {import('@playwright/test').Page}       page       - Page
 * @param {import('@playwright/test').Playwright} playwright - Playwright
 * @param {string}                                submit     - Submit name
 * @return {Promise<string[]>} Where each request ended: the login path, then the
 *                             refusal of each signed-in request
 */
const postWithoutTheAdminCheck = async (page, playwright, submit) => {
    const form = { [submit]: '1' };
    const anonymous = await playwright.request.newContext({ baseURL: baseUrl() });
    const noSession = await anonymous.post(configureUrlWithToken('0123456789abcdef'), { form });
    // PrestaShop 9 lands on /login, PrestaShop 8 on controller=AdminLogin.
    const landings = [noSession.url()];
    await anonymous.dispose();

    await login(page);
    for (const token of [null, '0123456789abcdef0123456789abcdef']) {
        const response = await page.request.post(configureUrlWithToken(token), { form });
        const refusal = (await response.text()).match(TOKEN_REFUSAL);
        landings.push(`${response.status()} ${refusal ? 'refused' : 'not refused'}`);
    }

    return landings;
};

test.describe('Connect with MONEI', () => {
    test('a start without the admin check stores no state', async ({ page, playwright }) => {
        const before = stateRows();

        const landings = await postWithoutTheAdminCheck(page, playwright, 'submitMoneiConnect');

        // No session ends on the login page. ⚠️ PrestaShop 9 answers a wrong or
        // missing token with a redirect to its own route plus a valid token, and
        // runs getContent: the branch's own token check is what refuses these.
        expect(landings[0]).toMatch(/login/i);
        expect(landings.slice(1)).toEqual(['200 refused', '200 refused']);
        expect(stateRows()).toBe(before);
    });

    test('a disconnect without the admin check keeps the credentials', async ({
        page,
        playwright,
    }) => {
        expect(getConfig('MONEI_TEST_API_KEY'), 'the seeded store has a key to lose').not.toBe('');
        const before = credentialsDigest();

        const landings = await postWithoutTheAdminCheck(page, playwright, 'submitMoneiDisconnect');

        expect(landings[0]).toMatch(/login/i);
        expect(landings.slice(1)).toEqual(['200 refused', '200 refused']);
        expect(credentialsDigest(), 'credentials unchanged').toBe(before);
    });

    test('a refresh without the admin check makes no call', async ({ page, playwright }) => {
        const keyHash = testKeyHash(1);
        const entry = seedFreshEntry(keyHash, SEEDED_LIST);

        try {
            // The session keeps the shop of this page: "all shops" has no key to call with.
            await openModuleConfiguration(page);
            const landings = await postWithoutTheAdminCheck(
                page,
                playwright,
                'submitMoneiRefreshMethods'
            );

            expect(landings[0]).toMatch(/login/i);
            expect(landings.slice(1)).toEqual(['200 refused', '200 refused']);
            expect(readRow(keyHash)).toEqual(entry);
        } finally {
            deleteEntry(keyHash);
        }
    });

    test('a forged state on the callback is refused and a stored state stays', async ({ page }) => {
        const seed = `MONEI_CONNECT_STATE_${'s'.repeat(43)}`;
        setConfig(
            seed,
            JSON.stringify({
                verifier: 'seed-verifier',
                redirectUri: `${baseUrl()}/module/monei/connect`,
                scope: { idShopGroup: 0, idShop: 0 },
                createdAt: Math.floor(Date.now() / 1000),
            })
        );
        const before = getConfig(seed);

        try {
            // With a code: only the state check can refuse it.
            const response = await page.request.get(
                `/index.php?fc=module&module=monei&controller=connect&code=forged-code&state=${'f'.repeat(43)}`
            );

            expect(response.status()).toBe(400);
            expect(response.headers()['referrer-policy']).toBe('no-referrer');
            expect(await response.text()).toContain('not valid');
            expect(getConfig(seed)).toBe(before);
        } finally {
            mysql(`DELETE FROM ps_configuration WHERE name = '${seed}';`);
        }
    });

    test('a connected mode settles an unsigned callback through its payment row and a fetch', async ({
        playwright,
    }) => {
        // A payment whose cart has no order yet. A real cart of the default shop: the
        // callback reads the keys of the cart's shop, which a multistore store keeps
        // per shop, not for the whole installation.
        const idCart = psEval(
            "$c = new Cart(); $c->id_shop = (int) Configuration::get('PS_SHOP_DEFAULT');" +
                ' $c->id_shop_group = (int) Shop::getGroupFromShop($c->id_shop);' +
                " $c->id_currency = (int) Configuration::get('PS_CURRENCY_DEFAULT');" +
                " $c->id_lang = (int) Configuration::get('PS_LANG_DEFAULT'); $c->add(); echo $c->id;"
        )
            .split('\n')
            .pop();
        const pendingPaymentId = 'e2e0'.repeat(8);
        mysql(
            'INSERT INTO ps_monei2_payment (id_payment, id_cart, amount, status, date_add, date_upd) ' +
                `VALUES ('${pendingPaymentId}', ${Number(idCart)}, 100, 'PENDING', NOW(), NOW());`
        );
        // Live is connected with a key MONEI refuses; Test keeps the seeded manual key.
        const restore = keep(['MONEI_ACCOUNT_ID', 'MONEI_API_KEY', 'MONEI_SIGNING_SECRET']);
        Object.entries(FAKE_LIVE).forEach(([key, value]) => setConfig(key, value));
        mysql(`DELETE FROM ps_configuration WHERE name = 'MONEI_CALLBACK_FETCH_ATTEMPTS';`);
        const orderPayments = () => mysql('SELECT COUNT(*) FROM ps_monei2_order_payment;');
        const before = orderPayments();
        const callback = await playwright.request.newContext({ baseURL: baseUrl() });

        try {
            const post = async (id) =>
                (
                    await callback.post('/index.php?fc=module&module=monei&controller=validation', {
                        data: { id, livemode: true, status: 'SUCCEEDED', orderId: '1' },
                        maxRedirects: 0,
                    })
                ).status();

            // No header: the 401 is only for a shop without a scoped key.
            expect({
                // Not a payment of this shop: nothing for MONEI to retry.
                unknown: await post('0'.repeat(32)),
                // A row: the fetch runs with the stored key, which MONEI refuses.
                pending: await post(pendingPaymentId),
            }).toEqual({ unknown: 200, pending: 503 });
            expect(orderPayments(), 'the forged SUCCEEDED body changed nothing').toBe(before);
        } finally {
            await callback.dispose();
            restore();
            mysql(`DELETE FROM ps_monei2_payment WHERE id_payment = '${pendingPaymentId}';`);
            mysql(`DELETE FROM ps_cart WHERE id_cart = ${Number(idCart)};`);
            mysql(`DELETE FROM ps_configuration WHERE name = 'MONEI_CALLBACK_FETCH_ATTEMPTS';`);
        }
    });

    test('a settings save that changes a key clears its signing secret only', async ({ page }) => {
        const restore = keep([
            'MONEI_ACCOUNT_ID',
            'MONEI_API_KEY',
            'MONEI_SIGNING_SECRET',
            'MONEI_TEST_SIGNING_SECRET',
        ]);
        setConfig('MONEI_SIGNING_SECRET', 'mksec_live_e2e');
        setConfig('MONEI_TEST_SIGNING_SECRET', 'mksec_test_e2e');

        try {
            await openModuleConfiguration(page);
            await page.locator('a[href="#panel-conf-1"]').click();
            // Test mode hides the Live fields; a hidden field is still posted.
            await page.locator('input[name="MONEI_API_KEY"]').evaluate((input) => {
                input.value = 'pk_live_e2e_changed';
            });
            await page.locator('button[name="submitMoneiModule"]').click();
            await expect(page.locator('.alert-success').first()).toBeVisible();

            expect(getConfig('MONEI_API_KEY')).toBe('pk_live_e2e_changed');
            expect(getConfig('MONEI_SIGNING_SECRET'), 'the changed key loses its secret').toBe('');
            expect(
                getConfig('MONEI_TEST_SIGNING_SECRET'),
                'the unchanged key keeps its secret'
            ).toBe('mksec_test_e2e');
        } finally {
            restore();
        }
    });

    test('a settings tab left open during a connect keeps the new key and secret', async ({
        page,
    }) => {
        const restore = keep(['MONEI_TEST_API_KEY', 'MONEI_TEST_SIGNING_SECRET']);

        try {
            await openModuleConfiguration(page);
            await page.locator('a[href="#panel-conf-1"]').click();
            // The connect in another tab, after this form rendered the manual key.
            setConfig('MONEI_TEST_API_KEY', 'mk_test_e2e_not_a_key');
            setConfig('MONEI_TEST_SIGNING_SECRET', 'mksec_test_e2e');
            await page.locator('button[name="submitMoneiModule"]').click();

            await expect(
                page.locator('.alert', { hasText: 'The MONEI keys changed in another tab' }).first()
            ).toBeVisible();
            expect(getConfig('MONEI_TEST_API_KEY')).toBe('mk_test_e2e_not_a_key');
            expect(getConfig('MONEI_TEST_SIGNING_SECRET')).toBe('mksec_test_e2e');
        } finally {
            restore();
        }
    });

    test('the settings page never shows a connected key, and an empty field keeps it', async ({
        page,
    }) => {
        const restore = keep(['MONEI_TEST_API_KEY', 'MONEI_TEST_SIGNING_SECRET']);
        setConfig('MONEI_TEST_API_KEY', 'mk_test_e2e_not_a_key');
        setConfig('MONEI_TEST_SIGNING_SECRET', 'mksec_test_e2e');

        try {
            await openModuleConfiguration(page);
            await page.locator('a[href="#panel-conf-1"]').click();
            const field = page.locator('input[name="MONEI_TEST_API_KEY"]');

            expect(await page.content()).not.toContain('mk_test_e2e_not_a_key');
            expect([await field.inputValue(), await field.getAttribute('placeholder')]).toEqual([
                '',
                '•••• _key',
            ]);

            await page.locator('button[name="submitMoneiModule"]').click();
            await expect(page.locator('.alert-success').first()).toBeVisible();
            expect(getConfig('MONEI_TEST_API_KEY')).toBe('mk_test_e2e_not_a_key');
            expect(getConfig('MONEI_TEST_SIGNING_SECRET')).toBe('mksec_test_e2e');
        } finally {
            restore();
        }
    });

    test('a settings tab rendered before a Disconnect restores neither keys nor mode', async ({
        page,
    }) => {
        const restore = keep([
            ...CREDENTIALS,
            'MONEI_TEST_SIGNING_SECRET',
            'MONEI_PRODUCTION_MODE',
        ]);
        setConfig('MONEI_TEST_API_KEY', 'mk_test_e2e_not_a_key');

        try {
            await openModuleConfiguration(page);
            await page.locator('a[href="#panel-conf-1"]').click();
            // Another tab disconnects and switches the mode after this form rendered.
            ['MONEI_TEST_ACCOUNT_ID', 'MONEI_TEST_API_KEY', 'MONEI_TEST_SIGNING_SECRET'].forEach(
                (key) => setConfig(key, '')
            );
            setConfig('MONEI_PRODUCTION_MODE', '1');
            await page.locator('button[name="submitMoneiModule"]').click();

            await expect(
                page.locator('.alert', { hasText: 'The MONEI keys changed in another tab' }).first()
            ).toBeVisible();
            expect(
                ['MONEI_TEST_ACCOUNT_ID', 'MONEI_TEST_API_KEY', 'MONEI_PRODUCTION_MODE'].map(
                    getConfig
                )
            ).toEqual(['', '', '1']);
        } finally {
            restore();
        }
    });

    test('an http shop is not invited to connect', async ({ page }) => {
        test.skip(HTTPS, MANUAL_SKIP_REASON);

        await openModuleConfiguration(page);

        await expect(
            page.locator('.alert', {
                hasText: 'Connect with MONEI to stop storing your account API key.',
            })
        ).toHaveCount(0);
    });

    test('an http shop shows "Use manual keys" and no button', async ({ page }) => {
        test.skip(HTTPS, MANUAL_SKIP_REASON);

        await openModuleConfiguration(page);

        await expect(page.locator('#monei-connect-manual')).toContainText('Use manual keys');
        await expect(page.locator('#monei-connect')).toHaveCount(0);
        // Manual keys are the only way here, so their fields are open.
        await page.locator('a[href="#panel-conf-1"]').click();
        await expect(page.locator('input[name="MONEI_TEST_API_KEY"]')).toBeVisible();
        await expect(page.locator('#monei-manual-keys-toggle')).toHaveCount(0);
    });

    test('an https shop starts at the broker with S256 and its callback', async ({ page }) => {
        test.skip(!HTTPS, CONNECT_SKIP_REASON);

        await openModuleConfiguration(page);
        // Connect is the main flow: the manual key fields wait for a click.
        await page.locator('a[href="#panel-conf-1"]').click();
        await expect(page.locator('input[name="MONEI_TEST_API_KEY"]')).toBeHidden();
        await page.locator('#monei-manual-keys-toggle').click();
        await expect(page.locator('input[name="MONEI_TEST_API_KEY"]')).toBeVisible();
        const form = page.locator('form:has(#monei-connect)');
        // The button opens a new tab, so the settings page stays open.
        expect(await form.getAttribute('target')).toBe('_blank');
        const fields = {
            submitMoneiConnect: '1',
            monei_form_token: await form.locator('input[name="monei_form_token"]').inputValue(),
        };

        // Each hop by hand, so the broker page itself is never loaded: the dev
        // blocklist may hold the tunnel host. PrestaShop 9 sends the module URL on
        // to its own route with a 308 first.
        let response = await page.request.post(await form.getAttribute('action'), {
            form: fields,
            maxRedirects: 0,
        });
        if (response.status() === 308) {
            response = await page.request.post(response.headers().location, {
                form: fields,
                maxRedirects: 0,
            });
        }
        expect(response.status()).toBe(302);
        const location = new URL(response.headers().location);
        const state = location.searchParams.get('state');

        try {
            expect(location.pathname).toBe('/integrations/authorize');
            expect(location.searchParams.get('client_id')).toBe('prestashop');
            expect(location.searchParams.get('code_challenge_method')).toBe('S256');

            const redirectUri = new URL(location.searchParams.get('redirect_uri'));
            expect(redirectUri.origin).toBe(new URL(baseUrl()).origin);
            expect(`${redirectUri.pathname}${redirectUri.search}`).toMatch(
                /^\/(?:[a-z]{2}\/)?module\/monei\/connect$|^\/index\.php\?fc=module&module=monei&controller=connect(?:&id_lang=\d+)?$/
            );
            expect(redirectUri.href).not.toMatch(/token/i);
            expect(stateRows()).toContain(`MONEI_CONNECT_STATE_${state}`);
        } finally {
            mysql(`DELETE FROM ps_configuration WHERE name = 'MONEI_CONNECT_STATE_${state}';`);
        }
    });

    test('a shop with only manual keys has no Disconnect button', async ({ page }) => {
        const restore = keep([...CREDENTIALS, 'MONEI_SIGNING_SECRET', 'MONEI_TEST_SIGNING_SECRET']);
        setConfig('MONEI_TEST_API_KEY', MANUAL_TEST_KEY);
        setConfig('MONEI_API_KEY', 'pk_live_e2e_not_a_key');

        try {
            await openModuleConfiguration(page);

            await expect(page.locator('#monei-disconnect')).toHaveCount(0);
        } finally {
            restore();
        }
    });

    test('a manual-key shop is invited to connect, and an employee can dismiss it', async ({
        page,
    }) => {
        test.skip(!HTTPS, CONNECT_SKIP_REASON);
        const restore = keep(['MONEI_TEST_API_KEY', 'MONEI_TEST_SIGNING_SECRET']);
        setConfig('MONEI_TEST_API_KEY', MANUAL_TEST_KEY);
        const notice = page.locator('.alert', {
            hasText: 'Connect with MONEI to stop storing your account API key.',
        });

        try {
            // The dashboard the login lands on is a legacy page; the module page is one
            // where PrestaShop 9 prints no informations of the legacy controller.
            await login(page);
            await expect(page).toHaveURL(/controller=AdminDashboard/);
            // In shop 1, where the key is: a multistore back office opens in the
            // all-shops context, whose own key is empty.
            await page.goto(`${page.url()}&setShopContext=s-1`, {
                waitUntil: 'domcontentloaded',
            });
            await expect(notice.first()).toBeVisible();
            await openModuleConfiguration(page);
            await expect(notice.first()).toBeVisible();

            await notice.first().getByRole('link', { name: 'Dismiss' }).click();
            await page.waitForLoadState('domcontentloaded');
            await openModuleConfiguration(page);

            await expect(notice).toHaveCount(0);
        } finally {
            restore();
        }
    });

    test('Disconnect clears the connected mode and keeps a manual one', async ({ page }) => {
        // Disconnect disables every AgentShop of the shop at MONEI. A registration in
        // use is not this row's to take down.
        expect(countRegisteredAgentShops(), 'no AgentShop is enabled').toBe('0');
        const agentRows = snapshotConfig(AGENT_ROWS);
        const restore = keep([
            ...CREDENTIALS,
            'MONEI_SIGNING_SECRET',
            'MONEI_TEST_SIGNING_SECRET',
            'MONEI_PRODUCTION_MODE',
        ]);
        Object.entries(FAKE_LIVE).forEach(([key, value]) => setConfig(key, value));
        setConfig('MONEI_TEST_API_KEY', MANUAL_TEST_KEY);
        setConfig('MONEI_PRODUCTION_MODE', '0');

        try {
            await openModuleConfiguration(page);
            await page.locator('a[href="#panel-conf-1"]').click();
            await page.locator('#monei-disconnect').click();

            await expect(
                page.locator('.alert', { hasText: 'MONEI disconnected.' }).first()
            ).toBeVisible();
            await expect(page.locator('#monei-disconnect')).toHaveCount(0);
            expect(
                ['MONEI_ACCOUNT_ID', 'MONEI_API_KEY', 'MONEI_SIGNING_SECRET'].map(getConfig),
                'the connected Live mode is cleared'
            ).toEqual(['', '', '']);
            expect(getConfig('MONEI_TEST_API_KEY'), 'the manual Test key stays').toBe(
                MANUAL_TEST_KEY
            );
        } finally {
            restore();
            restoreConfig(AGENT_ROWS, agentRows);
        }
    });

    test('an employee without edit on Modules or configure on MONEI can neither connect, disconnect nor refresh', async ({
        browser,
    }) => {
        // ⚠️ PrestaShop 9 runs getContent for read access on Modules alone.
        const [idProfile, idEmployee] = createLimitedEmployee().split('\n').pop().split(',');
        const restore = keep([...CREDENTIALS, 'MONEI_SIGNING_SECRET', 'MONEI_TEST_SIGNING_SECRET']);
        // Live is connected and Test keeps its key: with a key that MONEI refuses, a
        // refresh that gets through would leave the entry as it is.
        Object.entries(FAKE_LIVE).forEach(([key, value]) => setConfig(key, value));
        const keyHash = testKeyHash(1);
        const entry = seedFreshEntry(keyHash, SEEDED_LIST);
        const context = await browser.newContext({ baseURL: baseUrl() });
        const page = await context.newPage();

        try {
            await login(page, LIMITED);
            const outcomes = {};
            for (const [rights, editModules, configureMonei] of [
                ['read-only Modules', false, true],
                ['no configure on MONEI', true, false],
            ]) {
                setLimitedRights(idProfile, editModules, configureMonei);
                await page.goto(`${configureUrlFor(idEmployee)}&setShopContext=s-1`, {
                    waitUntil: 'domcontentloaded',
                });
                const token = PS8
                    ? ''
                    : await page.locator('input[name="monei_form_token"]').first().inputValue();
                // The connected shop shows Disconnect to an admin.
                await expect(
                    page.locator('#monei-connect, #monei-disconnect, #monei-refresh-methods'),
                    rights
                ).toHaveCount(0);
                const states = stateRows();
                const credentials = credentialsDigest();
                for (const submit of [
                    'submitMoneiConnect',
                    'submitMoneiDisconnect',
                    'submitMoneiRefreshMethods',
                ]) {
                    const response = await page.request.post(page.url(), {
                        form: { [submit]: '1', monei_form_token: token },
                        maxRedirects: 0,
                    });
                    const refused = (await response.text()).includes(
                        PS8 ? PS8_NO_PERMISSION : NO_PERMISSION
                    );
                    outcomes[`${rights}: ${submit}`] =
                        `${response.status()} ${refused ? 'refused' : 'not refused'}`;
                    // After each submit: a Disconnect also deletes the state a Connect stored.
                    expect(stateRows(), `${rights}, ${submit}: no state stored`).toBe(states);
                    expect(credentialsDigest(), `${rights}, ${submit}: credentials unchanged`).toBe(
                        credentials
                    );
                    expect(readRow(keyHash), `${rights}, ${submit}: no call`).toEqual(entry);
                }
            }

            expect(outcomes).toEqual({
                'read-only Modules: submitMoneiConnect': '200 refused',
                'read-only Modules: submitMoneiDisconnect': '200 refused',
                'read-only Modules: submitMoneiRefreshMethods': '200 refused',
                'no configure on MONEI: submitMoneiConnect': '200 refused',
                'no configure on MONEI: submitMoneiDisconnect': '200 refused',
                'no configure on MONEI: submitMoneiRefreshMethods': '200 refused',
            });
        } finally {
            await context.close();
            restore();
            deleteEntry(keyHash);
            psEval(
                `(new Employee(${idEmployee}))->delete(); (new Profile(${idProfile}))->delete();`
            );
        }
    });

    test('an employee without edit on Modules or configure on MONEI cannot save the settings', async ({
        browser,
    }) => {
        // ⚠️ PrestaShop 9 runs getContent for read access on Modules alone. The seeded
        // test key stays, so without the check this save validates and writes.
        const [idProfile, idEmployee] = createLimitedEmployee().split('\n').pop().split(',');
        const settings = ['MONEI_PAYMENT_ACTION', 'MONEI_SHOW_LOGO', ...CREDENTIALS];
        const restore = keep(settings);
        const context = await browser.newContext({ baseURL: baseUrl() });
        const page = await context.newPage();

        try {
            await login(page, LIMITED);
            for (const [rights, editModules, configureMonei] of [
                ['read-only Modules', false, true],
                ['no configure on MONEI', true, false],
            ]) {
                setLimitedRights(idProfile, editModules, configureMonei);
                const before = settings.map(getConfig);
                const changed = before[0] === 'auth' ? 'sale' : 'auth';
                await page.goto(configureUrlFor(idEmployee), { waitUntil: 'domcontentloaded' });
                if (PS8) {
                    await page.request.post(page.url(), {
                        form: { submitMoneiModule: '1', MONEI_PAYMENT_ACTION: changed },
                    });
                    await page.reload({ waitUntil: 'domcontentloaded' });
                } else {
                    await page.locator('a[href="#panel-conf-1"]').click();
                    await page.locator('select[name="MONEI_PAYMENT_ACTION"]').selectOption(changed);
                    await page.locator('button[name="submitMoneiModule"]').click();
                }

                await expect(
                    page
                        .locator('.alert', { hasText: PS8 ? PS8_NO_PERMISSION : NO_PERMISSION })
                        .first(),
                    rights
                ).toBeVisible();
                expect(settings.map(getConfig), `${rights}: nothing stored`).toEqual(before);
            }
        } finally {
            await context.close();
            restore();
            psEval(
                `(new Employee(${idEmployee}))->delete(); (new Profile(${idProfile}))->delete();`
            );
        }
    });

    test('a settings save over GET changes nothing', async ({ page }) => {
        const before = getConfig('MONEI_PAYMENT_ACTION');

        await openModuleConfiguration(page);
        const token = await page.locator('input[name="monei_form_token"]').first().inputValue();
        // A link or an image with the page's own token: only the method check refuses it.
        await page.goto(
            `${page.url()}&submitMoneiModule=1&monei_form_token=${token}&MONEI_PAYMENT_ACTION=${before === 'auth' ? 'sale' : 'auth'}`,
            { waitUntil: 'domcontentloaded' }
        );

        await expect(
            page.locator('.alert', { hasText: 'The form was not sent correctly.' }).first()
        ).toBeVisible();
        expect(getConfig('MONEI_PAYMENT_ACTION')).toBe(before);
    });

    test('the callback runs in maintenance mode', async ({ playwright }) => {
        const restore = keep([
            'PS_SHOP_ENABLE',
            'PS_MAINTENANCE_ALLOW_ADMINS',
            'PS_MAINTENANCE_IP',
        ]);
        setConfig('PS_SHOP_ENABLE', '0');
        setConfig('PS_MAINTENANCE_ALLOW_ADMINS', '0');
        setConfig('PS_MAINTENANCE_IP', '');
        // The broker's redirect carries no admin session.
        const anonymous = await playwright.request.newContext({ baseURL: baseUrl() });

        try {
            const response = await anonymous.get(
                `/index.php?fc=module&module=monei&controller=connect&code=forged-code&state=${'f'.repeat(43)}`
            );

            // The callback's own answer to a forged state, not the maintenance page's 503.
            expect(response.status()).toBe(400);
            expect(await response.text()).toContain('not valid');
        } finally {
            await anonymous.dispose();
            restore();
        }
    });
});
