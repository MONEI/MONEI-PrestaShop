const fs = require('fs');
const path = require('path');
const { test, expect } = require('../utils/test');
const { goToPaymentStep } = require('../utils/checkout');
const { TABLE } = require('../utils/payment-methods');
const {
    deleteConfig,
    getConfig,
    installedVersion,
    isHookRegistered,
    mysql,
    psEval,
    setInstalledVersion,
    unregisterHook,
    upgradeModule,
} = require('../utils/ps-cli');

/**
 * Proves the upgrade/ scripts actually reach an existing merchant.
 *
 * ⚠️ A fresh install runs install() and never touches upgrade/, so hooks and
 * defaults added only to install() pass every fresh-install check and still
 * reach nobody who upgrades. This replays the upgrade against a store rewound to
 * an earlier release and drives it through the whole chain to the current code.
 */

// Attached by the 2.1.0 upgrade and kept.
const REGISTERED_HOOKS = [
    'actionOrderStatusPostUpdate',
    'displayProductAdditionalInfo',
    'displayExpressCheckout',
];

// Attached by 2.1.0, then detached again by 2.1.1 along with the payment-step
// express block it drew.
const REMOVED_HOOK = 'displayPaymentTop';

// Attached by 2.2.0: they delete the MONEI customer with the PrestaShop one.
const CUSTOMER_HOOKS = ['actionObjectCustomerDeleteAfter', 'actionObjectCustomerUpdateAfter'];

const customerTableExists = () => mysql("SHOW TABLES LIKE 'ps_monei2_customer';") !== '';

const cardExpirationType = () =>
    mysql(
        'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ' +
            "AND TABLE_NAME = 'ps_monei2_customer_card' AND COLUMN_NAME = 'expiration';"
    );

const SEEDED_DEFAULTS = {
    MONEI_CARD_LAYOUT: 'single',
    // 2.1.0 seeds product,cart,checkout; 2.1.1 migrates it back off checkout.
    MONEI_EXPRESS_LOCATIONS: 'product,cart',
    MONEI_EXPRESS_METHODS: 'applePay,googlePay,paypal',
};

test.describe('upgrade to 2.2.0', () => {
    test('attaches the surviving hooks, drops the payment-step one, seeds the defaults', async () => {
        // Rewind to the state a 2.0.18 merchant is in.
        setInstalledVersion('2.0.18');
        [...REGISTERED_HOOKS, REMOVED_HOOK, ...CUSTOMER_HOOKS].forEach(unregisterHook);
        // Only the 2.2.0 script creates it for an existing store.
        mysql('DROP TABLE IF EXISTS ps_monei2_customer;');
        // Earlier releases store the card expiry in a signed INT, which ends in 2038,
        // so a card saved past it by another spec cannot exist in that store.
        mysql('DELETE FROM ps_monei2_customer_card WHERE expiration > 2147483647;');
        mysql('ALTER TABLE ps_monei2_customer_card MODIFY expiration INT(11) NOT NULL;');
        Object.keys(SEEDED_DEFAULTS).forEach(deleteConfig);
        deleteConfig('MONEI_EXPRESS_ENABLED');
        deleteConfig('MONEI_CAPTURE_STATUS');

        expect(installedVersion()).toBe('2.0.18');
        [...REGISTERED_HOOKS, REMOVED_HOOK].forEach((hook) =>
            expect(isHookRegistered(hook), `${hook} should start detached`).toBe(false)
        );

        // Files deployed before the upgrade ran: a missing table must read as an
        // error, never as "no mapping", or every checkout creates a MONEI customer.
        expect(
            psEval(
                "Module::getInstanceByName('monei'); try { (new \\PsMonei\\Repository\\CustomerMappingStore())->findMapping(1, 'acc', 'test'); echo 'read'; } catch (\\Throwable $e) { echo 'threw'; }"
            )
        ).toBe('threw');

        upgradeModule();

        // PrestaShop records the version of the files on disk, not of the last script.
        const filesVersion = fs
            .readFileSync(path.resolve(__dirname, '../../../monei.php'), 'utf8')
            .match(/const VERSION = '([^']+)'/)[1];

        expect(installedVersion()).toBe(filesVersion);
        expect(customerTableExists(), 'monei2_customer should be created by the upgrade').toBe(
            true
        );
        CUSTOMER_HOOKS.forEach((hook) =>
            expect(isHookRegistered(hook), `${hook} should be registered by the upgrade`).toBe(true)
        );
        expect(cardExpirationType(), 'the upgrade should widen the card expiry').toBe('bigint');

        REGISTERED_HOOKS.forEach((hook) =>
            expect(isHookRegistered(hook), `${hook} should be registered by the upgrade`).toBe(true)
        );

        // Express is gone from the payment step, so its hook must not survive the
        // upgrade: 2.1.0 attaches it and 2.1.1 detaches it again.
        expect(
            isHookRegistered(REMOVED_HOOK),
            `${REMOVED_HOOK} should be removed by the 2.1.1 upgrade`
        ).toBe(false);

        Object.entries(SEEDED_DEFAULTS).forEach(([key, value]) =>
            expect(getConfig(key), `${key} should be seeded by the upgrade`).toBe(value)
        );

        // Express stays off on upgrade: it changes the storefront, so a merchant
        // opts in rather than finding new buttons after an update.
        expect(getConfig('MONEI_EXPRESS_ENABLED')).toBe('');
        // Automatic capture likewise stays off until a merchant picks statuses.
        expect(getConfig('MONEI_CAPTURE_STATUS')).toBe('');
    });
});

