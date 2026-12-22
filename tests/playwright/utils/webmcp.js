const { expect } = require('@playwright/test');
const { mysql, psEval, restoreConfig, snapshotConfig } = require('./ps-cli');

/**
 * Store fixture and tool helpers of the WebMCP checkout tools specs.
 *
 * The fixture adds a 19.99 product taxed at 21 % in Spain and two carriers at
 * 5.00 and 9.00 (taxed the same), so each amount of the summary has a literal
 * that can be worked out by hand. Every row it adds is removed after, except a
 * carrier that a paid test order uses: it stays, marked deleted. Every setting a
 * spec may change is saved first and put back after. The guest carts and
 * customers of each checkout stay, as in every spec of the suite.
 */

/**
 * Settings the specs change. MONEI_API_KEY and MONEI_ACCOUNT_ID: the live mode
 * test needs a key there, or the module offers no MONEI method at all.
 */
const CONFIG_KEYS = [
    'MONEI_WEBMCP_ENABLED',
    'MONEI_PRODUCTION_MODE',
    'MONEI_API_KEY',
    'MONEI_ACCOUNT_ID',
    'MONEI_CARD_LAYOUT',
    'MONEI_CARD_WITH_REDIRECT',
    'MONEI_BIZUM_WITH_REDIRECT',
    'MONEI_PAYPAL_WITH_REDIRECT',
    'MONEI_ALLOW_GOOGLE',
    'MONEI_ALLOW_PAYPAL',
    'MONEI_EXPRESS_ENABLED',
    'MONEI_EXPRESS_LOCATIONS',
    'MONEI_EXPRESS_METHODS',
    'PS_JS_THEME_CACHE',
];

const PRODUCT_NAME = 'WebMCP e2e product';

/**
 * Add the product, the tax and the carriers.
 *
 * ⚠️ An employee has to be in context for the stock movement, as in setStock.
 *
 * @return {{productId: number, productPath: string, carrierIds: number[], taxId: number, taxRulesGroupId: number, configTable: string}} What removeStoreFixture needs
 */
const addStoreFixture = () => {
    const configTable = snapshotConfig(CONFIG_KEYS);
    const ids = JSON.parse(
        psEval(`
            $context = Context::getContext();
            $context->employee = new Employee(1);
            $langs = Language::getIDs(false);
            $names = function ($text) use ($langs) { return array_fill_keys($langs, $text); };
            $spain = (int) Country::getByIso('ES');

            $tax = new Tax();
            $tax->name = $names('WebMCP e2e 21');
            $tax->rate = 21;
            $tax->active = 1;
            $tax->add();
            $group = new TaxRulesGroup();
            $group->name = 'WebMCP e2e 21';
            $group->active = 1;
            $group->add();
            $rule = new TaxRule();
            $rule->id_tax_rules_group = (int) $group->id;
            $rule->id_country = $spain;
            $rule->id_tax = (int) $tax->id;
            $rule->add();

            $product = new Product();
            $product->name = $names(${JSON.stringify(PRODUCT_NAME)});
            $product->link_rewrite = $names('webmcp-e2e-product');
            $product->price = 19.99;
            $product->id_tax_rules_group = (int) $group->id;
            $product->id_category_default = 2;
            $product->active = 1;
            $product->visibility = 'both';
            $product->add();
            $product->addToCategories([2]);
            StockAvailable::setQuantity((int) $product->id, 0, 1000);

            $carrierIds = [];
            foreach ([5, 9] as $cost) {
                $carrier = new Carrier();
                $carrier->name = 'WebMCP e2e ' . $cost;
                $carrier->delay = $names('1 day');
                $carrier->active = 1;
                $carrier->is_free = 0;
                $carrier->shipping_handling = 0;
                $carrier->shipping_method = Carrier::SHIPPING_METHOD_PRICE;
                $carrier->range_behavior = 0;
                $carrier->add();
                $carrier->addZone((int) Country::getIdZone($spain));
                $carrier->setGroups(array_column(Group::getGroups((int) Configuration::get('PS_LANG_DEFAULT')), 'id_group'));
                $carrier->setTaxRulesGroup((int) $group->id);
                $range = new RangePrice();
                $range->id_carrier = (int) $carrier->id;
                $range->delimiter1 = 0;
                $range->delimiter2 = 100000;
                $range->add();
                $carrier->addDeliveryPrice([[
                    'id_carrier' => (int) $carrier->id, 'id_range_price' => (int) $range->id,
                    'id_range_weight' => null, 'id_zone' => (int) Country::getIdZone($spain),
                    'price' => $cost, 'id_shop' => null, 'id_shop_group' => null,
                ]], true);
                $carrierIds[] = (int) $carrier->id;
            }

            echo json_encode([
                'productId' => (int) $product->id,
                'productPath' => parse_url($context->link->getProductLink((int) $product->id), PHP_URL_PATH),
                'carrierIds' => $carrierIds,
                'taxId' => (int) $tax->id,
                'taxRulesGroupId' => (int) $group->id,
            ]);
        `)
    );

    // Bank wire as the method that is not MONEI. The seed offers only MONEI in Spain.
    // ROW_COUNT() is 0 when the store already allowed it, so teardown keeps that row.
    const hasAddedWireCountry =
        mysql(
            'INSERT IGNORE INTO ps_module_country (id_module, id_shop, id_country) ' +
                "SELECT m.id_module, 1, c.id_country FROM ps_module m JOIN ps_country c ON c.iso_code = 'ES' " +
                "WHERE m.name = 'ps_wirepayment'; SELECT ROW_COUNT();"
        ) === '1';

    return { ...ids, configTable, hasAddedWireCountry };
};

