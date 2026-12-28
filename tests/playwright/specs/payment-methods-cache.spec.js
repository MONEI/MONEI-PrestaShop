const { test, expect } = require('../utils/test');
const { openModuleConfiguration } = require('../utils/admin');
const { goToPaymentStep } = require('../utils/checkout');
const { isMethodOffered } = require('../utils/customers');
const { requireEnv } = require('../utils/env');
const {
    TABLE,
    readRow,
    seedEntry,
    seedFreshEntry,
    sha256,
    testKeyHash,
} = require('../utils/payment-methods');
const {
    PS_FOLDER,
    countRegisteredAgentShops,
    endMoneiOutage,
    exec,
    installedVersion,
    mysql,
    psEval,
    restoreConfig,
    snapshotConfig,
    withMoneiOutage,
} = require('../utils/ps-cli');
const { addStoreFixture, removeStoreFixture } = require('../utils/webmcp');

/**
 * The stored list of MONEI payment methods, one entry per API key.
 *
 * The unit suite runs the timing rules on an in-memory store, so the SQL of the
 * real store is checked here, the settings pages that ask MONEI, and the checkout.
 *
 * ⚠️ The shops hold real Connect keys. Every test runs between a copy and a restore
 * of the configuration rows, and no real key goes into a command line or a message.
 */

// A trace records what a test types, and one test types a real key.
test.use({ trace: 'off', screenshot: 'off', video: 'off' });

const HASH = 'a'.repeat(64);
const OTHER_HASH = 'b'.repeat(64);

const CARD = { methods: ['card'], cardBrands: ['visa'] };
const BIZUM = { methods: ['bizum'], cardBrands: [] };

const CREDENTIALS = [
    'MONEI_ACCOUNT_ID',
    'MONEI_API_KEY',
    'MONEI_TEST_ACCOUNT_ID',
    'MONEI_TEST_API_KEY',
];
const SWITCHES = {
    MONEI_ALLOW_CARD: 'card',
    MONEI_ALLOW_BIZUM: 'bizum',
    MONEI_ALLOW_APPLE: 'applePay',
    MONEI_ALLOW_GOOGLE: 'googlePay',
    MONEI_ALLOW_PAYPAL: 'paypal',
    MONEI_ALLOW_MULTIBANCO: 'multibanco',
    MONEI_ALLOW_MBWAY: 'mbway',
};
// Every row that a settings save or a page load may write.
const CONFIG = [
    ...CREDENTIALS,
    ...Object.keys(SWITCHES),
    'MONEI_SIGNING_SECRET',
    'MONEI_TEST_SIGNING_SECRET',
    'MONEI_AGENT_ENABLED',
    'MONEI_AGENT_REGISTRATION_TEST',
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
    'MONEI_WEBMCP_ENABLED',
    'MONEI_CARD_WITH_REDIRECT',
    'MONEI_BIZUM_WITH_REDIRECT',
    'MONEI_PAYPAL_WITH_REDIRECT',
    'MONEI_APPLE_PAY_VERIFIED',
    'MONEI_APPLE_PAY_VERIFIED_DATE',
    'MONEI_EXPRESS_ENABLED',
    'MONEI_EXPRESS_LOCATIONS',
    'MONEI_EXPRESS_METHODS',
];

const SAVED = 'Settings saved successfully.';
const OFF_IN_MONEI = 'Off in MONEI';
const NO_ANSWER = 'MONEI did not answer. Try again later.';
const NOTHING_ON = 'No payment method of this module is on in MONEI.';
const REJECTED_KEY = 'MONEI rejected the API key. Check it in the Settings tab.';
const OTHER_ACCOUNT = 'This Account ID does not belong to the API key.';
const WRONG_FORMAT = 'The format of the API key is not valid. Check it in the Settings tab.';

const fakeKey = (digit) => `pk_test_${digit.repeat(32)}`;
const FAKE_LIVE_KEY = `pk_live_${'0'.repeat(32)}`;
const INVALID_FORMAT_KEY = `${fakeKey('0')}\x7f`;
const now = () => Math.floor(Date.now() / 1000);

const deleteEntries = () => mysql(`DELETE FROM ${TABLE};`);

/**
 * Write configuration values, of shop 1 unless told otherwise.
 *
 * @param {Object<string, string>} values  - Values by name
 * @param {number[]}               [shops] - Shop ids, 0 for the rows of no shop
 */
const setValues = (values, shops = [1]) =>
    psEval(
        `$values = json_decode(base64_decode('${Buffer.from(JSON.stringify(values)).toString('base64')}'), true);` +
            `foreach ([${shops.join(', ')}] as $shop) { foreach ($values as $name => $value) {` +
            '$shop ? Configuration::updateValue($name, $value, false, 1, $shop) : Configuration::updateGlobalValue($name, $value);' +
            '} }'
    );

const inShop = (shop) => (shop ? `id_shop = ${shop}` : 'id_shop IS NULL AND id_shop_group IS NULL');

/**
 * The value in the row of one shop, 0 for the row of no shop.
 */
const readValue = (name, shop = 1) =>
    mysql(`SELECT value FROM ps_configuration WHERE name = '${name}' AND ${inShop(shop)};`);

/**
 * A switch for a method that the account does not offer. Not Apple Pay: a save with
 * it on registers the domain at MONEI.
 */
const findSwitchOffInMonei = () =>
    Object.keys(SWITCHES).find(
        (name) => name !== 'MONEI_ALLOW_APPLE' && !isMethodOffered(SWITCHES[name])
    );
const LABELS = {
    MONEI_ALLOW_CARD: 'Credit Card',
    MONEI_ALLOW_BIZUM: 'Bizum',
    MONEI_ALLOW_APPLE: 'Apple Pay',
    MONEI_ALLOW_GOOGLE: 'Google Pay',
    MONEI_ALLOW_PAYPAL: 'PayPal',
    MONEI_ALLOW_MULTIBANCO: 'Multibanco',
    MONEI_ALLOW_MBWAY: 'MB Way',
};
const ALL_OFFERED = 'environmental: the MONEI test account offers every method.';

