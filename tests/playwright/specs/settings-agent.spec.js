const { test, expect } = require('../utils/test');
const { openModuleConfiguration } = require('../utils/admin');
const { baseUrl } = require('../utils/env');
const { mysql, psEval } = require('../utils/ps-cli');

/**
 * "Sell through AI agents" on the module settings page, against the MONEI dev API:
 * the toggle registers or disables the shop's AgentShop (contract v1.2
 * Registration, test 21), and its public profile answers 200 or 404.
 *
 * ⚠️ These rows register real AgentShops on dev with the shops' Connect keys.
 * afterAll disables them with the same keys before it restores the rows.
 */

const REGISTRATION = 'MONEI_AGENT_REGISTRATION_TEST';
const KEYS = [
    'MONEI_API_KEY',
    'MONEI_TEST_API_KEY',
    'MONEI_ACCOUNT_ID',
    'MONEI_TEST_ACCOUNT_ID',
    'MONEI_SIGNING_SECRET',
    'MONEI_TEST_SIGNING_SECRET',
];
// Every row a page load or a General settings save may write.
const CONFIG = [
    ...KEYS,
    'MONEI_AGENT_ENABLED',
    REGISTRATION,
    'MONEI_AGENT_REGISTRATION_LIVE',
    'MONEI_AGENT_AVAILABILITY',
    'MONEI_AGENT_ADMIN_RETRY',
    'MONEI_AGENT_DISABLE_WARNING',
    'MONEI_PRODUCTION_MODE',
    'MONEI_TOKENIZE',
    'MONEI_SHOW_LOGO',
    'MONEI_LOG_LEVEL',
    'MONEI_PAYMENT_ACTION',
    'MONEI_CONNECT_MESSAGES',
    'PS_REWRITING_SETTINGS',
];
const RECONNECT = 'Reconnect with MONEI to sell through AI agents';

const php64 = (value) =>
    `json_decode(base64_decode('${Buffer.from(JSON.stringify(value)).toString('base64')}'), true)`;

let snapshots = 0;

/**
 * Copy the rows to a table of their own. The keys stay inside MySQL, so they
 * never pass through a command line or a test report.
 *
 * @return {string} the table restoreConfig() needs
 */
const snapshotConfig = (names) => {
    snapshots += 1;
    const table = `ps_e2e_agent_config_${snapshots}`;
    mysql(
        `DROP TABLE IF EXISTS ${table}; CREATE TABLE ${table} AS SELECT * FROM ps_configuration WHERE name IN ('${names.join("','")}');`
    );

    return table;
};

const restoreConfig = (names, table) =>
    mysql(
        `DELETE FROM ps_configuration WHERE name IN ('${names.join("','")}'); INSERT INTO ps_configuration SELECT * FROM ${table}; DROP TABLE ${table};`
    );

const setShopValue = (name, value, shop) =>
    psEval(`Configuration::updateValue('${name}', ${php64(value)}, false, 1, ${shop});`);

/**
 * The shop's test registration without its signing secret, which must never reach
 * a test report.
 */
const registrationOf = (shop) => {
    // Through PHP: mysql -B output escapes the backslashes of the JSON.
    const row = psEval(
        `echo (string) Db::getInstance()->getValue("SELECT value FROM "._DB_PREFIX_."configuration WHERE name = '${REGISTRATION}' AND id_shop = ${shop}", false);`
    );
    const state = row ? JSON.parse(row) : {};
    delete state.signingSecret;

    return state;
};

/**
 * Disable the shop's AgentShops with its own keys, as Disconnect does.
 */
const deregister = (shop) =>
    psEval(`Module::getInstanceByName('monei')->agentRegistration(1, ${shop})->deregisterAll();`);

const alerts = async (page) => (await page.locator('.alert').allInnerTexts()).join(' | ');

/**
 * Save the General settings form with the toggle set. The form sits in a
 * collapsed panel, so the radio is set and the form submitted in the page.
 */
const saveToggle = async (page, isOn) => {
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.evaluate((on) => {
            const radio = document.getElementById(`MONEI_AGENT_ENABLED_${on ? 'on' : 'off'}`);
            radio.checked = true;
            radio.form.requestSubmit(radio.form.querySelector('button[name=submitMoneiModule]'));
        }, isOn),
    ]);
    await expect(page.locator('#module_form').first()).toBeAttached({ timeout: 60000 });
};