const AGENT_TABLES = ['ps_monei2_agent_checkout', 'ps_monei2_agent_attempt'];

const tableExists = (table) => mysql(`SHOW TABLES LIKE '${table}';`) !== '';

// The collation of a table's checkout_id primary key column, empty when it is not
// the primary key.
const checkoutIdKeyCollation = (table) =>
    mysql(
        'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ' +
            `AND TABLE_NAME = '${table}' AND COLUMN_NAME = 'checkout_id' AND COLUMN_KEY = 'PRI';`
    );

// The shops the module's feed hook is attached on.
const feedHookShops = () =>
    mysql(
        'SELECT GROUP_CONCAT(hm.id_shop ORDER BY hm.id_shop) FROM ps_hook_module hm JOIN ps_hook h USING (id_hook) ' +
            "JOIN ps_module m USING (id_module) WHERE h.name = 'actionDispatcherBefore' AND m.name = 'monei';"
    );

const AGENT_CONFIG = "name LIKE 'MONEI\\_AGENT\\_%'";

const STATUS_TABLES = ['ps_monei2_payment', 'ps_monei2_history'];
const OLD_STATUSES =
    "'PENDING','SUCCEEDED','FAILED','CANCELED','REFUNDED','PARTIALLY_REFUNDED','AUTHORIZED','EXPIRED','UNKNOWN'";

const statusColumnType = (table) =>
    mysql(
        'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ' +
            `AND TABLE_NAME = '${table}' AND COLUMN_NAME = 'status';`
    );

/**
 * Put back the agent settings and checkouts set aside in spec_ tables, one step per
 * call: a failed step throws and keeps its spec_ table for the next run. A spec_
 * table is dropped only after its rows are back.
 */
const restoreSetAside = () => {
    if (tableExists('spec_agent_config')) {
        mysql(`DELETE FROM ps_configuration WHERE ${AGENT_CONFIG};`);
        mysql('INSERT INTO ps_configuration SELECT * FROM spec_agent_config;');
        mysql('DROP TABLE spec_agent_config;');
    }
    AGENT_TABLES.forEach((table) => {
        if (tableExists(`spec_${table}`)) {
            mysql(`CREATE TABLE IF NOT EXISTS ${table} LIKE spec_${table};`);
            mysql(`INSERT IGNORE INTO ${table} SELECT * FROM spec_${table};`);
            mysql(`DROP TABLE spec_${table};`);
        }
    });
};