/**
 * The MONEI options of the payment step that is open.
 */
const readMoneiOptions = (page) =>
    page
        .locator('input[name="payment-option"][data-module-name^="monei-"]')
        .evaluateAll((inputs) => inputs.map((input) => input.dataset.moduleName));

/**
 * Seconds until the shop answers a page. The module asks MONEI before the first byte,
 * so the time that the browser needs for the page does not count.
 */
const timePage = async (page, path) => {
    const start = Date.now();
    await page.goto(path, { waitUntil: 'commit' });
    const seconds = (Date.now() - start) / 1000;
    await page.waitForLoadState('domcontentloaded');

    return seconds;
};

const readAlerts = async (page) => (await page.locator('.alert').allInnerTexts()).join(' | ');

/**
 * Change fields of a settings form that is open, and save it. The form can sit in a
 * hidden tab or a collapsed panel, so this happens in the page.
 *
 * @param {import('@playwright/test').Page}  page   - Page
 * @param {string}                           submit - Name of the submit button
 * @param {Object<string, string|boolean>}   fields - Values by name, a boolean for a switch
 * @return {Promise<string>} The alerts of the page after the save
 */
const saveSettings = async (page, submit, fields) => {
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.evaluate(
            ([name, values]) => {
                const button = document.querySelector(`button[name="${name}"]`);
                for (const [field, value] of Object.entries(values)) {
                    if (typeof value === 'boolean') {
                        document.getElementById(`${field}_${value ? 'on' : 'off'}`).checked = true;
                    } else {
                        button.form.elements[field].value = value;
                    }
                }
                button.form.requestSubmit(button);
            },
            [submit, fields]
        ),
    ]);
    await expect(page.locator('#module_form').first()).toBeAttached({ timeout: 60000 });

    return readAlerts(page);
};
const saveMethods = (page, fields) => saveSettings(page, 'submitMoneiModuleGateways', fields);
const saveCredentials = (page, fields) => saveSettings(page, 'submitMoneiModule', fields);

/**
 * Click the refresh button of the settings page that is open.
 *
 * @return {Promise<string>} The alerts of the page after it
 */
const refreshMethods = async (page) => {
    await page.locator('a[href="#panel-conf-2"]').click();
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.locator('#monei-refresh-methods').click(),
    ]);
    await expect(page.locator('#module_form').first()).toBeAttached({ timeout: 60000 });

    return readAlerts(page);
};

/**
 * Run PHP in the settings of shop 1 while MONEI answers 400 to each call: the account
 * has no payment method. The dev API cannot give this answer.
 *
 * @param {string} code - PHP that echoes JSON
 */
const withAllMethodsOff = (code) =>
    JSON.parse(
        psEval(
            "Module::getInstanceByName('monei');" +
                'Shop::setContext(Shop::CONTEXT_SHOP, 1); Context::getContext()->shop = new Shop(1); Context::getContext()->employee = new Employee(1);' +
                "$list = new ReflectionProperty('PsMonei\\Service\\Monei\\MoneiService', 'paymentMethodList'); $list->setAccessible(true);" +
                '$list->setValue(null, new PsMonei\\Service\\Monei\\PaymentMethodList(new PsMonei\\Repository\\PaymentMethodStore(),' +
                "  static function () { return ['status' => 400, 'body' => '{\"message\":\"No payment methods\"}']; }, 'time', ['Monei', 'logWarning']));" +
                code
        )
    );

/**
 * What the checkout of shop 1 offers to a buyer in a country, by option name. Without
 * a page: the dev shop does not deliver to each country.
 *
 * @param {string} country - ISO code
 * @return {Object<string, object>} The payment options of the module
 */
const readOptionsIn = (country) =>
    JSON.parse(
        psEval(
            "Module::getInstanceByName('monei'); $context = Context::getContext();" +
                "$context->container = PrestaShop\\PrestaShop\\Adapter\\ContainerBuilder::getContainer('front', _PS_MODE_DEV_);" +
                "$context->currency = new Currency(Currency::getIdByIsoCode('EUR')); $context->cart = new Cart(); $context->customer = new Customer();" +
                `$context->country = new Country(Country::getByIso('${country}'));` +
                "echo json_encode(array_column(Monei::getService('service.payment.option')->getPaymentOptions() ?? [], null, 'name'), JSON_FORCE_OBJECT);"
        )
    );

/**
 * Run PHP with the real store in `$store` and the key hash in `$hash`.
 */
const withStore = (code) =>
    psEval(
        `Module::getInstanceByName('monei'); $store = new \\PsMonei\\Repository\\PaymentMethodStore(); $hash = '${HASH}';` +
            `$card = ['methods' => ['card'], 'cardBrands' => ['visa']]; $bizum = ['methods' => ['bizum'], 'cardBrands' => []];${code}`
    );

test.beforeAll(() => {
    exec(['test', '-f', `${PS_FOLDER}/modules/monei/src/Repository/PaymentMethodStore.php`]);
    expect(
        installedVersion(),
        'the module on the shop is not upgraded to the version of its files'
    ).toBe(psEval("echo Module::getInstanceByName('monei')->version;"));
    expect(mysql(`SHOW TABLES LIKE '${TABLE}';`), 'the upgrade did not create the table').toBe(
        TABLE
    );
    expect(countRegisteredAgentShops(), 'a key change would reach real AgentShops').toBe('0');
    // A copy made now would replace the real keys for good.
    expect(
        mysql("SHOW TABLES LIKE 'ps\\_e2e\\_config\\_%';"),
        'a run that was stopped did not restore the configuration'
    ).toBe('');
    for (const shop of [1, 2]) {
        expect(
            mysql(
                `SELECT CONCAT(LEFT(value, 3), LENGTH(value)) FROM ps_configuration WHERE name = 'MONEI_TEST_API_KEY' AND ${inShop(shop)};`
            ),
            `shop ${shop} has its Connect test key`
        ).toBe('mk_48');
    }
    endMoneiOutage();
});

let configTable;