/**
 * Remove what addStoreFixture added and put the settings back.
 *
 * @param {ReturnType<typeof addStoreFixture>} fixture - What addStoreFixture returned
 */
const removeStoreFixture = (fixture) => {
    if (!fixture) {
        return;
    }
    const carrierIds = fixture.carrierIds.map(Number).join(',');
    try {
        if (fixture.hasAddedWireCountry) {
            mysql(
                'DELETE mc FROM ps_module_country mc JOIN ps_module m ON m.id_module = mc.id_module ' +
                    'JOIN ps_country c ON c.id_country = mc.id_country ' +
                    "WHERE m.name = 'ps_wirepayment' AND c.iso_code = 'ES' AND mc.id_shop = 1;"
            );
        }
        // Rows, not Carrier::delete: it needs the Symfony kernel, and the back office
        // only marks a used carrier deleted. A carrier of a paid test order stays, marked
        // deleted, so the order still has it.
        mysql(
            [
                'ps_carrier_group',
                'ps_carrier_lang',
                'ps_carrier_shop',
                'ps_carrier_tax_rules_group_shop',
                'ps_carrier_zone',
                'ps_delivery',
                'ps_range_price',
                'ps_range_weight',
                'ps_carrier',
            ]
                .map(
                    (table) =>
                        `DELETE FROM ${table} WHERE id_carrier IN (${carrierIds}) ` +
                        'AND id_carrier NOT IN (SELECT id_carrier FROM ps_orders);'
                )
                .join(' ') +
                ` DELETE FROM ps_module_carrier WHERE id_reference IN (${carrierIds});` +
                ` UPDATE ps_carrier SET active = 0, deleted = 1 WHERE id_carrier IN (${carrierIds});`
        );
        psEval(`
            Context::getContext()->employee = new Employee(1);
            (new Product(${Number(fixture.productId)}))->delete();
            (new TaxRulesGroup(${Number(fixture.taxRulesGroupId)}))->delete();
            (new Tax(${Number(fixture.taxId)}))->delete();
        `);
    } finally {
        restoreConfig(CONFIG_KEYS, fixture.configTable);
    }
};