test.describe('upgrade to 2.4.0', () => {
    test('creates the agent tables, attaches the feed hook on every shop, accepts PAID_OUT and PENDING_PROCESSING and leaves agent sales off', async () => {
        // Rewind to the state a 2.3.3 merchant is in: no agent tables, no feed hook,
        // no PAID_OUT or PENDING_PROCESSING status and no agent settings. Other specs leave agent rows and
        // checkouts; they are set aside in MySQL and put back. A run that died before
        // its restore left them in spec_ tables: put them back first.
        restoreSetAside();
        // A row with a new status refuses the old ENUM. Such a store has already
        // upgraded, so the status columns are not rewound and their check proves less.
        const newStatusRows = STATUS_TABLES.reduce(
            (sum, table) =>
                sum +
                Number(
                    mysql(
                        `SELECT COUNT(*) FROM ${table} WHERE status IN ('PAID_OUT', 'PENDING_PROCESSING');`
                    )
                ),
            0
        );
        if (newStatusRows > 0) {
            test.info().annotations.push({
                type: 'warning',
                description: `${newStatusRows} payment rows hold a new status: the status columns are not rewound`,
            });
        }
        mysql(
            `CREATE TABLE spec_agent_config AS SELECT * FROM ps_configuration WHERE ${AGENT_CONFIG};`
        );
        AGENT_TABLES.forEach((table) => {
            mysql(`CREATE TABLE spec_${table} LIKE ${table};`);
            mysql(`INSERT INTO spec_${table} SELECT * FROM ${table};`);
        });
        try {
            mysql(`DELETE FROM ps_configuration WHERE ${AGENT_CONFIG};`);
            setInstalledVersion('2.3.3');
            if (newStatusRows === 0) {
                STATUS_TABLES.forEach((table) =>
                    mysql(
                        `ALTER TABLE ${table} MODIFY status ENUM(${OLD_STATUSES}) DEFAULT 'PENDING';`
                    )
                );
            }
            AGENT_TABLES.forEach((table) => mysql(`DROP TABLE IF EXISTS ${table};`));
            AGENT_TABLES.forEach((table) =>
                expect(tableExists(table), `${table} should start dropped`).toBe(false)
            );
            mysql(
                'DELETE hm FROM ps_hook_module hm JOIN ps_hook h USING (id_hook) JOIN ps_module m USING (id_module) ' +
                    "WHERE h.name = 'actionDispatcherBefore' AND m.name = 'monei';"
            );
            expect(feedHookShops()).toBe('NULL');
            // Bug caught: a shop that is inactive during the upgrade never gets the
            // feed hook, or registerHook() drops its module_shop row and turns MONEI off.
            mysql('UPDATE ps_shop SET active = 0 WHERE id_shop = 2;');

            upgradeModule();

            // A failed script leaves the rewound version in place.
            expect(installedVersion()).not.toBe('2.3.3');
            // Bug caught: install() alone registers the hook, so an upgraded shop
            // serves no feed. The dev stack has shops 1 and 2.
            expect(feedHookShops()).toBe('1,2');
            expect(
                mysql(
                    "SELECT COUNT(*) FROM ps_module_shop ms JOIN ps_module m USING (id_module) WHERE m.name = 'monei' AND ms.id_shop = 2;"
                )
            ).toBe('1');
            // Bug caught: the column refuses PAID_OUT or PENDING_PROCESSING, so every
            // save of such a payment throws and its callback answers 400.
            STATUS_TABLES.forEach((table) =>
                expect(statusColumnType(table), `${table} should accept the new statuses`).toBe(
                    `enum(${OLD_STATUSES},'PAID_OUT','PENDING_PROCESSING')`
                )
            );
            // A case-insensitive key would make ucs_a… and ucs_A… one checkout.
            AGENT_TABLES.forEach((table) =>
                expect(checkoutIdKeyCollation(table), `${table} should key on ascii_bin`).toBe(
                    'ascii_bin'
                )
            );
            // Agent sales change what MONEI advertises, so a merchant opts in.
            expect(mysql(`SELECT COUNT(*) FROM ps_configuration WHERE ${AGENT_CONFIG};`)).toBe('0');
        } finally {
            mysql('UPDATE ps_shop SET active = 1 WHERE id_shop = 2;');
            restoreSetAside();
        }
    });
});