// Test mode with the shops' own test keys, and on what the account offers. Apple Pay
// is off: with it on, a save also registers the domain at MONEI.
test.beforeEach(() => {
    const state = { MONEI_PRODUCTION_MODE: '0' };
    for (const [name, method] of Object.entries(SWITCHES)) {
        state[name] = method !== 'applePay' && isMethodOffered(method) ? '1' : '0';
    }
    configTable = snapshotConfig(CONFIG);
    setValues(state, [0, 1, 2]);
    deleteEntries();
});

test.afterEach(() => {
    if (configTable) {
        restoreConfig(CONFIG, configTable);
        configTable = undefined;
    }
});

test.afterAll(() => {
    endMoneiOutage();
    deleteEntries();
});

test.describe('payment method store', () => {
    // Bug caught: every waiting buyer calls MONEI, or a request that died blocks the
    // refresh for good.
    test('one request claims a due entry, and the claim ends after 30 s', () => {
        seedEntry(HASH, { list: CARD, answeredAt: 700, result: 'methods', nextCallAt: 1000 });
        seedEntry(OTHER_HASH, { list: BIZUM, answeredAt: 700, result: 'methods', nextCallAt: 900 });

        const claims = withStore(
            'echo json_encode([$store->claim($hash, 1000, 1030), $store->claim($hash, 1029, 1059), $store->claim($hash, 1030, 1060)]);'
        );

        expect(JSON.parse(claims)).toEqual([true, false, true]);
        expect(readRow(HASH).nextCallAt).toBe(1060);
        expect(readRow(OTHER_HASH).nextCallAt, 'the claim is for one key').toBe(900);
    });

    // Bug caught: a slow old answer brings back a method that is off.
    test('an older answer loses to a newer list, before and after a failure', () => {
        withStore(
            "$store->saveAnswer($hash, 'methods', $bizum, 200, 500);" +
                "$store->saveAnswer($hash, 'methods', $card, 100, 400);" +
                "$store->saveFailure($hash, 'no_answer', 300, 330);" +
                "$store->saveAnswer($hash, 'methods', $card, 100, 400);"
        );

        expect(readRow(HASH)).toEqual({
            list: BIZUM,
            answeredAt: 200,
            result: 'no_answer',
            startedAt: 300,
            nextCallAt: 330,
        });
    });

    test('an older answer loses to a newer "none", before and after a failure', () => {
        withStore(
            "$store->saveAnswer($hash, 'none', null, 200, 500);" +
                "$store->saveAnswer($hash, 'methods', $card, 100, 400);" +
                "$store->saveFailure($hash, 'no_answer', 300, 330);" +
                "$store->saveAnswer($hash, 'methods', $card, 100, 400);"
        );

        expect(readRow(HASH)).toEqual({
            list: null,
            answeredAt: 200,
            result: 'no_answer',
            startedAt: 300,
            nextCallAt: 330,
        });
    });

    // Bug caught: one false 401 throws away a good list.
    test('an older good answer replaces a later rejected key', () => {
        withStore(
            "$store->saveFailure($hash, 'key_rejected', 200, 3800);" +
                "$store->saveAnswer($hash, 'methods', $card, 100, 400);"
        );

        expect(readRow(HASH)).toEqual({
            list: CARD,
            answeredAt: 100,
            result: 'methods',
            startedAt: 100,
            nextCallAt: 400,
        });
    });

    // Bug caught: a save in the same second as a checkout call loses its result.
    test('of two results from the same second the last one stays', () => {
        withStore(
            "$store->saveAnswer($hash, 'methods', $card, 100, 400);" +
                "$store->saveAnswer($hash, 'methods', $bizum, 100, 160);"
        );
        const answered = { list: BIZUM, answeredAt: 100, startedAt: 100 };
        expect(readRow(HASH)).toEqual({ ...answered, result: 'methods', nextCallAt: 160 });

        withStore("$store->saveFailure($hash, 'no_answer', 100, 0);");
        expect(readRow(HASH)).toEqual({ ...answered, result: 'no_answer', nextCallAt: 0 });
    });

    // Bug caught: a slow failure puts a pause on an entry that MONEI answered since.
    test('an older failure changes nothing', () => {
        withStore(
            "$store->saveAnswer($hash, 'methods', $card, 200, 500);" +
                "$store->saveFailure($hash, 'key_rejected', 100, 3700);"
        );
        const answered = {
            list: CARD,
            answeredAt: 200,
            result: 'methods',
            startedAt: 200,
            nextCallAt: 500,
        };
        expect(readRow(HASH)).toEqual(answered);

        withStore(
            "$store->saveFailure($hash, 'no_answer', 300, 330);" +
                "$store->saveFailure($hash, 'key_rejected', 250, 3850);"
        );
        expect(readRow(HASH)).toEqual({
            ...answered,
            result: 'no_answer',
            startedAt: 300,
            nextCallAt: 330,
        });
    });

    // Bug caught: escaping changes a name in the list, "none" is stored as a broken
    // entry, or a caller that compares strictly gets the strings of the database.
    test('find() returns the stored list and types, and "none" clears the list', () => {
        const entries = withStore(
            "$list = ['methods' => ['card', \"it's <new>\"], 'cardBrands' => ['visa']];" +
                "$store->saveAnswer($hash, 'methods', $list, 100, 400); $entries = [$store->find($hash)];" +
                "$store->saveAnswer($hash, 'none', null, 200, 500); $entries[] = $store->find($hash);" +
                'echo json_encode($entries);'
        );

        expect(JSON.parse(entries)).toEqual([
            {
                list: { methods: ['card', "it's <new>"], cardBrands: ['visa'] },
                answeredAt: 100,
                result: 'methods',
                nextCallAt: 400,
            },
            { list: null, answeredAt: 200, result: 'none', nextCallAt: 500 },
        ]);
    });

    // Bug caught: a broken entry breaks the checkout, or hides the methods while its
    // rejected key waits.
    for (const { list, result } of [
        { list: '{bad', result: 'methods' },
        { list: '"x"', result: 'key_rejected' },
    ]) {
        test(`a stored list ${list} after "${result}" is no entry, and its row goes`, () => {
            seedEntry(HASH, { list, answeredAt: 100, result, startedAt: 200, nextCallAt: 3800 });

            expect(withStore('echo json_encode($store->find($hash));')).toBe('null');
            expect(readRow(HASH)).toBeNull();
        });
    }
});