/**
 * Collect every `console.warn` from monei.js. Each conformance test must end
 * with none: a warning means the adapter returned a shape the contract refuses.
 * Every monei.js warning starts with `[MONEI]`.
 *
 * @param {import('@playwright/test').Page} page - Page under test
 * @return {string[]} Warnings, filled while the page runs
 */
const collectMoneiWarnings = (page) => {
    const warnings = [];
    page.on('console', (message) => {
        if (message.type() === 'warning' && message.text().startsWith('[MONEI]')) {
            warnings.push(message.text());
        }
    });
    return warnings;
};

/**
 * Names of the tools this document registered.
 *
 * @param {import('@playwright/test').Page} page - Page under test
 * @return {Promise<string[]>} Tool names
 */
const listToolNames = (page) =>
    page.evaluate(async () => {
        const modelContext = document.modelContext;
        if (!modelContext) {
            return [];
        }
        return (await modelContext.getTools()).map((tool) => tool.name);
    });

/**
 * Wait until the store checkout registered the MONEI checkout tools.
 *
 * @param {import('@playwright/test').Page} page - Page under test
 */
const waitForCheckoutTools = (page) =>
    expect.poll(() => listToolNames(page), { timeout: 30000 }).toContain('monei_place_order');

/**
 * Keep the module's adapter in `window.moneiTestAdapter`, so a test can call it
 * directly. Call it before the first navigation. The UMD build sets
 * `window.monei` to an empty object first and adds the exports to it after.
 *
 * @param {import('@playwright/test').Page} page - Page under test
 */
const keepCheckoutAdapter = (page) =>
    page.addInitScript(() => {
        let monei;
        Object.defineProperty(window, 'monei', {
            configurable: true,
            get: () => monei,
            set: (value) => {
                monei = value;
                let register;
                const registerAndKeep = (adapter) => {
                    window.moneiTestAdapter = adapter;
                    return register(adapter);
                };
                Object.defineProperty(value, 'registerCheckoutTools', {
                    configurable: true,
                    enumerable: true,
                    get: () => register && registerAndKeep,
                    set: (fn) => {
                        register = fn;
                    },
                });
            },
        });
    });

/**
 * Record, in `window.moneiCalls`, the order in which the page calls these
 * monei.js exports. Call it before the first navigation.
 *
 * @param {import('@playwright/test').Page} page  - Page under test
 * @param {string[]}                        names - Export names, e.g. disableWebMCP
 */
const recordMoneiCalls = (page, names) =>
    page.addInitScript((recorded) => {
        window.moneiCalls = [];
        let monei;
        Object.defineProperty(window, 'monei', {
            configurable: true,
            get: () => monei,
            set: (value) => {
                monei = new Proxy(value, {
                    get: (target, name) => {
                        const exported = target[name];
                        if (!recorded.includes(name) || typeof exported !== 'function') {
                            return exported;
                        }
                        return (...args) => {
                            window.moneiCalls.push(name);
                            return exported.apply(target, args);
                        };
                    },
                });
            },
        });
    }, names);

/**
 * Call a tool as the browser does and parse its JSON answer. Chromium takes the
 * input as an object and returns the result as a JSON string.
 *
 * @param {import('@playwright/test').Page} page  - Page under test
 * @param {string}                          name  - Tool name
 * @param {Object}                          input - Tool input
 * @return {Promise<Object>} The tool's answer
 */
const callTool = async (page, name, input = {}) =>
    JSON.parse(
        await page.evaluate(
            async ({ toolName, toolInput }) => {
                const modelContext = document.modelContext;
                const tool = (await modelContext.getTools()).find(
                    (entry) => entry.name === toolName
                );
                if (!tool) {
                    throw new Error(`No tool ${toolName}`);
                }
                const raw = await modelContext.executeTool(tool, toolInput);
                return JSON.parse(raw).content[0].text;
            },
            { toolName: name, toolInput: input }
        )
    );

/**
 * Count the store's orders.
 *
 * @return {number} Order count
 */
const countOrders = () => Number(mysql('SELECT COUNT(*) FROM ps_orders;'));

module.exports = {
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
};