test.describe('upgrade to 2.6.0', () => {
    // Bug caught: only a fresh install gets the table, and an upgraded shop asks MONEI
    // for the payment methods on every checkout.
    test('creates the payment methods table', async () => {
        try {
            setInstalledVersion('2.5.1');
            mysql(`DROP TABLE IF EXISTS ${TABLE};`);
            expect(tableExists(TABLE), `${TABLE} should start dropped`).toBe(false);

            upgradeModule();

            expect(tableExists(TABLE), `${TABLE} should be created by the upgrade`).toBe(true);
            expect(installedVersion()).not.toBe('2.5.1');
        } finally {
            if (!tableExists(TABLE)) {
                setInstalledVersion('2.5.1');
                upgradeModule();
            }
        }
    });

    // Bug caught: files deployed before the upgrade ran hide MONEI, or break the
    // checkout.
    test('the checkout shows MONEI methods before the upgrade creates the table', async ({
        page,
    }) => {
        try {
            mysql(`DROP TABLE IF EXISTS ${TABLE};`);

            await goToPaymentStep(page);

            await expect(
                page.locator('input[name="payment-option"][data-module-name^="monei-"]').first()
            ).toBeAttached();
            expect(tableExists(TABLE), 'the page ran without the table').toBe(false);
        } finally {
            setInstalledVersion('2.5.1');
            upgradeModule();
            expect(tableExists(TABLE), `${TABLE} should be back`).toBe(true);
        }
    });
});

test.describe('upgrade to 2.6.2', () => {
    const PENDING = "name = 'MONEI_STATUS_PENDING'";
    const pendingStates = () =>
        mysql(`SELECT IFNULL(id_shop, 0), value FROM ps_configuration WHERE ${PENDING} ORDER BY 1;`)
            .split('\n')
            .map((row) => row.split('\t'));

    // Bug caught: an unpaid Multibanco order stays in a state that PrestaShop counts as
    // paid, or the upgrade overwrites the state that a shop chose.
    test('replaces only the paid default of a pending payment', async () => {
        const preparation = getConfig('PS_OS_PREPARATION');
        mysql(`CREATE TABLE spec_pending AS SELECT * FROM ps_configuration WHERE ${PENDING};`);
        try {
            mysql(
                `DELETE FROM ps_configuration WHERE ${PENDING}; ` +
                    'INSERT INTO ps_configuration (id_shop, name, value, date_add, date_upd) VALUES ' +
                    `(NULL, 'MONEI_STATUS_PENDING', '${preparation}', NOW(), NOW()), ` +
                    "(2, 'MONEI_STATUS_PENDING', '10', NOW(), NOW());"
            );

            // Called directly: PrestaShop skips a script newer than the module version.
            const result = psEval(
                "$m = Module::getInstanceByName('monei'); " +
                    "require _PS_MODULE_DIR_ . 'monei/upgrade/upgrade-2.6.2.php'; " +
                    "echo upgrade_module_2_6_2($m) ? 'ok' : 'failed';"
            );

            expect(result).toBe('ok');
            const [[, everyShop], [, secondShop]] = pendingStates();
            expect(secondShop).toBe('10');
            expect(
                mysql(
                    `SELECT module_name, paid, logable FROM ps_order_state WHERE id_order_state = ${Number(everyShop)};`
                )
            ).toBe('monei\t0\t0');
        } finally {
            mysql(
                `DELETE FROM ps_configuration WHERE ${PENDING}; ` +
                    'INSERT INTO ps_configuration SELECT * FROM spec_pending; DROP TABLE spec_pending;'
            );
        }
    });
});