test.describe('settings save', () => {
    // Bug caught: the save checks the stored list, so a method that was just turned on
    // in MONEI is "not enabled" for 5 minutes.
    test('turning a method on asks MONEI and not the stored list', async ({ page }) => {
        test.skip(!isMethodOffered('card'), 'environmental: the test account offers no card.');
        setValues({ MONEI_ALLOW_CARD: '0' });
        seedFreshEntry(testKeyHash(1), BIZUM);

        await openModuleConfiguration(page);
        const alerts = await saveMethods(page, { MONEI_ALLOW_CARD: true });

        expect(alerts).toContain(SAVED);
        expect(alerts).not.toContain(OFF_IN_MONEI);
        expect(readValue('MONEI_ALLOW_CARD')).toBe('1');
        expect(readRow(testKeyHash(1)).list.methods).toContain('card');
    });

    // Bug caught: the module turns the switch of the merchant off.
    test('a method that is off in MONEI stays on in the shop, with a notice', async ({ page }) => {
        const name = findSwitchOffInMonei();
        test.skip(!name, ALL_OFFERED);

        await openModuleConfiguration(page);
        const alerts = await saveMethods(page, { [name]: true });

        expect(alerts).toContain(SAVED);
        expect(alerts).toContain(`${OFF_IN_MONEI}: ${LABELS[name]}. Buyers see a method only`);
        expect(readValue(name)).toBe('1');
    });

    // Bug caught: "all methods are off" refuses the save, turns the switches off, or
    // blames the Account ID.
    test('a 400 of MONEI saves both tabs and names the methods', () => {
        setValues({
            ...Object.fromEntries(Object.keys(SWITCHES).map((name) => [name, '0'])),
            MONEI_ALLOW_CARD: '1',
        });

        const [methodsTab, settingsTab] = withAllMethodsOff(
            // What the form of the tab posts, with the changed fields.
            '$save = static function (int $tab, array $changed) { return Closure::bind(function () use ($tab, $changed) {' +
                '  $_POST = array_merge($tab === 1 ? $this->settingsFormValues() : $this->getConfigFormGatewaysValues(), $changed);' +
                '  return $this->postProcess($tab);' +
                '}, new Monei(), Monei::class)(); };' +
                "echo json_encode([$save(2, ['MONEI_ALLOW_BIZUM' => '1']), $save(1, ['MONEI_TEST_ACCOUNT_ID' => 'e2e-other-account'])]);"
        );

        for (const alerts of [methodsTab, settingsTab]) {
            expect(alerts).toContain(SAVED);
            expect(alerts).toContain(`${OFF_IN_MONEI}: Credit Card, Bizum. Buyers see`);
            expect(alerts).not.toContain(OTHER_ACCOUNT);
        }
        expect(
            ['MONEI_ALLOW_CARD', 'MONEI_ALLOW_BIZUM', 'MONEI_TEST_ACCOUNT_ID'].map((name) =>
                readValue(name)
            )
        ).toEqual(['1', '1', 'e2e-other-account']);
    });

    // Bug caught: the change is lost but the page says saved, an outage refuses the
    // keys, or it reads as "every method is off".
    test('without an answer of MONEI both tabs save, and the next checkout asks again', async ({
        page,
    }) => {
        const keyHash = testKeyHash(1);
        const expectListKept = ({ list, answeredAt }) =>
            expect(readRow(keyHash)).toEqual({
                list,
                answeredAt,
                result: 'no_answer',
                startedAt: expect.any(Number),
                nextCallAt: 0,
            });
        const isMultibancoOn = !isMethodOffered('multibanco');
        await openModuleConfiguration(page);

        await withMoneiOutage(async () => {
            let entry = seedFreshEntry(keyHash, CARD);
            let alerts = await saveMethods(page, { MONEI_ALLOW_MULTIBANCO: isMultibancoOn });
            expect(alerts).toContain(SAVED);
            expect(alerts).toContain(NO_ANSWER);
            expect(alerts).not.toContain(OFF_IN_MONEI);
            expect(readValue('MONEI_ALLOW_MULTIBANCO') === '1').toBe(isMultibancoOn);
            expectListKept(entry);

            entry = seedFreshEntry(keyHash, CARD);
            alerts = await saveCredentials(page, { MONEI_TEST_ACCOUNT_ID: 'e2e-other-account' });
            expect(alerts).toContain(SAVED);
            expect(alerts).toContain(NO_ANSWER);
            expect(alerts).not.toContain(OFF_IN_MONEI);
            expect(readValue('MONEI_TEST_ACCOUNT_ID')).toBe('e2e-other-account');
            expectListKept(entry);
        });
    });

    // Bug caught: a merchant whose key was revoked cannot save the settings.
    test('a stored key that MONEI rejects does not refuse the save', async ({ page }) => {
        setValues({ MONEI_TEST_API_KEY: fakeKey('0') });

        await openModuleConfiguration(page);
        const alerts = await saveCredentials(page, { MONEI_TEST_ACCOUNT_ID: 'e2e-other-account' });

        expect(alerts).toContain(SAVED);
        expect(alerts).toContain(REJECTED_KEY);
        expect(readValue('MONEI_TEST_ACCOUNT_ID')).toBe('e2e-other-account');
    });

    // Bug caught: the card form breaks without a reason, or the Settings tab reads the
    // method switches from its own form, which does not post them.
    test('a wrong Account ID is saved with a warning, beside the methods that are off', async ({
        page,
    }) => {
        const name = findSwitchOffInMonei();
        if (name) {
            setValues({ [name]: '1' });
        }

        await openModuleConfiguration(page);
        const alerts = await saveCredentials(page, { MONEI_TEST_ACCOUNT_ID: 'e2e-other-account' });

        expect(alerts).toContain(SAVED);
        expect(alerts).toContain(OTHER_ACCOUNT);
        expect(readValue('MONEI_TEST_ACCOUNT_ID')).toBe('e2e-other-account');
        test.skip(!name, ALL_OFFERED);
        expect(alerts).toContain(`${OFF_IN_MONEI}: ${LABELS[name]}. Buyers see a method only`);
    });

    // Bug caught: a shop without keys asks MONEI with an empty key, or cannot leave
    // live mode, which our own "clear the Live fields" text asks for.
    test('a shop without keys switches to test mode without a call', async ({ page }) => {
        setValues({
            MONEI_PRODUCTION_MODE: '1',
            ...Object.fromEntries(CREDENTIALS.map((name) => [name, ''])),
        });

        await openModuleConfiguration(page);
        const alerts = await saveCredentials(page, { MONEI_PRODUCTION_MODE: false });

        expect(alerts).toContain(SAVED);
        expect(alerts).not.toContain(NO_ANSWER);
        expect(readValue('MONEI_PRODUCTION_MODE')).not.toBe('1');
        expect(mysql(`SELECT COUNT(*) FROM ${TABLE};`)).toBe('0');
    });

    // Bug caught: the form never shows a connected key, so its empty field reads as a
    // change and every save of a connected shop calls MONEI.
    test('a save that changes no credential makes no call', async ({ page }) => {
        const entry = seedFreshEntry(testKeyHash(1), BIZUM);
        setValues({ MONEI_LOG_LEVEL: '3' });

        await openModuleConfiguration(page);
        const alerts = await saveCredentials(page, { MONEI_LOG_LEVEL: '2' });

        expect(alerts).toContain(SAVED);
        expect(readValue('MONEI_LOG_LEVEL')).toBe('2');
        expect(readRow(testKeyHash(1))).toEqual(entry);
    });

    // Bug caught: a typing error replaces a working key, and the AgentShop and the signing
    // secret of that key go. MONEI is not asked about the key of the other mode.
    test('a new key with a wrong format is refused in both modes', async ({ page }) => {
        setValues({ MONEI_ACCOUNT_ID: 'e2e-live-account', MONEI_API_KEY: FAKE_LIVE_KEY });
        const readStored = () => [
            testKeyHash(1),
            readValue('MONEI_API_KEY'),
            sha256(readValue('MONEI_TEST_SIGNING_SECRET')),
        ];
        const stored = readStored();

        await openModuleConfiguration(page);
        for (const [name, key, error] of [
            ['MONEI_TEST_API_KEY', INVALID_FORMAT_KEY, 'Invalid test credentials.'],
            ['MONEI_API_KEY', `${FAKE_LIVE_KEY}\x7f`, 'Invalid production credentials.'],
        ]) {
            const alerts = await saveCredentials(page, { [name]: key });
            expect(alerts).toContain(error);
            expect(alerts).not.toContain(SAVED);
            expect(readStored()).toEqual(stored);
        }
        expect(mysql(`SELECT COUNT(*) FROM ${TABLE};`)).toBe('0');
    });

    // Bug caught: the merchant waits for the end of an outage, and the key is wrong.
    test('a stored key with a wrong format gives the advice to check it', async ({ page }) => {
        setValues({ MONEI_TEST_API_KEY: INVALID_FORMAT_KEY });
        await openModuleConfiguration(page);
        expect(await readAlerts(page)).toContain(WRONG_FORMAT);

        const refreshAlerts = await refreshMethods(page);
        expect(refreshAlerts).toContain(WRONG_FORMAT);
        expect(refreshAlerts).not.toContain(NO_ANSWER);

        for (const alerts of [
            await saveMethods(page, { MONEI_ALLOW_MULTIBANCO: !isMethodOffered('multibanco') }),
            await saveCredentials(page, { MONEI_TEST_ACCOUNT_ID: 'e2e-other-account' }),
        ]) {
            expect(alerts).toContain(SAVED);
            expect(alerts).toContain(WRONG_FORMAT);
            expect(alerts).not.toContain(NO_ANSWER);
        }
    });

    // Bug caught: live mode is checked with the test key, and a wrong live key is stored.
    test('a wrong live key is refused, and the shop stays in test mode', async ({ page }) => {
        const entry = seedFreshEntry(testKeyHash(1), CARD);

        await openModuleConfiguration(page);
        const alerts = await saveCredentials(page, {
            MONEI_PRODUCTION_MODE: true,
            MONEI_ACCOUNT_ID: 'e2e-live-account',
            MONEI_API_KEY: FAKE_LIVE_KEY,
        });

        expect(alerts).toContain('Invalid production credentials.');
        expect(alerts).not.toContain(SAVED);
        expect(readValue('MONEI_PRODUCTION_MODE')).not.toBe('1');
        expect(readValue('MONEI_API_KEY')).not.toBe(FAKE_LIVE_KEY);
        expect(readRow(testKeyHash(1))).toEqual(entry);
    });

    // Bug caught: only a changed key counts as a change, and the merchant goes live with
    // a key that MONEI rejects and sees no warning.
    test('a switch to live mode checks the stored live key', async ({ page }) => {
        setValues({ MONEI_ACCOUNT_ID: 'e2e-live-account', MONEI_API_KEY: FAKE_LIVE_KEY });

        await openModuleConfiguration(page);
        const alerts = await saveCredentials(page, { MONEI_PRODUCTION_MODE: true });

        expect(alerts).toContain(SAVED);
        expect(alerts).toContain(REJECTED_KEY);
        expect(readValue('MONEI_PRODUCTION_MODE')).toBe('1');
    });

    // Bug caught: a shop goes live without a key, or loses the Account ID of its key.
    test('a key without its Account ID, or live mode without a key, is refused', async ({
        page,
    }) => {
        setValues({ MONEI_ACCOUNT_ID: '', MONEI_API_KEY: '' });
        const accountId = readValue('MONEI_TEST_ACCOUNT_ID');

        await openModuleConfiguration(page);
        let alerts = await saveCredentials(page, {
            MONEI_PRODUCTION_MODE: true,
            MONEI_ACCOUNT_ID: 'e2e-live-account',
        });
        expect(alerts).toContain('Production environment cannot be enabled');
        expect(readValue('MONEI_PRODUCTION_MODE')).not.toBe('1');

        await openModuleConfiguration(page);
        alerts = await saveCredentials(page, { MONEI_TEST_ACCOUNT_ID: '' });
        expect(alerts).toContain('must be provided together');
        expect(readValue('MONEI_TEST_ACCOUNT_ID')).toBe(accountId);
    });

    test.describe('multistore', () => {
        // Bug caught: the save asks with the old key, or with the key of the default shop.
        test('a new key of shop 2 is checked itself', async ({ page }) => {
            const newKey = requireEnv('MONEI_TEST_API_KEY', 'The Connect test key of shop 1.');
            const [oldHash1, oldHash2] = ['1', '2'].map((digit) => sha256(fakeKey(digit)));
            setValues({ MONEI_TEST_API_KEY: fakeKey('1') }, [1]);
            setValues({ MONEI_TEST_API_KEY: fakeKey('2') }, [2]);
            const entries = [seedFreshEntry(oldHash1, CARD), seedFreshEntry(oldHash2, BIZUM)];

            await openModuleConfiguration(page, { shop: 2 });
            const alerts = await saveCredentials(page, { MONEI_TEST_API_KEY: newKey });

            expect(alerts).toContain(SAVED);
            expect(testKeyHash(2)).toBe(sha256(newKey));
            expect(readRow(sha256(newKey)).result).toBe('methods');
            expect([readRow(oldHash1), readRow(oldHash2)]).toEqual(entries);
        });

        // Bug caught: a typing error empties the checkout, or the save checks the stored key.
        test('a wrong key typed in shop 2 is refused', async ({ page }) => {
            const hashes = [testKeyHash(1), testKeyHash(2)];
            const entry = seedFreshEntry(hashes[0], CARD);

            await openModuleConfiguration(page, { shop: 2 });
            const alerts = await saveCredentials(page, { MONEI_TEST_API_KEY: fakeKey('0') });

            expect(alerts).toContain('Invalid test credentials.');
            expect(alerts).not.toContain(SAVED);
            expect([testKeyHash(1), testKeyHash(2)]).toEqual(hashes);
            expect(readRow(hashes[0])).toEqual(entry);
        });

        // Bug caught: "All shops" has no key of its own, and the save uses the one of a shop.
        test('with "all shops" selected and no key there, a save makes no call', async ({
            page,
        }) => {
            mysql(
                `DELETE FROM ps_configuration WHERE name IN ('${CREDENTIALS.join("','")}') AND ${inShop(0)};`
            );
            const hashes = [testKeyHash(1), testKeyHash(2)];
            const entries = hashes.map((keyHash) => seedFreshEntry(keyHash, CARD));
            const isMultibancoOn = !isMethodOffered('multibanco');

            await openModuleConfiguration(page, { shop: '' });
            const alerts = await saveMethods(page, { MONEI_ALLOW_MULTIBANCO: isMultibancoOn });

            expect(alerts).toContain(SAVED);
            expect(alerts).toContain('There is no API key here.');
            expect(readValue('MONEI_ALLOW_MULTIBANCO', 0) === '1').toBe(isMultibancoOn);
            expect(hashes.map(readRow)).toEqual(entries);
            expect(mysql(`SELECT COUNT(*) FROM ${TABLE};`)).toBe('2');
        });
    });
});