const profileStatus = async (request, url) =>
    (await request.get(url, { maxRedirects: 0, failOnStatusCode: false })).status();

test.describe('settings: sell through AI agents', () => {
    let configTable;
    // Set only when no shop was registered: afterAll runs also when beforeAll fails,
    // and must not disable an AgentShop this spec did not register.
    let isCleanStart = false;

    test.beforeAll(() => {
        configTable = snapshotConfig(CONFIG);
        // Shops 1 and 2 have their own Connect test keys, in test mode.
        for (const shop of [1, 2]) {
            expect(
                mysql(
                    `SELECT CONCAT(LEFT(value, 3), LENGTH(value)) FROM ps_configuration WHERE name = 'MONEI_TEST_API_KEY' AND id_shop = ${shop};`
                )
            ).toBe('mk_48');
        }
        // A Disconnect leaves '0' and empty rows, which read as never registered.
        expect(
            mysql(
                "SELECT COUNT(*) FROM ps_configuration WHERE name LIKE 'MONEI\\_AGENT\\_%' AND name <> 'MONEI_AGENT_AVAILABILITY' AND IFNULL(value, '') NOT IN ('', '0');"
            )
        ).toBe('0');
        isCleanStart = true;
    });

    test.afterAll(() => {
        if (!isCleanStart) {
            return;
        }
        for (const shop of [1, 2]) {
            deregister(shop);
        }
        restoreConfig(CONFIG, configTable);
    });

    test.describe.serial('a registered shop (test 21)', () => {
        let profileUrl;

        test('toggle on registers the AgentShop on dev, and its profile answers 200', async ({
            page,
            request,
        }) => {
            // Bug caught: the toggle saves without a registration, so MONEI never
            // sends an agent call (contract v1.2 test 21, required).
            await openModuleConfiguration(page, { shop: 1 });
            await saveToggle(page, true);

            const state = registrationOf(1);
            expect(state.httpStatus).toBeUndefined();
            expect(state.enabled).toBe(true);
            expect(state.installPrefix).toBe('');
            expect(state.agentShopId).toMatch(/\S/);
            profileUrl = state.profileUrl;
            expect(await page.locator('#monei-agent-profile').getAttribute('href')).toBe(
                profileUrl
            );
            expect(await profileStatus(request, profileUrl)).toBe(200);
        });

        test('the feed URL has index.php only when friendly URLs are off', async ({ page }) => {
            // Bug caught: the merchant copies a feed URL that PrestaShop never routes.
            const feed = page.locator('#monei-agent-feed');
            mysql("UPDATE ps_configuration SET value = '1' WHERE name = 'PS_REWRITING_SETTINGS';");
            await openModuleConfiguration(page, { shop: 1 });
            await expect(feed).toHaveText(`${baseUrl()}/monei-agent-feed.jsonl.gz`);

            mysql("UPDATE ps_configuration SET value = '0' WHERE name = 'PS_REWRITING_SETTINGS';");
            try {
                await openModuleConfiguration(page, { shop: 1 });
                await expect(feed).toHaveText(`${baseUrl()}/index.php/monei-agent-feed.jsonl.gz`);
            } finally {
                mysql(
                    "UPDATE ps_configuration SET value = '1' WHERE name = 'PS_REWRITING_SETTINGS';"
                );
            }
        });

        test('toggle off disables the AgentShop: its profile answers 404', async ({
            page,
            request,
        }) => {
            // Bug caught: a shop that stopped selling stays advertised to agents.
            await openModuleConfiguration(page, { shop: 1 });
            await saveToggle(page, false);

            expect(registrationOf(1).enabled).toBe(false);
            expect(await profileStatus(request, profileUrl)).toBe(404);
        });

        test('Disconnect disables the AgentShop: its profile answers 404', async ({
            page,
            request,
        }) => {
            // Bug caught: Disconnect blanks the keys first, so nothing can disable the
            // AgentShop any more and it stays advertised.
            const keyTable = snapshotConfig(KEYS);
            await openModuleConfiguration(page, { shop: 1 });
            await saveToggle(page, true);
            expect(registrationOf(1).enabled).toBe(true);
            expect(await profileStatus(request, profileUrl)).toBe(200);

            try {
                await Promise.all([
                    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                    page.evaluate(() => {
                        const button = document.querySelector('#monei-disconnect');
                        button.form.requestSubmit(button);
                    }),
                ]);
                expect(await alerts(page)).toContain('MONEI disconnected.');
                expect(await profileStatus(request, profileUrl)).toBe(404);
                expect(
                    mysql(
                        "SELECT value FROM ps_configuration WHERE name = 'MONEI_AGENT_ENABLED' AND id_shop = 1;"
                    )
                ).toBe('0');
            } finally {
                // Disconnect only blanks the rows; the keys stay valid at MONEI.
                restoreConfig(KEYS, keyTable);
            }
            expect(
                mysql(
                    "SELECT CONCAT(LEFT(value, 3), LENGTH(value)) FROM ps_configuration WHERE name = 'MONEI_TEST_API_KEY' AND id_shop = 1;"
                )
            ).toBe('mk_48');
        });

        test('on shop2, toggle on registers its install prefix /shop2', async ({ page }) => {
            // Bug caught: a shop under a virtual URI registers the root, so MONEI
            // sends its agent calls to another shop.
            await openModuleConfiguration(page, { shop: 2 });
            await saveToggle(page, true);

            const state = registrationOf(2);
            expect(state.httpStatus).toBeUndefined();
            expect(state.enabled).toBe(true);
            expect(state.installPrefix).toBe('/shop2');
        });
    });

    test('with "all shops" selected, the toggle save is refused', async ({ page }) => {
        // Bug caught: a save outside one shop writes the toggle for every shop that
        // inherits it, none of them registered.
        await openModuleConfiguration(page, { shop: '' });
        await saveToggle(page, true);

        expect(await alerts(page)).toContain('Select one shop to change AI agent sales.');
        expect(
            mysql(
                "SELECT COUNT(*) FROM ps_configuration WHERE name = 'MONEI_AGENT_ENABLED' AND id_shop IS NULL AND value = '1';"
            )
        ).toBe('0');
    });

    test('availability "no" hides the toggle and the reconnect prompt', async ({ page }) => {
        // Bug caught: a merchant MONEI does not offer agent sales to is shown a
        // toggle that cannot work, or told to reconnect for it (v1.2 Registration 1).
        // A state MONEI refused with 401, which shows the prompt while agents are offered.
        setShopValue(REGISTRATION, JSON.stringify({ httpStatus: 401 }), 1);
        const no = { status: 'no', expiresAt: Math.floor(Date.now() / 1000) + 3600 };
        psEval(
            `Configuration::updateGlobalValue('MONEI_AGENT_AVAILABILITY', ${php64(JSON.stringify(no))});`
        );
        try {
            await openModuleConfiguration(page, { shop: 1 });
            await expect(page.locator('input[name=MONEI_AGENT_ENABLED]')).toHaveCount(0);
            expect(await alerts(page)).not.toContain(RECONNECT);
        } finally {
            mysql(
                `DELETE FROM ps_configuration WHERE name IN ('MONEI_AGENT_AVAILABILITY', '${REGISTRATION}');`
            );
        }
    });

    test('a pk_ key shows the reconnect prompt', async ({ page }) => {
        // Bug caught: a shop on a manual key never learns that agent sales need a
        // Connect key, because MONEI refuses its registration silently.
        const keyTable = snapshotConfig(KEYS);
        setShopValue('MONEI_TEST_API_KEY', `pk_test_${'0'.repeat(32)}`, 1);
        setShopValue('MONEI_AGENT_ENABLED', '1', 1);
        mysql(
            `DELETE FROM ps_configuration WHERE name IN ('${REGISTRATION}', 'MONEI_AGENT_ADMIN_RETRY') AND id_shop = 1;`
        );
        try {
            // The first load retries the registration in the back-office header, after
            // the settings were rendered; the second shows its outcome.
            await openModuleConfiguration(page, { shop: 1 });
            await openModuleConfiguration(page, { shop: 1 });
            expect(registrationOf(1).httpStatus).toBe(401);
            expect(await alerts(page)).toContain(RECONNECT);
            await expect(page.locator('input[name=MONEI_AGENT_ENABLED]')).toHaveCount(2);
        } finally {
            restoreConfig(KEYS, keyTable);
            mysql(
                `DELETE FROM ps_configuration WHERE name IN ('MONEI_AGENT_ENABLED', '${REGISTRATION}', 'MONEI_AGENT_ADMIN_RETRY') AND id_shop = 1;`
            );
        }
    });
});