test.describe('refresh', () => {
    // Bug caught: the refresh waits for the end of the pause, so a merchant who corrected
    // the key in MONEI sees no method for 1 hour.
    test('the button asks MONEI during a pause, and the checkout shows the answer', async ({
        page,
    }) => {
        test.skip(!isMethodOffered('card'), 'environmental: the test account offers no card.');
        const keyHash = testKeyHash(1);
        const startedAt = now() - 60;
        seedEntry(keyHash, { result: 'key_rejected', startedAt, nextCallAt: startedAt + 3600 });

        await openModuleConfiguration(page);
        await page.locator('a[href="#panel-conf-2"]').click();
        await page.locator('#monei-refresh-methods').click();
        const result = page.locator('.alert', { hasText: 'On in MONEI: ' });
        await expect(result).toBeVisible();

        const names = Object.keys(SWITCHES)
            .filter((name) => isMethodOffered(SWITCHES[name]))
            .map((name) => LABELS[name]);
        const [, shownNames, checkedAt] = (await result.innerText()).match(
            /On in MONEI: (.+)\. Checked at (.+)\. Changed it in MONEI/
        );
        expect(shownNames.split(', ').sort()).toEqual(names.sort());
        expect(checkedAt).toMatch(/\d{1,2}:\d{2}/);
        expect(await readAlerts(page)).not.toContain(REJECTED_KEY);

        const row = readRow(keyHash);
        expect(row.result).toBe('methods');
        // 60 s from the end of the call, and a call takes 5 s at most.
        expect(row.nextCallAt - row.startedAt).toBeGreaterThanOrEqual(60);
        expect(row.nextCallAt - row.startedAt).toBeLessThanOrEqual(66);

        await goToPaymentStep(page);
        expect(await readMoneiOptions(page)).toContain('monei-card');
    });

    // Bug caught: the page says that no method is on in MONEI after a call that failed.
    test('without an answer the button says so and changes nothing', async ({ page }) => {
        const entry = seedFreshEntry(testKeyHash(1), CARD);
        await openModuleConfiguration(page);

        await withMoneiOutage(async () => {
            const alerts = await refreshMethods(page);
            expect(alerts).toContain(NO_ANSWER);
            expect(alerts).not.toContain(NOTHING_ON);
        });
        expect(readRow(testKeyHash(1))).toEqual(entry);
    });

    // Bug caught: the page says "On in MONEI: ." and looks like a success.
    test('with all methods off in MONEI the button says so', () => {
        const alert = withAllMethodsOff(
            "echo json_encode(Closure::bind(function () { return $this->refreshPaymentMethods(); }, Module::getInstanceByName('monei'), Monei::class)());"
        );

        expect(alert).toContain(NOTHING_ON);
        expect(alert).toContain('alert-warning');
    });

    // Bug caught: the shop asks MONEI with an empty key, and the page blames the key.
    test('without a key the button asks for one', async ({ page }) => {
        setValues(Object.fromEntries(CREDENTIALS.map((name) => [name, ''])));
        await openModuleConfiguration(page);

        const alerts = await refreshMethods(page);

        expect(alerts).toContain('There is no API key here.');
        expect(alerts).not.toContain(REJECTED_KEY);
    });

    // Bug caught: opening the settings page calls MONEI, or a rejected key stays unseen.
    test('opening the page warns about a rejected key and makes no call', async ({ page }) => {
        const keyHash = testKeyHash(1);
        const startedAt = now() - 4000;
        seedEntry(keyHash, { result: 'key_rejected', startedAt, nextCallAt: startedAt + 3600 });
        const entry = readRow(keyHash);

        await openModuleConfiguration(page);

        expect(await readAlerts(page)).toContain(REJECTED_KEY);
        expect(readRow(keyHash)).toEqual(entry);
    });
});

test.describe('checkout', () => {
    // Bug caught: the checkout always reads the test key, and a live shop shows the
    // wrong methods.
    test('the payment step shows the list of the current mode', async ({ page }) => {
        setValues({
            MONEI_PRODUCTION_MODE: '1',
            MONEI_API_KEY: FAKE_LIVE_KEY,
            MONEI_ACCOUNT_ID: 'e2e-live-account',
            MONEI_ALLOW_CARD: '1',
            MONEI_ALLOW_BIZUM: '1',
        });
        seedFreshEntry(sha256(FAKE_LIVE_KEY), CARD);
        seedFreshEntry(testKeyHash(1), BIZUM);

        await goToPaymentStep(page);
        expect(await readMoneiOptions(page)).toEqual(['monei-card']);

        setValues({ MONEI_PRODUCTION_MODE: '0' });
        await page.reload({ waitUntil: 'domcontentloaded' });
        expect(await readMoneiOptions(page)).toEqual(['monei-bizum']);
    });

    // Bug caught: a shop without an Account ID shows payment forms that cannot load.
    test('without an Account ID the checkout offers no MONEI method', () => {
        setValues({ MONEI_ALLOW_CARD: '1' });
        seedFreshEntry(testKeyHash(1), CARD);
        expect(Object.keys(readOptionsIn('ES'))).toEqual(['card']);

        setValues({ MONEI_TEST_ACCOUNT_ID: '' });
        expect(readOptionsIn('ES')).toEqual({});
    });

    // Bug caught: a wrong country code hides both methods from each buyer.
    test('a buyer in Portugal gets Multibanco and MB WAY, and no Bizum', () => {
        setValues({
            MONEI_ALLOW_BIZUM: '1',
            MONEI_ALLOW_MULTIBANCO: '1',
            MONEI_ALLOW_MBWAY: '1',
        });
        seedFreshEntry(testKeyHash(1), {
            methods: ['bizum', 'multibanco', 'mbway'],
            cardBrands: [],
        });

        expect(Object.keys(readOptionsIn('PT'))).toEqual(['multibanco', 'mbway']);
    });

    // Bug caught: "Visa" from MONEI does not match the logo and the saved cards, which use
    // "visa", or a list without brands leaves the card without a logo.
    test('the card logo shows the brands of the list, or the default ones', () => {
        setValues({ MONEI_ALLOW_CARD: '1' });
        const readLogoBrands = (cardBrands) => {
            seedFreshEntry(testKeyHash(1), { methods: ['card'], cardBrands });

            return new URL(readOptionsIn('ES').card.logo).searchParams.get('brands');
        };

        expect(readLogoBrands(['Visa'])).toBe('visa');
        expect(readLogoBrands([])).toBe(
            'visa,mastercard,amex,discover,diners,jcb,unionpay,maestro'
        );
    });

    test.describe('beside another payment method', () => {
        // One call without an answer ends after 3 s, two after 6 s.
        const ONE_CALL = 5;
        const CART = '/cart?action=show';
        const EXPRESS = {
            MONEI_ALLOW_GOOGLE: '1',
            MONEI_EXPRESS_ENABLED: '1',
            MONEI_EXPRESS_LOCATIONS: 'product,cart,checkout',
            MONEI_EXPRESS_METHODS: 'googlePay',
        };
        const seedDueEntry = (keyHash, list) => {
            const answeredAt = now() - 600;
            seedEntry(keyHash, {
                list,
                answeredAt,
                result: 'methods',
                nextCallAt: answeredAt + 300,
            });

            return readRow(keyHash);
        };

        let fixture;
        test.beforeAll(() => {
            fixture = addStoreFixture();
        });
        test.afterAll(() => removeStoreFixture(fixture));

        // Bug caught: an outage breaks another payment method, or one page waits for
        // several calls in a row.
        test('an outage without a stored list costs one call, and bank wire works', async ({
            page,
        }) => {
            const keyHash = testKeyHash(1);
            setValues({ ...EXPRESS, MONEI_ALLOW_CARD: '1', MONEI_ALLOW_BIZUM: '1' });
            await goToPaymentStep(page, fixture.productPath);
            seedFreshEntry(keyHash, { methods: ['card', 'googlePay'], cardBrands: [] });
            const cartSeconds = await timePage(page, CART);
            await expect(page.locator('[data-monei-express]').first()).toBeAttached();
            const paymentSeconds = await timePage(page, '/order');
            expect(await readMoneiOptions(page)).toContain('monei-card');

            await withMoneiOutage(async () => {
                deleteEntries();
                expect(await timePage(page, '/order')).toBeLessThan(paymentSeconds + ONE_CALL);
                expect(readRow(keyHash).result).toBe('no_answer');
                expect(await readMoneiOptions(page)).toEqual([]);
                const bankWire = page.locator('input[data-module-name="ps_wirepayment"]');
                await bankWire.check();
                await expect(bankWire).toBeChecked();

                deleteEntries();
                expect(await timePage(page, CART)).toBeLessThan(cartSeconds + ONE_CALL);
                expect(readRow(keyHash).result).toBe('no_answer');
                await expect(page.locator('body#cart')).toBeVisible();
            });
        });

        // Bug caught: an outage hides the methods, or extends the hour of the list.
        test('an outage with a stored list keeps the methods', async ({ page }) => {
            const keyHash = testKeyHash(1);
            setValues({ ...EXPRESS, MONEI_ALLOW_CARD: '1', MONEI_ALLOW_BIZUM: '1' });
            await goToPaymentStep(page, fixture.productPath);
            seedFreshEntry(keyHash, CARD);
            const paymentSeconds = await timePage(page, '/order');

            await withMoneiOutage(async () => {
                const { list, answeredAt } = seedDueEntry(keyHash, CARD);
                expect(await timePage(page, '/order')).toBeLessThan(paymentSeconds + ONE_CALL);
                expect(await readMoneiOptions(page)).toEqual(['monei-card']);

                const row = readRow(keyHash);
                expect(row).toMatchObject({ list, answeredAt, result: 'no_answer' });
                // 30 s from the end of the call, and a call takes 5 s at most.
                expect(row.nextCallAt - row.startedAt).toBeGreaterThanOrEqual(30);
                expect(row.nextCallAt - row.startedAt).toBeLessThanOrEqual(36);
            });
        });

        // Bug caught: a page that can show no MONEI method calls MONEI.
        test('a page without a MONEI method leaves a due entry alone', async ({ page }) => {
            const keyHash = testKeyHash(1);
            setValues(EXPRESS);
            await goToPaymentStep(page, fixture.productPath);

            let entry = seedDueEntry(keyHash, CARD);
            await page.goto('/3-clothes', { waitUntil: 'domcontentloaded' });
            await expect(page.locator('body#category')).toBeVisible();
            expect(readRow(keyHash)).toEqual(entry);

            // MB WAY shows only in Portugal, and the address is in Spain.
            setValues({
                ...Object.fromEntries(Object.keys(SWITCHES).map((name) => [name, '0'])),
                MONEI_ALLOW_MBWAY: '1',
            });
            entry = seedDueEntry(keyHash, CARD);
            await page.goto('/order', { waitUntil: 'domcontentloaded' });
            await expect(page.locator('#checkout-payment-step')).toHaveClass(/-current/);
            expect(readRow(keyHash)).toEqual(entry);

            // The same reload with a method for Spain does ask MONEI.
            setValues({ MONEI_ALLOW_CARD: '1' });
            await page.goto('/order', { waitUntil: 'domcontentloaded' });
            expect(readRow(keyHash).startedAt).toBeGreaterThan(entry.startedAt);
        });
    });
});

test.describe('API key format', () => {
    const KEY_ERROR = 'The format of the MONEI API key is not valid.';
    const readLastLogId = () => mysql('SELECT IFNULL(MAX(id_log), 0) FROM ps_log;');
    const readNewLogs = (lastLogId) =>
        mysql(`SELECT message FROM ps_log WHERE id_log > ${lastLogId} ORDER BY id_log;`).split(
            '\n'
        );

    // Bug caught: a payment starts without the check of the API key format.
    test('the API key format is checked before a payment', async ({ page }) => {
        test.skip(!isMethodOffered('card'), 'environmental: the test account offers no card.');
        await goToPaymentStep(page);
        expect(await readMoneiOptions(page)).toContain('monei-card');
        setValues({ MONEI_TEST_API_KEY: INVALID_FORMAT_KEY, MONEI_LOG_LEVEL: '1' });
        const lastLogId = readLastLogId();

        // Not through the tunnel: Cloudflare replaces the body of a 502.
        const token = await page.evaluate(() => window.prestashop.static_token);
        const cookies = await page.context().cookies();
        const answer = exec([
            'curl',
            '--silent',
            '--max-time',
            '60',
            '--write-out',
            '\\n%{http_code}',
            '--header',
            `Host: ${new URL(page.url()).host}`,
            '--header',
            'X-Forwarded-Proto: https',
            '--header',
            `Cookie: ${cookies.map(({ name, value }) => `${name}=${value}`).join('; ')}`,
            '--data',
            JSON.stringify({ token, paymentMethod: 'card' }),
            'http://localhost/module/monei/createPayment',
        ]);
        expect
            .soft(answer)
            .toBe(`{"error":"Payment creation failed","message":"${KEY_ERROR}"}\n502`);

        await page.goto('/order', { waitUntil: 'domcontentloaded' });
        await expect(page.locator('#checkout-payment-step')).toHaveClass(/-current/);
        expect.soft(await readMoneiOptions(page)).toEqual([]);

        // One page load can log the same message more than once.
        expect
            .soft([...new Set(readNewLogs(lastLogId))])
            .toEqual([
                expect.stringMatching(
                    /^\[MONEI\] Payment creation failed \[cart_id=\d+, order_id=\w+, error=The format of the MONEI API key is not valid\.\]$/
                ),
                `MONEI - Exception - monei.php - isMoneiAvailable: ${KEY_ERROR} - ${PS_FOLDER}/modules/monei/src/Service/Monei/MoneiClientFactory.php`,
            ]);
    });

    // Bug caught: the agent shop call has no format check, as it builds no client.
    test('the API key format is checked before an agent shop call', () => {
        setValues({ MONEI_LOG_LEVEL: '1' }, [0, 1, 2]);
        const lastLogId = readLastLogId();

        const answer = psEval(
            "$registration = Module::getInstanceByName('monei')->agentRegistration(1, 1);" +
                "$request = new ReflectionProperty($registration, 'request'); $request->setAccessible(true);" +
                "echo json_encode($request->getValue($registration)('/agent-shops/self', ['method' => 'PUT', 'body' => '{}'," +
                ` 'headers' => ['Authorization' => '${INVALID_FORMAT_KEY}']]));`
        );

        expect.soft(JSON.parse(answer)).toEqual({ status: 0, body: [] });
        expect
            .soft(readNewLogs(lastLogId))
            .toEqual([
                '[MONEI] Agent shop API call not sent: the format of the MONEI API key is not valid.',
            ]);
    });
});
