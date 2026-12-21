const crypto = require('crypto');
const zlib = require('zlib');
const { spawn } = require('child_process');
const { test, expect } = require('../utils/test');
const { baseUrl, containerName } = require('../utils/env');
const { exec, mysql, psEval, setStock } = require('../utils/ps-cli');
const { moneiOrderIdFor, moneiPayment } = require('../utils/customers');
const {
    CARDS,
    completeThreeDs,
    expectCardFieldsReady,
    expectOrderConfirmation,
    fillCard,
    goToPaymentStep,
    placeOrder,
    selectPaymentOption,
} = require('../utils/checkout');

/**
 * The agent.quote and agent.order routes of shop contract v1.2, driven as MONEI
 * drives them: signed POSTs to the pinned routes, no browser session.
 *
 * Orders are Bizum creates with the MONEI test phone, so every success is a real
 * PENDING payment. A callback row settles it with a v2 callback the spec signs with
 * the shop's own test signing secret: the signed path trusts the body, so the
 * order code runs as for a real SUCCEEDED, while MONEI still holds the payment
 * PENDING. Rows that need a payment terminal at MONEI run in the scripted agent
 * e2e.
 */

const SECRET = 'mksec_spec_agent';
const SHOP_IDS = {
    1: '00000000-0000-4000-8000-0000000000a1',
    2: '00000000-0000-4000-8000-0000000000a2',
};
const BIZUM_PHONE = '+34500000000';
// Every checkout this spec makes starts with it, so other agent checkouts can be told apart.
const ID_PREFIX = 'ucs_e2e0';
const CARRIER = '2';
const ORDINARY_BUYER = `${ID_PREFIX}ordinary@agent.invalid`;
const VALIDATION = '/index.php?fc=module&module=monei&controller=validation';

const MADRID = {
    first_name: 'Ana',
    last_name: 'García',
    street_address: 'Calle Mayor 1',
    address_locality: 'Madrid',
    postal_code: '28013',
    address_country: 'ES',
    phone_number: '+34600000000',
};
const CANARIAS = {
    ...MADRID,
    address_locality: 'Las Palmas de Gran Canaria',
    postal_code: '35001',
};
const PARIS = {
    ...MADRID,
    street_address: '1 Rue de Rivoli',
    address_locality: 'Paris',
    postal_code: '75001',
    address_country: 'FR',
};
const NEW_YORK = {
    first_name: 'John',
    last_name: 'Doe',
    street_address: '1 Main St',
    address_locality: 'New York',
    address_region: 'NY',
    postal_code: '10001',
    address_country: 'US',
};
const CALIFORNIA = {
    ...NEW_YORK,
    address_locality: 'Los Angeles',
    address_region: 'CA',
    postal_code: '90001',
};
const WELLINGTON = {
    ...NEW_YORK,
    address_locality: 'Wellington',
    address_region: '',
    postal_code: '6011',
    address_country: 'NZ',
};

const route = (type, shopPath = '') =>
    `${shopPath}/index.php?fc=module&module=monei&controller=agent${type}`;

const now = () => Math.floor(Date.now() / 1000);

// The cleanup deletes only these: a prefix also matches other checkouts.
const createdCheckouts = new Set();
const createdCustomers = [];

const trackCheckout = (id) => {
    createdCheckouts.add(id);

    return id;
};

const newCheckoutId = () => trackCheckout(ID_PREFIX + crypto.randomBytes(14).toString('hex'));

const sign = (body, t = now()) =>
    `t=${t},v2=${crypto.createHmac('sha256', SECRET).update(`${t}.${body}`).digest('hex')}`;

const quoteBody = ({
    id,
    lines = [{ id: '6', quantity: 1 }],
    address,
    selected,
    currency = 'EUR',
    mode = 'test',
    shop = 1,
}) => {
    const body = {
        type: 'agent.quote',
        mode,
        agentShopId: SHOP_IDS[shop],
        agentCheckoutId: id,
        lines,
        currency,
    };
    if (address) {
        body.shippingAddress = address;
    }
    if (selected) {
        body.selectedShipping = selected;
    }

    return body;
};

const orderBody = ({ attempt = 1, expectedTotal, ...quote }) => ({
    ...quoteBody(quote),
    type: 'agent.order',
    attempt,
    buyer: { email: 'agent.buyer@example.com', name: 'Ana García', phone: '+34600000000' },
    expectedTotal,
    bizumPhone: BIZUM_PHONE,
    submitBefore: now() + 300,
});

/**
 * POST a body signed with the spec secret. maxRedirects 0: a redirected POST turns
 * into a GET and would read as 405.
 */
const post = (request, type, body, { shopPath = '', headers = {} } = {}) => {
    const raw = typeof body === 'string' ? body : JSON.stringify(body);

    return request.post(route(type, shopPath), {
        data: raw,
        headers: { 'Content-Type': 'application/json', 'MONEI-Signature': sign(raw), ...headers },
        maxRedirects: 0,
    });
};

const answer = async (response) => ({ status: response.status(), body: await response.json() });

/**
 * Quote rules 1-6 of the contract, which MONEI checks on every quote answer.
 */
const expectQuoteShape = (quote) => {
    const isAmount = (n) => Number.isInteger(n) && n >= 0;
    let nets = 0;
    let lineTax = 0;
    for (const line of quote.lines) {
        expect(typeof line.id).toBe('string');
        expect(line.title).not.toBe('');
        expect(Number.isInteger(line.quantity) && line.quantity > 0).toBe(true);
        expect(
            isAmount(line.amountTax) && isAmount(line.amountTotal) && isAmount(line.unitAmount)
        ).toBe(true);
        expect(line.amountTax).toBeLessThanOrEqual(line.amountTotal);
        nets += line.amountTotal - line.amountTax;
        lineTax += line.amountTax;
    }
    for (const option of quote.shippingOptions) {
        expect(typeof option.id).toBe('string');
        expect(option.title).not.toBe('');
        expect(isAmount(option.amount)).toBe(true);
    }
    const { subtotal, tax, shipping, total } = quote.totals;
    expect(subtotal).toBe(nets);
    expect(tax).toBeGreaterThanOrEqual(lineTax);
    if (shipping === 0) {
        expect(tax).toBe(lineTax);
    }
    expect(total).toBe(subtotal + shipping + tax);
    for (const message of quote.messages) {
        expect(['out_of_stock', 'not_found', 'price_changed', 'no_shipping']).toContain(
            message.code
        );
    }
};

const codes = (quote) => quote.messages.map((m) => m.code);

/**
 * Quote, then order at the quoted total.
 */
const quoteAndOrder = async (request, args) => {
    const quote = await answer(await post(request, 'quote', quoteBody(args)));
    expect(quote.status).toBe(200);
    expectQuoteShape(quote.body);
    const order = await answer(
        await post(request, 'order', orderBody({ ...args, expectedTotal: quote.body.totals.total }))
    );

    return { quote: quote.body, order };
};

/**
 * Quote and order one attempt that MONEI created.
 *
 * @return {{idCart: number, paymentId: string, orderRef: string, total: number}}
 */
const createAttempt = async (request, args) => {
    const { quote, order } = await quoteAndOrder(request, args);
    expect(order.status).toBe(200);
    expect(order.body.paymentId, JSON.stringify(order.body)).toBeTruthy();

    return {
        idCart: checkoutRow(args.id).idCart,
        paymentId: order.body.paymentId,
        orderRef: order.body.orderRef,
        total: quote.totals.total,
    };
};

const orderCall = async (request, args, attempt, expectedTotal) =>
    answer(await post(request, 'order', orderBody({ ...args, attempt, expectedTotal })));

let callbackSecret;

/**
 * POST a payment to the callback route, signed v2 with the shop's test signing
 * secret, as MONEI signs it.
 *
 * @param {{timeout?: number}} [options] - The request timeout, for a callback that waits on a lock
 */
const callback = (request, payment, { timeout } = {}) => {
    if (callbackSecret === undefined) {
        callbackSecret = mysql(
            "SELECT value FROM ps_configuration WHERE name = 'MONEI_TEST_SIGNING_SECRET' AND id_shop = 1;"
        );
    }
    const raw = JSON.stringify(payment);
    const t = now();
    const v2 = crypto.createHmac('sha256', callbackSecret).update(`${t}.${raw}`).digest('hex');

    return request.post(VALIDATION, {
        data: raw,
        headers: { 'Content-Type': 'application/json', 'MONEI-Signature': `t=${t},v2=${v2}` },
        maxRedirects: 0,
        timeout,
    });
};

/**
 * The real payment as MONEI holds it, reported SUCCEEDED.
 */
const succeeded = (paymentId) => ({
    ...moneiPayment(paymentId),
    status: 'SUCCEEDED',
    statusCode: 'E000',
});

/**
 * A payment MONEI never made, with only the fields the callback reads.
 */
const madeUpPayment = ({
    status = 'SUCCEEDED',
    amount,
    idCart,
    orderId = 'SPEC00000',
    metadata = {},
}) => ({
    id: crypto.randomBytes(20).toString('hex'),
    orderId,
    amount,
    currency: 'EUR',
    livemode: false,
    status,
    statusCode: status === 'SUCCEEDED' ? 'E000' : 'E101',
    statusMessage: 'Agent spec',
    createdAt: now(),
    updatedAt: now(),
    paymentMethod: { method: 'bizum', bizum: { phoneNumber: BIZUM_PHONE } },
    metadata: { cart_id: idCart, ...metadata },
});

/**
 * @return {?{idOrder: number, state: number, total: number, reference: string, note: string}} The cart's order, total in minor units
 */
const orderOfCart = (idCart) => {
    const row = mysql(
        `SELECT JSON_OBJECT('idOrder', id_order, 'state', current_state, 'total', CAST(ROUND(total_paid_tax_incl * 100) AS SIGNED), 'reference', reference, 'note', IFNULL(note, '')) FROM ps_orders WHERE id_cart = ${Number(idCart)};`
    );

    return row ? JSON.parse(row) : null;
};

const isPaid = (idOrder) =>
    mysql(
        `SELECT COUNT(*) FROM ps_order_history oh JOIN ps_order_state os ON os.id_order_state = oh.id_order_state WHERE oh.id_order = ${idOrder} AND os.paid = 1;`
    ) !== '0';

/**
 * Move an order to a state as the back office does, with no mail: core's mail
 * needs the Symfony kernel, which the CLI does not boot.
 */
const setOrderState = (idOrder, configName) =>
    psEval(
        `Context::getContext()->currency = Currency::getDefaultCurrency();` +
            `$h = new OrderHistory(); $h->id_order = ${idOrder}; $h->changeIdOrderState((int) Configuration::get('${configName}'), ${idOrder}); $h->add();`
    );

const count = (haystack, needle) => haystack.split(needle).length - 1;

const attemptResult = (id, attempt) =>
    JSON.parse(
        mysql(
            `SELECT result FROM ps_monei2_agent_attempt WHERE checkout_id = '${id}' AND attempt = ${attempt};`
        ) || 'null'
    );

const CREATE_FAILED = '{"error":"create_failed","code":"400","statusCode":"400"}';

const seedAttempt = (id, attempt, { amount, linesHash, state, startedAt, result }) =>
    mysql(
        `INSERT INTO ps_monei2_agent_attempt VALUES ('${id}', ${attempt}, ${amount}, 'EUR', '${linesHash}', '${state}', ${startedAt}, ${result === null ? 'NULL' : `'${result}'`});`
    );

const lockName = (id) =>
    `monei_agent_${crypto.createHash('sha256').update(id).digest('hex').slice(0, 40)}`;

/**
 * Hold a MySQL named lock from another connection until the returned release runs.
 */
const holdLock = async (name) => {
    const holder = spawn(
        'docker',
        [
            'exec',
            containerName(),
            'mysql',
            '-h',
            'mysql',
            '-u',
            'root',
            '-pprestashop',
            'prestashop',
            '-e',
            `SELECT GET_LOCK('${name}', 0), SLEEP(120);`,
        ],
        { stdio: 'ignore' }
    );
    await expect.poll(() => mysql(`SELECT IS_FREE_LOCK('${name}');`)).toBe('0');

    return () => {
        const connection = mysql(`SELECT IS_USED_LOCK('${name}');`);
        if (connection && connection !== 'NULL') {
            mysql(`KILL ${connection};`);
        }
        holder.kill();
    };
};

/**
 * @return {{idCart: ?number, orderRef: ?string, idQuoteCart: ?number}} The checkout row; every field null when there is none
 */
const checkoutRow = (id) =>
    JSON.parse(
        mysql(
            `SELECT JSON_OBJECT('idCart', id_cart, 'orderRef', order_ref, 'idQuoteCart', id_quote_cart) FROM ps_monei2_agent_checkout WHERE checkout_id = '${id}';`
        ) || '{"idCart":null,"orderRef":null,"idQuoteCart":null}'
    );

const attemptRows = (id) =>
    mysql(
        `SELECT attempt, amount, currency, state FROM ps_monei2_agent_attempt WHERE checkout_id = '${id}' ORDER BY attempt;`
    );

const cartLines = (idCart) =>
    mysql(
        `SELECT id_product, id_product_attribute, id_address_delivery, quantity FROM ps_cart_product WHERE id_cart = ${Number(idCart)} ORDER BY id_product;`
    );

/**
 * Set a configuration value at every scope it has a row in, or globally when it
 * has none: a shop row (MONEI_ALLOW_BIZUM has one) wins over the global one.
 */
const setEverywhere = (name, value) => {
    const v = value === null ? 'NULL' : `'${value}'`;
    if (mysql(`SELECT COUNT(*) FROM ps_configuration WHERE name = '${name}';`) === '0') {
        mysql(
            `INSERT INTO ps_configuration (name, value, date_add, date_upd) VALUES ('${name}', ${v}, NOW(), NOW());`
        );
    } else {
        mysql(`UPDATE ps_configuration SET value = ${v} WHERE name = '${name}';`);
    }
};

const php64 = (value) =>
    `json_decode(base64_decode('${Buffer.from(JSON.stringify(value)).toString('base64')}'), true)`;

/**
 * The ps_configuration rows of these names, to put back exactly as they were.
 */
const snapshotConfig = (names) =>
    JSON.parse(
        psEval(
            `echo json_encode(Db::getInstance()->executeS("SELECT id_configuration, id_shop_group, id_shop, name, value FROM "._DB_PREFIX_."configuration WHERE name IN ('${names.join("','")}')", true, false));`
        )
    );

const restoreConfig = (names, rows) =>
    psEval(
        `$db = Db::getInstance(); $db->execute("DELETE FROM "._DB_PREFIX_."configuration WHERE name IN ('${names.join("','")}')");` +
            // Db::insert() does not escape: a JSON value would lose its backslashes.
            `foreach (${php64(rows)} as $r) { $r['value'] = $r['value'] === null ? null : pSQL($r['value'], true); $r['date_add'] = $r['date_upd'] = date('Y-m-d H:i:s'); $db->insert('configuration', $r, true); }`
    );

const CONFIG = [
    'MONEI_AGENT_ENABLED',
    'MONEI_AGENT_REGISTRATION_TEST',
    'MONEI_AGENT_REGISTRATION_LIVE',
    'MONEI_ALLOW_BIZUM',
    'MONEI_PRODUCTION_MODE',
    'PS_CURRENCY_DEFAULT',
    'PS_GUEST_CHECKOUT_ENABLED',
    'PS_SHOP_ENABLE',
    'PS_MAINTENANCE_IP',
    'PS_REWRITING_SETTINGS',
];

const registration = (agentShopId) =>
    JSON.stringify({
        agentShopId,
        profileUrl: 'https://x',
        enabled: true,
        installPrefix: '',
        signingSecret: SECRET,
    });

const seedRegistration = () =>
    psEval(
        `$v = ${php64({ a1: registration(SHOP_IDS[1]), a2: registration(SHOP_IDS[2]) })};` +
            `foreach ([1 => 'a1', 2 => 'a2'] as $shop => $key) {` +
            `Configuration::updateValue('MONEI_AGENT_ENABLED', '1', false, 1, $shop);` +
            `Configuration::updateValue('MONEI_AGENT_REGISTRATION_TEST', $v[$key], false, 1, $shop); }` +
            `Configuration::updateValue('MONEI_AGENT_REGISTRATION_LIVE', $v['a1'], false, 1, 1);`
    );

const ES_DNI = "SELECT need_identification_number FROM ps_country WHERE iso_code = 'ES';";

const setDni = (value) =>
    mysql(
        `UPDATE ps_country SET need_identification_number = ${Number(value)} WHERE iso_code = 'ES';`
    );

/**
 * A tax rules group for product 6 and carrier 2: ES 21 %, ES postcodes 35xxx
 * (Canarias) 7 % only, and New York 8 %. The dev database has no tax rules, so
 * without it every tax row would pass with no tax at all.
 */
const createTaxes = () =>
    Number(
        psEval(
            `$langs = Language::getIDs(false);` +
                `$tax = function ($name, $rate) use ($langs) { $t = new Tax(); $t->rate = $rate; $t->active = 1; foreach ($langs as $l) { $t->name[$l] = $name; } $t->add(); return (int) $t->id; };` +
                `$g = new TaxRulesGroup(); $g->name = 'MONEI agent spec'; $g->active = 1; $g->add();` +
                `foreach ([1, 2] as $s) { Db::getInstance()->insert('tax_rules_group_shop', ['id_tax_rules_group' => (int) $g->id, 'id_shop' => $s], false, true, Db::INSERT_IGNORE); }` +
                `$rule = function ($country, $state, $from, $to, $idTax) use ($g) { $r = new TaxRule(); $r->id_tax_rules_group = (int) $g->id; $r->id_country = $country; $r->id_state = $state; $r->zipcode_from = $from; $r->zipcode_to = $to; $r->id_tax = $idTax; $r->behavior = 0; $r->description = ''; $r->add(); };` +
                `$es = (int) Country::getByIso('ES'); $us = (int) Country::getByIso('US');` +
                `$rule($es, 0, '0', '0', $tax('Agent spec ES 21', 21));` +
                `$rule($es, 0, '35000', '35999', $tax('Agent spec Canarias 7', 7));` +
                `$rule($us, (int) State::getIdByIso('NY', $us), '0', '0', $tax('Agent spec NY 8', 8));` +
                `echo (int) $g->id;`
        )
    );

const assignTaxes = (group) => {
    mysql(`UPDATE ps_product SET id_tax_rules_group = ${group} WHERE id_product = 6;`);
    mysql(`UPDATE ps_product_shop SET id_tax_rules_group = ${group} WHERE id_product = 6;`);
    mysql(
        `UPDATE ps_carrier_tax_rules_group_shop SET id_tax_rules_group = ${group} WHERE id_carrier = ${CARRIER};`
    );
};

/**
 * The tax rules groups assignTaxes changes: product 6 and its shop rows, and the
 * carrier's shop rows.
 */
const snapshotTaxes = () => ({
    product: mysql('SELECT id_tax_rules_group FROM ps_product WHERE id_product = 6;'),
    productShops: snapshotRows('product_shop', 'id_product = 6').map((row) => ({
        idShop: row.id_shop,
        group: row.id_tax_rules_group,
    })),
    carrierShops: snapshotRows('carrier_tax_rules_group_shop', `id_carrier = ${CARRIER}`),
});

const restoreTaxes = ({ product, productShops, carrierShops }) => {
    mysql(
        `UPDATE ps_product SET id_tax_rules_group = ${Number(product)} WHERE id_product = 6;` +
            productShops
                .map(
                    ({ idShop, group }) =>
                        ` UPDATE ps_product_shop SET id_tax_rules_group = ${Number(group)} WHERE id_product = 6 AND id_shop = ${Number(idShop)};`
                )
                .join('')
    );
    restoreRows('carrier_tax_rules_group_shop', `id_carrier = ${CARRIER}`, carrierShops);
};

const dropTaxes = (group) => {
    const taxes = mysql(
        `SELECT GROUP_CONCAT(id_tax) FROM ps_tax_rule WHERE id_tax_rules_group = ${group};`
    );
    mysql(`DELETE FROM ps_tax_rule WHERE id_tax_rules_group = ${group};`);
    mysql(`DELETE FROM ps_tax_rules_group_shop WHERE id_tax_rules_group = ${group};`);
    mysql(`DELETE FROM ps_tax_rules_group WHERE id_tax_rules_group = ${group};`);
    if (taxes && taxes !== 'NULL') {
        mysql(
            `DELETE FROM ps_tax_lang WHERE id_tax IN (${taxes}); DELETE FROM ps_tax WHERE id_tax IN (${taxes});`
        );
    }
};

const createCartRules = (rules) =>
    psEval(
        `$ids = []; foreach (${php64(rules)} as $spec) {` +
            `$r = new CartRule(); foreach (Language::getIDs(false) as $l) { $r->name[$l] = $spec['name']; }` +
            `$r->date_from = date('Y-m-d H:i:s', time() - 3600); $r->date_to = date('Y-m-d H:i:s', time() + 86400);` +
            `$r->quantity = 100; $r->quantity_per_user = 100; $r->reduction_percent = $spec['percent']; $r->free_shipping = $spec['free']; $r->active = 1; $r->add(); $ids[] = (int) $r->id; }` +
            `echo implode(',', $ids);`
    );

const dropCartRules = (ids) =>
    mysql(
        `DELETE FROM ps_cart_cart_rule WHERE id_cart_rule IN (${ids}); DELETE FROM ps_cart_rule_lang WHERE id_cart_rule IN (${ids});` +
            ` DELETE FROM ps_cart_rule WHERE id_cart_rule IN (${ids});`
    );

const TEN_PERCENT = { name: 'Agent spec 10%', percent: 10, free: 0 };
const FREE_SHIPPING = { name: 'Agent spec free shipping', percent: 0, free: 1 };

/**
 * Rows of a table, to put back exactly as they were.
 */
const snapshotRows = (table, where) =>
    JSON.parse(
        psEval(
            `echo json_encode(Db::getInstance()->executeS("SELECT * FROM "._DB_PREFIX_."${table} WHERE ${where}", true, false));`
        )
    );

const restoreRows = (table, where, rows) =>
    psEval(
        `$db = Db::getInstance(); $db->execute("DELETE FROM "._DB_PREFIX_."${table} WHERE ${where}");` +
            `foreach (${php64(rows)} as $r) { $db->execute('INSERT INTO '._DB_PREFIX_.'${table} (\`' . implode('\`, \`', array_keys($r)) . '\`) VALUES (' .` +
            ` implode(', ', array_map(function ($v) { return $v === null ? 'NULL' : "'" . pSQL($v, true) . "'"; }, $r)) . ')'); }`
    );

/**
 * Remove orders and every row validateOrder and the callback wrote for them.
 */
const dropOrders = (ids) =>
    mysql(
        `DELETE FROM ps_order_detail_tax WHERE id_order_detail IN (SELECT id_order_detail FROM ps_order_detail WHERE id_order IN (${ids}));` +
            ` DELETE FROM ps_order_invoice_tax WHERE id_order_invoice IN (SELECT id_order_invoice FROM ps_order_invoice WHERE id_order IN (${ids}));` +
            ` DELETE FROM ps_order_payment WHERE order_reference IN (SELECT reference FROM ps_orders WHERE id_order IN (${ids}));` +
            ` DELETE FROM ps_order_detail WHERE id_order IN (${ids}); DELETE FROM ps_order_history WHERE id_order IN (${ids});` +
            ` DELETE FROM ps_order_carrier WHERE id_order IN (${ids}); DELETE FROM ps_order_cart_rule WHERE id_order IN (${ids});` +
            ` DELETE FROM ps_order_invoice_payment WHERE id_order IN (${ids}); DELETE FROM ps_order_invoice WHERE id_order IN (${ids});` +
            ` DELETE FROM ps_stock_mvt WHERE id_order IN (${ids}); DELETE FROM ps_monei2_order_payment WHERE id_order IN (${ids});` +
            ` DELETE FROM ps_orders WHERE id_order IN (${ids});`
    );

/**
 * A cart of ordinary checkout, product 6 to Madrid with the spec carrier.
 *
 * @return {number[]} [idCart, total in minor units]
 */
const createOrdinaryCart = () => {
    const [idCart, total, idCustomer] = psEval(
        // Cart rules read core services from the Symfony container, which the CLI does not boot.
        `require_once _PS_ROOT_DIR_ . '/app/FrontKernel.php'; $kernel = new FrontKernel('prod', false); $kernel->boot();` +
            `Context::getContext()->container = $kernel->getContainer();` +
            `$c = new Customer(); $c->firstname = 'Ordinary'; $c->lastname = 'Buyer'; $c->email = '${ORDINARY_BUYER}'; $c->is_guest = 1;` +
            `$c->passwd = Tools::hash(Tools::passwdGen()); $c->id_default_group = (int) Configuration::get('PS_GUEST_GROUP'); $c->add();` +
            `$a = new Address(); $a->id_customer = (int) $c->id; $a->alias = 'spec'; $a->id_country = (int) Country::getByIso('ES'); $a->firstname = 'Ordinary';` +
            `$a->lastname = 'Buyer'; $a->address1 = 'Calle Mayor 1'; $a->city = 'Madrid'; $a->postcode = '28013'; $a->dni = '12345678Z'; $a->add();` +
            `$cart = new Cart(); $cart->id_customer = (int) $c->id; $cart->id_address_delivery = (int) $a->id; $cart->id_address_invoice = (int) $a->id;` +
            `$cart->id_currency = (int) Configuration::get('PS_CURRENCY_DEFAULT'); $cart->id_lang = 1; $cart->id_shop = 1; $cart->id_shop_group = 1; $cart->secure_key = $c->secure_key; $cart->add();` +
            `$ctx = Context::getContext(); $ctx->cart = $cart; $ctx->customer = $c; $ctx->currency = Currency::getDefaultCurrency();` +
            `$cart->updateQty(1, 6); CartRule::autoAddToCart($ctx);` +
            `$cart->setDeliveryOption([(int) $a->id => '${CARRIER},']); $cart->update(); Cart::resetStaticCache();` +
            `echo $cart->id, ',', (int) round($cart->getOrderTotal(true, Cart::BOTH) * 100), ',', $c->id;`
    )
        .split(',')
        .map(Number);
    createdCustomers.push(idCustomer);

    return [idCart, total];
};

/**
 * Remove customers with their orders, carts, payment rows and addresses.
 *
 * @param {string} customers - Comma-separated customer ids, or 'NULL' or '' for none
 */
const dropCustomers = (customers) => {
    if (customers && customers !== 'NULL') {
        const carts = mysql(
            `SELECT GROUP_CONCAT(id_cart) FROM ps_cart WHERE id_customer IN (${customers});`
        );
        if (carts && carts !== 'NULL') {
            const orders = mysql(
                `SELECT GROUP_CONCAT(id_order) FROM ps_orders WHERE id_cart IN (${carts});`
            );
            if (orders && orders !== 'NULL') {
                dropOrders(orders);
            }
            mysql(
                `DELETE FROM ps_monei2_order_payment WHERE id_payment IN (SELECT id_payment FROM ps_monei2_payment WHERE id_cart IN (${carts}));` +
                    ` DELETE FROM ps_monei2_history WHERE id_payment IN (SELECT id_payment FROM ps_monei2_payment WHERE id_cart IN (${carts}));` +
                    ` DELETE FROM ps_cart_product WHERE id_cart IN (${carts}); DELETE FROM ps_cart_cart_rule WHERE id_cart IN (${carts});` +
                    ` DELETE FROM ps_monei2_payment WHERE id_cart IN (${carts}); DELETE FROM ps_cart WHERE id_cart IN (${carts});`
            );
        }
        mysql(
            `DELETE FROM ps_address WHERE id_customer IN (${customers}); DELETE FROM ps_customer_group WHERE id_customer IN (${customers});` +
                // By id only: an order call gives the checkout's guest the buyer's email.
                ` DELETE FROM ps_guest WHERE id_customer IN (${customers}); DELETE FROM ps_customer WHERE id_customer IN (${customers});`
        );
    }
};

/**
 * Remove every checkout this run made, with its guest, carts and addresses, and the
 * ordinary buyers it made.
 */
const dropCheckouts = () => {
    if (createdCheckouts.size === 0 && createdCustomers.length === 0) {
        return;
    }
    const where = `checkout_id IN (${[...createdCheckouts, ''].map((id) => `'${id}'`).join(', ')})`;
    dropCustomers(
        mysql(
            `SELECT GROUP_CONCAT(id_customer) FROM ps_customer WHERE id_customer IN (SELECT id_customer FROM ps_monei2_agent_checkout WHERE ${where})` +
                ` OR id_customer IN (${[...createdCustomers, 0].join(', ')});`
        )
    );
    mysql(
        `DELETE FROM ps_monei2_agent_attempt WHERE ${where}; DELETE FROM ps_monei2_agent_checkout WHERE ${where};`
    );
};

const FEED = 'monei-agent-feed.jsonl.gz';

/**
 * A feed path. The settings page shows the fallback (index.php/) with friendly
 * URLs off and the bare one with them on.
 */
const feedPath = (shopPath = '', { fallback = false } = {}) =>
    `${shopPath}/${fallback ? 'index.php/' : ''}${FEED}`;

/**
 * Cloudflare keeps a 200 .gz for its max-age, so every request through the tunnel
 * asks a URL the edge has not seen. The module ignores the query string.
 */
const unseen = (path) => `${path}?spec=${crypto.randomBytes(6).toString('hex')}`;

const FEED_FILES = '/var/www/html/var/cache/*/monei/agent-feed-*';

const clearFeedCache = () => exec(['sh', '-c', `rm -f ${FEED_FILES}`]);

const feedFile = (idShop) =>
    exec(['sh', '-c', `ls /var/www/html/var/cache/*/monei/agent-feed-${idShop}-test.jsonl.gz`]);

const mtime = (file) => Number(exec(['stat', '-c', '%Y', file]));

const ageFile = (file, seconds) => exec(['touch', '-d', `@${now() - seconds}`, file]);

/**
 * The status and headers the shop's own nginx sends, before Cloudflare. ⚠️ The dev
 * zone's Browser Cache TTL rewrites Cache-Control to max-age=14400 at the edge, so
 * the contract's Cache-Control is read here.
 */
const originHeaders = (path, method = 'GET') => {
    const raw = exec([
        'curl',
        '-sk',
        '-o',
        '/dev/null',
        '-D',
        '-',
        '-X',
        method,
        ...(method === 'HEAD' ? ['-I'] : []),
        '-H',
        `Host: ${new URL(baseUrl()).host}`,
        `https://localhost${path}`,
    ]);
    const [statusLine, ...lines] = raw.split(/\r?\n/).filter(Boolean);
    const headers = {};
    for (const line of lines) {
        const at = line.indexOf(':');
        headers[line.slice(0, at).trim().toLowerCase()] = line.slice(at + 1).trim();
    }

    return { status: Number(statusLine.split(' ')[1]), headers };
};

/**
 * @return {object[]} The product objects of a feed body; each line ends with \n
 */
const feedRows = (gzip) => {
    const text = zlib.gunzipSync(gzip).toString('utf8');
    expect(text === '' || text.endsWith('\n'), 'every line ends with \\n').toBe(true);

    return text
        .split('\n')
        .filter(Boolean)
        .map((line) => JSON.parse(line));
};

const getFeed = async (request, path = feedPath()) => {
    const response = await request.get(unseen(path), { maxRedirects: 0 });
    expect(response.status(), path).toBe(200);

    return feedRows(await response.body());
};

const minorOf = (price) => Number(price.split(' ')[0].replace('.', ''));

const setShopConfig = (idShop, name, value) =>
    psEval(`Configuration::updateValue('${name}', ${php64(value)}, false, 1, ${idShop});`);

test.describe('agent seller: quote and order routes', () => {
    let configRows;
    let stockRows;
    let taxGroup;
    let taxRows;
    let dniRow;

    test.beforeAll(() => {
        configRows = snapshotConfig(CONFIG);
        // The callback rows place real orders, which take stock.
        stockRows = snapshotRows('stock_available', 'id_product IN (6, 7)');
        seedRegistration();
        setEverywhere('MONEI_PRODUCTION_MODE', null);
        // Every Spanish address of this spec runs as on stock PrestaShop, which asks
        // for a DNI, and no agent sends one.
        dniRow = mysql(ES_DNI);
        setDni(1);
        taxRows = snapshotTaxes();
        taxGroup = createTaxes();
        assignTaxes(taxGroup);
    });

    test.afterAll(() => {
        restoreConfig(CONFIG, configRows);
        restoreRows('stock_available', 'id_product IN (6, 7)', stockRows);
        setDni(dniRow);
        if (taxRows) {
            restoreTaxes(taxRows);
        }
        if (taxGroup) {
            dropTaxes(taxGroup);
        }
        dropCheckouts();
    });

    test.describe('routes (item 19)', () => {
        test('the pinned routes answer with friendly URLs off and on', async ({ request }) => {
            // Bug caught: a shop URL setting breaks the signed routes.
            try {
                for (const rewriting of ['0', '1']) {
                    setEverywhere('PS_REWRITING_SETTINGS', rewriting);
                    const id = newCheckoutId();
                    const quote = await answer(
                        await post(
                            request,
                            'quote',
                            quoteBody({ id, address: MADRID, selected: CARRIER })
                        )
                    );
                    expect(quote.status, `quote, rewriting ${rewriting}`).toBe(200);
                    const order = await answer(
                        await post(request, 'order', {
                            ...orderBody({
                                id,
                                address: MADRID,
                                selected: CARRIER,
                                expectedTotal: 1,
                            }),
                            currency: 'JOD',
                        })
                    );
                    expect(order, `order, rewriting ${rewriting}`).toEqual({
                        status: 200,
                        body: { error: 'total_changed' },
                    });
                }
            } finally {
                setEverywhere('PS_REWRITING_SETTINGS', '1');
            }
        });

        test('a GET is 405', async ({ request }) => {
            const response = await request.get(route('quote'), { maxRedirects: 0 });
            expect(response.status()).toBe(405);
            expect(response.headers().allow).toBe('POST');
        });

        test('a signed body over 256 KB is 401, one at 256 KB is read', async ({ request }) => {
            // Bug caught: an unbounded read, or a limit that refuses a valid body.
            const sized = (bytes) => {
                const body = quoteBody({ id: newCheckoutId(), address: MADRID });
                const base = Buffer.byteLength(JSON.stringify({ ...body, pad: '' }));

                return JSON.stringify({ ...body, pad: 'x'.repeat(bytes - base) });
            };
            expect(Buffer.byteLength(sized(262144))).toBe(262144);
            expect((await post(request, 'quote', sized(262145))).status()).toBe(401);
            expect((await post(request, 'quote', sized(262144))).status()).toBe(200);
        });

        test('a bad signature is 401, a malformed request 400', async ({ request }) => {
            const body = JSON.stringify(quoteBody({ id: newCheckoutId() }));
            const valid = sign(body);
            const forged = await request.post(route('quote'), {
                data: body,
                headers: {
                    'Content-Type': 'application/json',
                    'MONEI-Signature': valid.slice(0, -1) + (valid.endsWith('0') ? '1' : '0'),
                },
                maxRedirects: 0,
            });
            expect(forged.status()).toBe(401);
            // Signed for the other route.
            expect(
                (await post(request, 'order', quoteBody({ id: newCheckoutId() }))).status()
            ).toBe(401);
            expect(
                (
                    await post(request, 'quote', quoteBody({ id: newCheckoutId(), lines: [] }))
                ).status()
            ).toBe(400);
        });

        test('an order signed for live while the shop is in test is 200 mode', async ({
            request,
        }) => {
            // Bug caught: a test-mode shop takes a live order, or the reverse.
            const id = newCheckoutId();
            const order = await answer(
                await post(
                    request,
                    'order',
                    orderBody({
                        id,
                        mode: 'live',
                        address: MADRID,
                        selected: CARRIER,
                        expectedTotal: 1,
                    })
                )
            );
            expect(order).toEqual({ status: 200, body: { error: 'mode' } });
            const quote = await post(request, 'quote', quoteBody({ id, mode: 'live' }));
            expect(quote.status()).toBe(404);
            expect(checkoutRow(id).idQuoteCart).toBeNull();
        });
    });

    test('a body signed for shop 1 is refused at shop 2', async ({ request }) => {
        // Bug caught: one AgentShop's signed request reaches another shop's carts.
        const foreign = await post(request, 'quote', quoteBody({ id: newCheckoutId(), shop: 1 }), {
            shopPath: '/shop2',
        });
        expect(foreign.status()).toBe(401);
        const own = await post(request, 'quote', quoteBody({ id: newCheckoutId(), shop: 2 }), {
            shopPath: '/shop2',
        });
        expect(own.status()).toBe(200);
    });

    test('shop 2 refuses a checkout id of shop 1 and leaves it as it was', async ({ request }) => {
        // Bug caught: a request signed for shop 2 with a known checkout id of shop 1
        // replays shop 1's payment. AgentOrderTest covers the other cases.
        const id = newCheckoutId();
        const args = { id, address: MADRID, selected: CARRIER };
        const { idCart, paymentId, total } = await createAttempt(request, args);
        const before = [checkoutRow(id), attemptRows(id), cartLines(idCart)];

        const foreign = await post(
            request,
            'order',
            orderBody({ ...args, shop: 2, expectedTotal: total }),
            { shopPath: '/shop2' }
        );
        expect(await answer(foreign)).toEqual({ status: 400, body: { error: 'request' } });

        expect([checkoutRow(id), attemptRows(id), cartLines(idCart)]).toEqual(before);
        expect((await orderCall(request, args, 1, total)).body.paymentId).toBe(paymentId);
    });

    test('maintenance answers JSON 503', async ({ request }) => {
        // Bug caught: the maintenance page's HTML reaches MONEI as a shop answer.
        try {
            setEverywhere('PS_SHOP_ENABLE', '0');
            setEverywhere('PS_MAINTENANCE_IP', '');
            const response = await post(request, 'quote', quoteBody({ id: newCheckoutId() }));
            expect(response.status()).toBe(503);
            expect(response.headers()['content-type']).toContain('application/json');
            expect(await response.json()).toEqual({ error: 'unavailable' });
        } finally {
            setEverywhere('PS_SHOP_ENABLE', '1');
        }
    });

    // No restricted-country row: core geolocation runs only with a MaxMind database
    // in app/Resources/geoip, which the dev stack lacks. AgentWiringTest pins it.

    test.describe('quote messages', () => {
        test('unsellable products are not_found and left out of lines', async ({ request }) => {
            // Bug caught: an agent buys what the shop does not sell, or a line is
            // sent with quantity 0.
            const products = 'id_product IN (7, 8, 15)';
            const product = snapshotRows('product', products);
            const productShops = snapshotRows('product_shop', products);
            try {
                mysql(
                    `UPDATE ps_product SET active = 0 WHERE id_product = 7; UPDATE ps_product_shop SET active = 0 WHERE id_product = 7;` +
                        ` UPDATE ps_product SET visibility = 'none' WHERE id_product = 8; UPDATE ps_product_shop SET visibility = 'none' WHERE id_product = 8;` +
                        ` UPDATE ps_product SET available_for_order = 0 WHERE id_product = 15; UPDATE ps_product_shop SET available_for_order = 0 WHERE id_product = 15;`
                );
                const lines = ['6', '7', '8', '15', '1-99999', '1'].map((id) => ({
                    id,
                    quantity: 1,
                }));
                const { status, body } = await answer(
                    await post(
                        request,
                        'quote',
                        quoteBody({ id: newCheckoutId(), lines, address: MADRID })
                    )
                );
                expect(status).toBe(200);
                expectQuoteShape(body);
                expect(body.lines.map((l) => l.id)).toEqual(['6']);
                expect(body.messages).toEqual(
                    ['7', '8', '15', '1-99999', '1'].map((lineId) => ({
                        code: 'not_found',
                        lineId,
                    }))
                );
            } finally {
                restoreRows('product', products, product);
                restoreRows('product_shop', products, productShops);
            }
        });

        test('a combination the shop does not carry is not_found', async ({ request }) => {
            // Bug caught: a combination of another shop reads as out_of_stock, as if
            // this shop sold it and could restock it.
            const idAttribute = mysql(
                'SELECT id_product_attribute FROM ps_product_attribute_shop WHERE id_product = 1 AND id_shop = 1 AND default_on IS NULL ORDER BY id_product_attribute LIMIT 1;'
            );
            try {
                mysql(
                    `UPDATE ps_product_attribute_shop SET id_shop = 99 WHERE id_product_attribute = ${idAttribute} AND id_shop = 1;`
                );
                const { status, body } = await answer(
                    await post(
                        request,
                        'quote',
                        quoteBody({
                            id: newCheckoutId(),
                            lines: [{ id: `1-${idAttribute}`, quantity: 1 }],
                            address: MADRID,
                        })
                    )
                );
                expect(status).toBe(200);
                expect(body.lines).toEqual([]);
                expect(body.messages).toEqual([{ code: 'not_found', lineId: `1-${idAttribute}` }]);
            } finally {
                mysql(
                    `UPDATE ps_product_attribute_shop SET id_shop = 1 WHERE id_product_attribute = ${idAttribute} AND id_shop = 99;`
                );
            }
        });

        test('a product with no stock is out_of_stock, one that needs a customization not_found', async ({
            request,
        }) => {
            const [quantity, outOfStock] = mysql(
                'SELECT quantity, out_of_stock FROM ps_stock_available WHERE id_product = 7 AND id_product_attribute = 0 AND id_shop = 1;'
            ).split('\t');
            try {
                setStock(7, 0, 0, 0);
                const { body } = await answer(
                    await post(
                        request,
                        'quote',
                        quoteBody({
                            id: newCheckoutId(),
                            lines: ['7', '19', '6'].map((id) => ({ id, quantity: 1 })),
                            address: MADRID,
                        })
                    )
                );
                expectQuoteShape(body);
                expect(body.messages).toEqual([
                    { code: 'out_of_stock', lineId: '7' },
                    { code: 'not_found', lineId: '19' },
                ]);
                expect(body.lines.map((l) => l.id)).toEqual(['6']);
            } finally {
                setStock(7, 0, quantity, outOfStock);
            }
        });

        test('two lines of one product are out_of_stock when together they pass its stock', async ({
            request,
        }) => {
            // Bug caught: 7 and 7-0 fill one cart line, the second add fails on stock,
            // and each line alone fits, so the quote drops a unit with no message.
            const [quantity, outOfStock] = mysql(
                'SELECT quantity, out_of_stock FROM ps_stock_available WHERE id_product = 7 AND id_product_attribute = 0 AND id_shop = 1;'
            ).split('\t');
            const args = {
                id: newCheckoutId(),
                lines: [
                    { id: '7', quantity: 2 },
                    { id: '7-0', quantity: 1 },
                ],
                address: MADRID,
                selected: CARRIER,
            };
            try {
                setStock(7, 0, 2, 0);
                const { body } = await answer(await post(request, 'quote', quoteBody(args)));
                expectQuoteShape(body);
                expect(body.messages).toEqual([
                    { code: 'out_of_stock', lineId: '7' },
                    { code: 'out_of_stock', lineId: '7-0' },
                ]);
                // The order is refused before any create, so no unit goes unpaid.
                const order = await post(
                    request,
                    'order',
                    orderBody({ ...args, expectedTotal: body.totals.total })
                );
                expect(await order.text()).toBe('{"error":"out_of_stock"}');
                expect(attemptRows(args.id)).toBe('');
            } finally {
                setStock(7, 0, quantity, outOfStock);
            }
        });

        test('an address no carrier serves is no_shipping, a virtual cart needs no shipping', async ({
            request,
        }) => {
            // Bug caught: a quote offers shipping the order cannot use.
            try {
                mysql("UPDATE ps_country SET active = 1 WHERE iso_code = 'NZ';");
                const far = await answer(
                    await post(
                        request,
                        'quote',
                        quoteBody({ id: newCheckoutId(), address: WELLINGTON })
                    )
                );
                expectQuoteShape(far.body);
                expect(far.body.shippingOptions).toEqual([]);
                expect(codes(far.body)).toEqual(['no_shipping']);
            } finally {
                mysql("UPDATE ps_country SET active = 0 WHERE iso_code = 'NZ';");
            }

            const virtual = await answer(
                await post(
                    request,
                    'quote',
                    quoteBody({ id: newCheckoutId(), lines: [{ id: '12', quantity: 1 }] })
                )
            );
            expectQuoteShape(virtual.body);
            expect(virtual.body.shippingOptions).toEqual([]);
            expect(virtual.body.messages).toEqual([]);
            expect(virtual.body.totals.total).toBe(900);
        });

        test('a second Spanish quote of one checkout prices the new postcode', async ({
            request,
        }) => {
            // Bug caught: the address is saved through AddressWithoutIdNumber while core
            // reads an \\Address it cached earlier in the request, so a move from Madrid
            // to Canarias is taxed at 21 % instead of 7 %, and a real payment is held.
            const id = newCheckoutId();
            const taxOf = async (address) =>
                (await answer(await post(request, 'quote', quoteBody({ id, address })))).body.totals
                    .tax;
            // One unit of product 6, 11.90 net: 21 % is 2.50, 7 % is 0.83.
            expect(await taxOf(MADRID)).toBe(250);
            expect(await taxOf(CANARIAS)).toBe(83);
            expect(await taxOf(MADRID)).toBe(250);
        });

        test('a Spanish address with no DNI is quoted with shipping', async ({ request }) => {
            // Bug caught: a stock Spanish shop sells nothing physical to agents, because
            // core refuses an address with no DNI and no agent sends one.
            expect(mysql(ES_DNI)).toBe('1');
            const { status, body } = await answer(
                await post(
                    request,
                    'quote',
                    quoteBody({ id: newCheckoutId(), address: MADRID, selected: CARRIER })
                )
            );
            expect(status).toBe(200);
            expectQuoteShape(body);
            expect(body.messages).toEqual([]);
            expect(body.shippingOptions.map((o) => o.id)).toContain(CARRIER);
            expect(body.totals.shipping).toBeGreaterThan(0);
        });
    });

    test('the first quote with no selectedShipping passes the totals shape', async ({
        request,
    }) => {
        // Bug caught: shipping or its tax counted before the agent picks a carrier.
        const { status, body } = await answer(
            await post(
                request,
                'quote',
                quoteBody({
                    id: newCheckoutId(),
                    lines: [{ id: '6', quantity: 2 }],
                    address: MADRID,
                })
            )
        );
        expect(status).toBe(200);
        expectQuoteShape(body);
        expect(body.shippingOptions.map((o) => o.id)).toContain(CARRIER);
        // 2 × 11.90 at 21 %: one line of 28.80, tax 5.00.
        expect(body.lines).toEqual([
            expect.objectContaining({ id: '6', quantity: 2, amountTax: 500, amountTotal: 2880 }),
        ]);
        expect(body.totals).toEqual({ subtotal: 2380, tax: 500, shipping: 0, total: 2880 });
        expect(body.currency).toBe('EUR');
    });

    test('automatic cart rules: quote total = payment amount', async ({ request }) => {
        // Bug caught: the quote misses a discount or free shipping the create charges.
        const rules = createCartRules([TEN_PERCENT, FREE_SHIPPING]);
        try {
            const id = newCheckoutId();
            const args = {
                id,
                lines: [{ id: '6', quantity: 2 }],
                address: MADRID,
                selected: CARRIER,
            };
            const { quote, order } = await quoteAndOrder(request, args);
            // 28.80 less 10 %, shipping free.
            expect(quote.shippingOptions.find((o) => o.id === CARRIER).amount).toBe(0);
            expect(quote.totals.shipping).toBe(0);
            expect(quote.totals.total).toBe(2592);
            expect(order.status).toBe(200);
            expect(order.body.amount).toBe(2592);
            expect(attemptRows(id)).toMatch(/^1\t2592\tEUR\t/);
        } finally {
            dropCartRules(rules);
        }
    });

    test('a state zone and a state tax: quote total = create amount', async ({ request }) => {
        // Bug caught: the quote prices by the country while the cart prices by the state.
        const id = newCheckoutId();
        const { quote } = await quoteAndOrder(request, {
            id,
            address: NEW_YORK,
            selected: CARRIER,
        });
        // 11.90 + 8 % = 12.85; shipping 5.00 + 2.00 handling, + 8 % = 0.56.
        expect(quote.totals).toEqual({ subtotal: 1190, tax: 151, shipping: 700, total: 2041 });
        // The reservation stores the create amount before MONEI answers (Bizum
        // refuses a US buyer).
        expect(attemptRows(id)).toMatch(/^1\t2041\tEUR\t/);

        const zone = mysql(
            "SELECT id_zone FROM ps_state WHERE iso_code = 'NY' AND id_country = (SELECT id_country FROM ps_country WHERE iso_code = 'US');"
        );
        try {
            mysql(
                "UPDATE ps_state SET id_zone = 5 WHERE iso_code = 'NY' AND id_country = (SELECT id_country FROM ps_country WHERE iso_code = 'US');"
            );
            const moved = await answer(
                await post(request, 'quote', quoteBody({ id: newCheckoutId(), address: NEW_YORK }))
            );
            expect(codes(moved.body)).toEqual(['no_shipping']);
            const other = await answer(
                await post(
                    request,
                    'quote',
                    quoteBody({ id: newCheckoutId(), address: CALIFORNIA })
                )
            );
            expect(other.body.shippingOptions.map((o) => o.id)).toContain(CARRIER);
        } finally {
            mysql(
                `UPDATE ps_state SET id_zone = ${zone} WHERE iso_code = 'NY' AND id_country = (SELECT id_country FROM ps_country WHERE iso_code = 'US');`
            );
        }
    });

    test('a quote and an order leave the visitor cart and cookie alone', async ({ page }) => {
        // Bug caught: an agent request through the browser's cookies writes the
        // shopper's cart or session.
        await page.goto('/6-mug-the-best-is-yet-to-come.html', { waitUntil: 'domcontentloaded' });
        await page.locator('[data-button-action="add-to-cart"]').first().click();
        await page.locator('#blockcart-modal, .cart-content').first().waitFor();
        const visitorCart = mysql('SELECT MAX(id_cart) FROM ps_cart;');
        const before = cartLines(visitorCart);
        expect(before).not.toBe('');

        const id = newCheckoutId();
        const responses = [
            await post(
                page.request,
                'quote',
                quoteBody({ id, lines: [{ id: '7', quantity: 3 }], address: MADRID })
            ),
            // An order that rebuilds its cart, then refuses at the total.
            await post(
                page.request,
                'order',
                orderBody({
                    id,
                    lines: [{ id: '7', quantity: 3 }],
                    address: MADRID,
                    selected: CARRIER,
                    expectedTotal: 1,
                })
            ),
        ];
        expect(await responses[1].json()).toEqual({ error: 'total_changed' });
        for (const response of responses) {
            const cookies = response
                .headersArray()
                .filter((h) => h.name.toLowerCase() === 'set-cookie');
            expect(cookies.filter((h) => /^PrestaShop-/.test(h.value))).toEqual([]);
        }
        expect(cartLines(visitorCart)).toBe(before);
        await page.goto('/cart?action=show', { waitUntil: 'domcontentloaded' });
        await expect(page.getByText('Mug The best is yet to come').first()).toBeVisible();
    });

    test.describe.serial('a paid Bizum attempt', () => {
        const id = newCheckoutId();
        const args = { id, address: CANARIAS, selected: CARRIER };
        let paymentId;
        let orderRef;
        let total;

        test('two concurrent orders give one create (items 6-7)', async ({ request }) => {
            // Bug caught: a retried or doubled order call charges the buyer twice.
            const quote = await answer(await post(request, 'quote', quoteBody(args)));
            expectQuoteShape(quote.body);
            // Canarias: 7 % only, on the line (0.83) and the 7.00 shipping (0.49).
            expect(quote.body.totals).toEqual({
                subtotal: 1190,
                tax: 132,
                shipping: 700,
                total: 2022,
            });
            total = quote.body.totals.total;

            const body = orderBody({ ...args, expectedTotal: total });
            const answers = await Promise.all(
                [post(request, 'order', body), post(request, 'order', body)].map(async (r) =>
                    answer(await r)
                )
            );
            const won = answers.filter((a) => a.body.paymentId);
            expect(won.length).toBeGreaterThanOrEqual(1);
            ({ paymentId, orderRef } = won[0].body);
            expect(won[0].body).toEqual({ paymentId, amount: total, currency: 'EUR', orderRef });
            for (const a of answers) {
                expect(a.status).toBe(200);
                expect([
                    JSON.stringify({ error: 'in_flight', orderRef }),
                    JSON.stringify(won[0].body),
                ]).toContain(JSON.stringify(a.body));
            }

            const checkout = checkoutRow(id);
            expect(checkout.orderRef).toBe(orderRef);
            expect(attemptRows(id)).toBe(`1\t${total}\tEUR\tfinished`);
            expect(
                mysql(`SELECT COUNT(*) FROM ps_monei2_payment WHERE id_cart = ${checkout.idCart};`)
            ).toBe('1');

            const replay = await answer(await post(request, 'order', body));
            expect(replay.body).toEqual(won[0].body);
        });

        test('the payment carries the phone, metadata and orderRef (item 4)', () => {
            // Bug caught: a payment MONEI cannot tie back to the checkout and attempt.
            const { idCart } = checkoutRow(id);
            const payment = moneiPayment(paymentId);
            expect(payment.amount).toBe(total);
            expect(payment.paymentMethod.bizum.phoneNumber).toBe(BIZUM_PHONE);
            expect(payment.metadata).toEqual(
                expect.objectContaining({ agentCheckoutId: id, attempt: 1, cart_id: idCart })
            );
            expect(payment.orderId).toBe(orderRef);
            expect(orderRef).toBe(moneiOrderIdFor(idCart, 1));
        });

        test('a later quote leaves the order cart as it was', async ({ request }) => {
            // Bug caught: a quote rewrites the cart a pending payment will settle.
            const { idCart } = checkoutRow(id);
            const lines = cartLines(idCart);
            // The address row too: a quote that rewrote it in place would keep the ids.
            const addressOf = () =>
                mysql(
                    `SELECT c.id_address_delivery, c.id_address_invoice, a.postcode, a.city FROM ps_cart c ` +
                        `JOIN ps_address a ON a.id_address = c.id_address_delivery WHERE c.id_cart = ${idCart};`
                );
            const address = addressOf();
            expect(address).toMatch(/\t35001\tLas Palmas de Gran Canaria$/);
            const quote = await answer(
                await post(
                    request,
                    'quote',
                    quoteBody({
                        id,
                        lines: [{ id: '7', quantity: 2 }],
                        address: MADRID,
                        selected: CARRIER,
                    })
                )
            );
            expect(quote.status).toBe(200);
            expect(quote.body.lines.map((l) => l.id)).toEqual(['7']);
            expect(cartLines(idCart)).toBe(lines);
            expect(addressOf()).toBe(address);
        });

        test('Bizum off refuses a new order and still replays (test 23)', async ({ request }) => {
            // Bug caught: a gateway the merchant turned off still takes agent
            // payments, or a paid checkout never completes.
            try {
                setEverywhere('MONEI_ALLOW_BIZUM', '0');
                const fresh = newCheckoutId();
                const { order } = await quoteAndOrder(request, {
                    id: fresh,
                    address: MADRID,
                    selected: CARRIER,
                });
                expect(JSON.stringify(order.body)).toBe(
                    '{"error":"create_failed","code":"method_unavailable","statusCode":"method_unavailable"}'
                );
                expect(checkoutRow(fresh).idCart).toBeNull();
                expect(attemptRows(fresh)).toBe('');

                const replay = await answer(
                    await post(request, 'order', orderBody({ ...args, expectedTotal: total }))
                );
                expect(replay.body.paymentId).toBe(paymentId);
            } finally {
                setEverywhere('MONEI_ALLOW_BIZUM', '1');
            }
        });

        test('JPY and JOD are refused before any create, a JPY attempt replays (test 28)', async ({
            request,
        }) => {
            // Bug caught: a JPY or JOD agent payment charges an amount the buyer did
            // not accept.
            const created = [];
            const ensure = (iso, numeric, precision) => {
                const existing = mysql(
                    `SELECT id_currency FROM ps_currency WHERE iso_code = '${iso}' AND deleted = 0;`
                );
                if (existing) {
                    return {
                        id: existing,
                        active: mysql(
                            `SELECT active FROM ps_currency WHERE id_currency = ${existing};`
                        ),
                        isOnShop:
                            mysql(
                                `SELECT COUNT(*) FROM ps_currency_shop WHERE id_currency = ${existing} AND id_shop = 1;`
                            ) !== '0',
                    };
                }
                const idCurrency = psEval(
                    `$c = new Currency(); $c->iso_code = '${iso}'; $c->numeric_iso_code = '${numeric}'; $c->precision = ${precision}; $c->conversion_rate = 1; $c->active = 1;` +
                        `foreach (Language::getIDs(false) as $l) { $c->name[$l] = '${iso}'; $c->symbol[$l] = '${iso}'; } $c->add(); echo (int) $c->id;`
                );
                created.push(idCurrency);

                return { id: idCurrency, active: '0', isOnShop: true };
            };
            const currencies = [ensure('JPY', '392', 0), ensure('JOD', '400', 3)];
            try {
                for (const [i, iso] of ['JPY', 'JOD'].entries()) {
                    const { id: idCurrency } = currencies[i];
                    mysql(
                        `UPDATE ps_currency SET active = 1 WHERE id_currency = ${idCurrency};` +
                            ` INSERT IGNORE INTO ps_currency_shop (id_currency, id_shop, conversion_rate) VALUES (${idCurrency}, 1, 1);`
                    );
                    setEverywhere('PS_CURRENCY_DEFAULT', idCurrency);
                    const fresh = newCheckoutId();
                    const quote = await answer(
                        await post(
                            request,
                            'quote',
                            quoteBody({
                                id: fresh,
                                address: MADRID,
                                selected: CARRIER,
                                currency: iso,
                            })
                        )
                    );
                    expect(quote.status).toBe(200);
                    expectQuoteShape(quote.body);
                    expect(
                        codes(quote.body).filter((code) => code === 'price_changed')
                    ).toHaveLength(1);
                    const order = await post(
                        request,
                        'order',
                        orderBody({
                            id: fresh,
                            address: MADRID,
                            selected: CARRIER,
                            currency: iso,
                            expectedTotal: quote.body.totals.total,
                        })
                    );
                    expect(await order.text()).toBe('{"error":"total_changed"}');
                    expect(checkoutRow(fresh).idCart).toBeNull();
                    expect(attemptRows(fresh)).toBe('');

                    // v1.2.1: an order in a supported currency is refused too.
                    const inEuro = newCheckoutId();
                    const euroOrder = await post(
                        request,
                        'order',
                        orderBody({
                            id: inEuro,
                            address: MADRID,
                            selected: CARRIER,
                            expectedTotal: quote.body.totals.total,
                        })
                    );
                    expect(await euroOrder.text()).toBe('{"error":"total_changed"}');
                    expect(checkoutRow(inEuro).idCart).toBeNull();
                    expect(attemptRows(inEuro)).toBe('');
                }
            } finally {
                setEverywhere('PS_CURRENCY_DEFAULT', '1');
                for (const { id: idCurrency, active, isOnShop } of currencies) {
                    mysql(
                        `UPDATE ps_currency SET active = ${active} WHERE id_currency = ${idCurrency};` +
                            (isOnShop
                                ? ''
                                : ` DELETE FROM ps_currency_shop WHERE id_currency = ${idCurrency} AND id_shop = 1;`)
                    );
                }
                for (const idCurrency of created) {
                    mysql(
                        `DELETE FROM ps_currency_shop WHERE id_currency = ${idCurrency}; DELETE FROM ps_currency_lang WHERE id_currency = ${idCurrency};` +
                            ` DELETE FROM ps_currency WHERE id_currency = ${idCurrency};`
                    );
                }
            }

            try {
                mysql(
                    `UPDATE ps_monei2_agent_attempt SET currency = 'JPY' WHERE checkout_id = '${id}' AND attempt = 1;`
                );
                const replay = await answer(
                    await post(request, 'order', {
                        ...orderBody({ ...args, expectedTotal: total }),
                        currency: 'JPY',
                    })
                );
                expect(replay.body.paymentId).toBe(paymentId);
            } finally {
                mysql(
                    `UPDATE ps_monei2_agent_attempt SET currency = 'EUR' WHERE checkout_id = '${id}' AND attempt = 1;`
                );
            }
        });

        test('a quote and an order follow a shop currency change', async ({ request }) => {
            // Bug caught: the checkout's quote cart keeps the old currency, so every
            // quote says price_changed and every order total_changed.
            const fresh = newCheckoutId();
            const args = { id: fresh, address: MADRID, selected: CARRIER };
            try {
                const before = await answer(await post(request, 'quote', quoteBody(args)));
                expect(before.body.currency).toBe('EUR');
                setEverywhere(
                    'PS_CURRENCY_DEFAULT',
                    mysql(
                        "SELECT id_currency FROM ps_currency WHERE iso_code = 'USD' AND deleted = 0 AND active = 1;"
                    )
                );
                const { quote, order } = await quoteAndOrder(request, { ...args, currency: 'USD' });
                expect(quote.currency).toBe('USD');
                expect(codes(quote)).toEqual([]);
                expect(order.body.error).not.toBe('total_changed');
                expect(attemptRows(fresh)).toMatch(new RegExp(`^1\t${quote.totals.total}\tUSD\t`));
            } finally {
                setEverywhere('PS_CURRENCY_DEFAULT', '1');
            }
        });

        test('the store refuses a second reservation and a stale finish (items 6-7)', () => {
            // Bug caught: two requests both win the create, or a late answer
            // overwrites a settled attempt.
            const store =
                `Module::getInstanceByName('monei');` +
                `$s = new PsMonei\\Service\\Agent\\AgentAttemptStore(Context::getContext(), function () { return 'XXXXXXXXX'; });` +
                `$v = ['amount' => 1, 'currency' => 'EUR', 'linesHash' => str_repeat('0', 64), 'startedAt' => time()];`;
            const fresh = newCheckoutId();
            expect(
                psEval(
                    `${store} echo json_encode([$s->reserve('${fresh}', 1, $v), $s->reserve('${fresh}', 1, $v), $s->reserve('${id}', 1, $v)]);`
                )
            ).toBe('[true,false,false]');
            expect(attemptRows(id)).toBe(`1\t${total}\tEUR\tfinished`);
            expect(checkoutRow(id).orderRef).toBe(orderRef);
            expect(() =>
                mysql(
                    `INSERT INTO ps_monei2_agent_attempt VALUES ('${id}', 1, 1, 'EUR', '', 'creating', 0, NULL);`
                )
            ).toThrow(/Duplicate/);

            const result = mysql(
                `SELECT result FROM ps_monei2_agent_attempt WHERE checkout_id = '${id}' AND attempt = 1;`
            );
            psEval(
                `${store} $s->finish('${id}', 1, 'finished', ['error' => 'unknown'], 'creating');`
            );
            expect(
                mysql(
                    `SELECT result FROM ps_monei2_agent_attempt WHERE checkout_id = '${id}' AND attempt = 1;`
                )
            ).toBe(result);

            const lower = trackCheckout(`ucs_aaaa${'0'.repeat(28)}`);
            const upper = trackCheckout(`ucs_AAAA${'0'.repeat(28)}`);
            psEval(
                `${store} $s->ensureCheckout('${lower}', 'test'); $s->ensureCheckout('${upper}', 'test');`
            );
            expect(
                mysql(
                    `SELECT COUNT(*) FROM ps_monei2_agent_checkout WHERE checkout_id IN ('${lower}', '${upper}');`
                )
            ).toBe('2');
        });
    });

    test.describe('a virtual order with no address takes the address the quote priced', () => {
        const SHOP_ADDRESS = [
            'PS_COUNTRY_DEFAULT',
            'PS_SHOP_COUNTRY_ID',
            'PS_SHOP_STATE_ID',
            'PS_SHOP_CODE',
        ];
        const products = 'id_product = 12';
        const addressOfCart = (idCart) =>
            mysql(
                `SELECT CONCAT_WS('/', a.id_country, a.id_state, a.postcode) FROM ps_address a JOIN ps_cart c ON c.id_address_delivery = a.id_address WHERE c.id_cart = ${Number(idCart)};`
            );
        let configRows;
        let product;
        let productShops;
        let stock;

        test.beforeEach(() => {
            configRows = snapshotConfig(SHOP_ADDRESS);
            product = snapshotRows('product', products);
            productShops = snapshotRows('product_shop', products);
            // The paid order takes stock.
            stock = snapshotRows('stock_available', products);
            mysql(
                `UPDATE ps_product SET id_tax_rules_group = ${taxGroup} WHERE ${products}; UPDATE ps_product_shop SET id_tax_rules_group = ${taxGroup} WHERE ${products};`
            );
        });

        test.afterEach(() => {
            restoreConfig(SHOP_ADDRESS, configRows);
            restoreRows('product', products, product);
            restoreRows('product_shop', products, productShops);
            restoreRows('stock_available', products, stock);
        });

        test('in a default country with states, and the order is paid', async ({ request }) => {
            // Bug caught: the fallback address takes the default country and no state,
            // the country needs one, no address is saved, and every order of the
            // quoted cart answers total_changed.
            const [es, states] = mysql(
                "SELECT id_country, contains_states FROM ps_country WHERE iso_code = 'ES';"
            ).split('\t');
            mysql("UPDATE ps_country SET contains_states = 1 WHERE iso_code = 'ES';");
            try {
                const id = newCheckoutId();
                const args = { id, lines: [{ id: '12', quantity: 1 }] };
                const attempt = await createAttempt(request, args);
                // 9.00 + 21 % (ES, no postcode).
                expect(attempt.total).toBe(1089);
                expect(addressOfCart(attempt.idCart)).toBe(`${es}/0/`);
                expect((await callback(request, succeeded(attempt.paymentId))).status()).toBe(200);

                const placed = orderOfCart(attempt.idCart);
                expect(placed).toMatchObject({ state: 2, total: 1089 });
                expect(isPaid(placed.idOrder)).toBe(true);
            } finally {
                mysql(
                    `UPDATE ps_country SET contains_states = ${Number(states)} WHERE iso_code = 'ES';`
                );
            }
        });

        test("in the shop's country, the shop's state and postcode", async ({ request }) => {
            // Bug caught: the quote is taxed at the shop's state (core
            // Address::initialize), the order address has none, and the order
            // answers total_changed.
            const us = mysql("SELECT id_country FROM ps_country WHERE iso_code = 'US';");
            const ny = mysql(
                `SELECT id_state FROM ps_state WHERE iso_code = 'NY' AND id_country = ${us};`
            );
            setShopConfig(1, 'PS_COUNTRY_DEFAULT', us);
            setShopConfig(1, 'PS_SHOP_COUNTRY_ID', us);
            setShopConfig(1, 'PS_SHOP_STATE_ID', ny);
            setShopConfig(1, 'PS_SHOP_CODE', '10001');
            const id = newCheckoutId();
            const { quote, order } = await quoteAndOrder(request, {
                id,
                lines: [{ id: '12', quantity: 1 }],
            });
            // 9.00 + 8 % (NY).
            expect(quote.totals.total).toBe(972);
            // The reservation stores the create amount before MONEI answers (Bizum
            // refuses a US buyer).
            expect(order.body.error, JSON.stringify(order.body)).not.toBe('total_changed');
            expect(attemptRows(id)).toMatch(/^1\t972\tEUR\t/);
            expect(addressOfCart(checkoutRow(id).idCart)).toBe(`${us}/${ny}/10001`);
        });
    });

    test.describe('agent callbacks (Task 7)', () => {
        test('a signed SUCCEEDED pays the order at the quoted total: cart rules, Canarias tax (test 13)', async ({
            request,
        }) => {
            // Bug caught: the callback prices the cart under the request's Context, not
            // the checkout's guest and address, so a paid agent order is made failed.
            const rules = createCartRules([TEN_PERCENT, FREE_SHIPPING]);
            try {
                const id = newCheckoutId();
                const args = {
                    id,
                    lines: [{ id: '6', quantity: 2 }],
                    address: CANARIAS,
                    selected: CARRIER,
                };
                const attempt = await createAttempt(request, args);
                // 23.80 less 10 % = 21.42, + 7 % = 22.92; shipping free.
                expect(attempt.total).toBe(2292);
                expect((await callback(request, succeeded(attempt.paymentId))).status()).toBe(200);

                const placed = orderOfCart(attempt.idCart);
                expect(placed).toMatchObject({ state: 2, total: 2292 });
                expect(isPaid(placed.idOrder)).toBe(true);
                const replay = await orderCall(request, args, 1, attempt.total);
                expect(replay.body).toMatchObject({
                    paymentId: attempt.paymentId,
                    orderPaid: true,
                });
                expect(replay.body.orderUrl).toContain('guest-tracking');
            } finally {
                dropCartRules(rules);
            }
        });

        test('guest checkout off: the checkout still gets a guest and its order is paid', async ({
            request,
        }) => {
            // Bug caught: Customer::add() refuses a guest while guest checkout is off,
            // the checkout is stored with customer 0, and its paid order is never made.
            const rows = snapshotConfig(['PS_GUEST_CHECKOUT_ENABLED']);
            setEverywhere('PS_GUEST_CHECKOUT_ENABLED', '0');
            try {
                const id = newCheckoutId();
                const args = {
                    id,
                    lines: [{ id: '6', quantity: 1 }],
                    address: MADRID,
                    selected: CARRIER,
                };
                const attempt = await createAttempt(request, args);
                expect(
                    mysql(
                        `SELECT c.is_guest FROM ps_monei2_agent_checkout ac JOIN ps_customer c ON c.id_customer = ac.id_customer WHERE ac.checkout_id = '${id}';`
                    )
                ).toBe('1');
                expect((await callback(request, succeeded(attempt.paymentId))).status()).toBe(200);

                const placed = orderOfCart(attempt.idCart);
                expect(placed).toMatchObject({ state: 2, total: attempt.total });
                expect(isPaid(placed.idOrder)).toBe(true);
            } finally {
                restoreConfig(['PS_GUEST_CHECKOUT_ENABLED'], rows);
            }
        });

        test('an order after the address moves from Madrid to Canarias is taxed at Canarias', async ({
            request,
        }) => {
            // Bug caught: the order cart keeps the address core cached earlier in the
            // request (Address::initialize_<id>), so an order call after the agent moved
            // the address charges, or refuses, at the previous address's tax.
            const id = newCheckoutId();
            const at = (address) => ({ id, address, selected: CARRIER });
            const quoteOf = async (address) => {
                const quote = await answer(await post(request, 'quote', quoteBody(at(address))));
                expect(quote.status).toBe(200);
                expectQuoteShape(quote.body);

                return quote.body;
            };
            const deliveryPostcode = () =>
                mysql(
                    `SELECT a.postcode FROM ps_cart c JOIN ps_address a ON a.id_address = c.id_address_delivery WHERE c.id_cart = ${checkoutRow(id).idCart};`
                );

            const madrid = await quoteOf(MADRID);
            const canarias = await quoteOf(CANARIAS);
            // One unit of product 6, 11.90 net: 21 % is 2.50, 7 % is 0.83.
            expect([madrid.lines[0].amountTax, canarias.lines[0].amountTax]).toEqual([250, 83]);
            // An order call at Madrid that the total check refuses: the order cart now
            // holds the Madrid address, as it would after a real Madrid attempt.
            const refused = await orderCall(request, at(MADRID), 1, madrid.totals.total + 1);
            expect(refused.body).toEqual({ error: 'total_changed' });
            expect(deliveryPostcode()).toBe('28013');

            const order = await orderCall(request, at(CANARIAS), 1, canarias.totals.total);
            expect(order.body.paymentId, JSON.stringify(order.body)).toBeTruthy();
            expect(deliveryPostcode()).toBe('35001');
            expect(moneiPayment(order.body.paymentId).amount).toBe(canarias.totals.total);
            expect((await callback(request, succeeded(order.body.paymentId))).status()).toBe(200);

            const placed = orderOfCart(checkoutRow(id).idCart);
            expect(placed).toMatchObject({ state: 2, total: canarias.totals.total });
            expect(
                Number(
                    mysql(
                        `SELECT CAST(ROUND((total_paid_tax_incl - total_paid_tax_excl) * 100) AS SIGNED) FROM ps_orders WHERE id_order = ${placed.idOrder};`
                    )
                )
            ).toBe(canarias.totals.tax);
        });

        test('a Spanish order with no DNI is placed, with one note for staff', async ({
            request,
        }) => {
            // Bug caught: the order of a DNI country carries no hint that the ID number
            // is missing, or every retried callback adds the note again.
            const id = newCheckoutId();
            const args = { id, address: MADRID, selected: CARRIER };
            const attempt = await createAttempt(request, args);
            for (let i = 0; i < 2; i++) {
                expect((await callback(request, succeeded(attempt.paymentId))).status()).toBe(200);
            }

            const placed = orderOfCart(attempt.idCart);
            expect(placed.state).toBe(2);
            expect(count(placed.note, 'The AI agent sent no ID number (DNI/NIF)')).toBe(1);
            expect(
                mysql(
                    `SELECT CONCAT(c.iso_code, '|', IFNULL(a.dni, '')) FROM ps_orders o JOIN ps_address a ON a.id_address = o.id_address_delivery JOIN ps_country c ON c.id_country = a.id_country WHERE o.id_order = ${placed.idOrder};`
                )
            ).toBe('ES|');
        });

        test('a Spanish billing address with no DNI is the invoice address, with a note', async ({
            request,
        }) => {
            // Bug caught: a billing address of a DNI country is refused, so the invoice
            // carries the French delivery address; or staff get no hint the NIF is missing.
            const args = { id: newCheckoutId(), address: PARIS, selected: CARRIER };
            const quote = await answer(await post(request, 'quote', quoteBody(args)));
            expect(quote.status).toBe(200);
            const order = await answer(
                await post(request, 'order', {
                    ...orderBody({ ...args, expectedTotal: quote.body.totals.total }),
                    billingAddress: MADRID,
                })
            );
            expect(order.body.paymentId, JSON.stringify(order.body)).toBeTruthy();
            const idCart = checkoutRow(args.id).idCart;
            expect((await callback(request, succeeded(order.body.paymentId))).status()).toBe(200);

            const placed = orderOfCart(idCart);
            expect(placed.state).toBe(2);
            expect(count(placed.note, 'sent no ID number (DNI/NIF) for the invoice address.')).toBe(
                1
            );
            expect(
                mysql(
                    `SELECT CONCAT(d.postcode, '|', i.postcode, '|', IFNULL(i.dni, '')) FROM ps_orders o JOIN ps_address d ON d.id_address = o.id_address_delivery JOIN ps_address i ON i.id_address = o.id_address_invoice WHERE o.id_order = ${placed.idOrder};`
                )
            ).toBe('75001|28013|');
        });

        test('the buyer phone fills the addresses that have none', async ({ request }) => {
            // Bug caught: an agent sends the phone only in buyer.phone, and the order
            // and the payment get no contact number. Only orderBody's buyer has a phone.
            const paris = { ...PARIS };
            const madrid = { ...MADRID };
            delete paris.phone_number;
            delete madrid.phone_number;
            const args = { id: newCheckoutId(), address: paris, selected: CARRIER };
            const quote = await answer(await post(request, 'quote', quoteBody(args)));
            expect(quote.status).toBe(200);
            const order = await answer(
                await post(request, 'order', {
                    ...orderBody({ ...args, expectedTotal: quote.body.totals.total }),
                    billingAddress: madrid,
                })
            );
            expect(order.body.paymentId, JSON.stringify(order.body)).toBeTruthy();
            expect(
                mysql(
                    `SELECT CONCAT(d.phone, '|', i.phone) FROM ps_cart c JOIN ps_address d ON d.id_address = c.id_address_delivery JOIN ps_address i ON i.id_address = c.id_address_invoice WHERE c.id_cart = ${checkoutRow(args.id).idCart};`
                )
            ).toBe('+34600000000|+34600000000');

            // Bug caught: an invalid buyer phone makes the billing address fail to save,
            // so the invoice silently takes the delivery address.
            const invalid = { id: newCheckoutId(), address: paris, selected: CARRIER };
            const second = await answer(await post(request, 'quote', quoteBody(invalid)));
            await post(request, 'order', {
                ...orderBody({ ...invalid, expectedTotal: second.body.totals.total }),
                buyer: { email: 'agent.buyer@example.com', name: 'Ana García', phone: 'call me' },
                billingAddress: madrid,
            });
            expect(
                mysql(
                    `SELECT CONCAT(d.postcode, '|', i.postcode, '|', i.phone) FROM ps_cart c JOIN ps_address d ON d.id_address = c.id_address_delivery JOIN ps_address i ON i.id_address = c.id_address_invoice WHERE c.id_cart = ${checkoutRow(invalid.id).idCart};`
                )
            ).toBe('75001|28013|');
        });

        test('a test payment still pays its order after the shop switches to live', async ({
            request,
        }) => {
            // Bug caught: a payment in flight across a mode switch is refused, so a paid
            // checkout never gets its order.
            const args = { id: newCheckoutId(), address: MADRID, selected: CARRIER };
            const attempt = await createAttempt(request, args);
            try {
                setEverywhere('MONEI_PRODUCTION_MODE', '1');
                expect((await callback(request, succeeded(attempt.paymentId))).status()).toBe(200);
            } finally {
                setEverywhere('MONEI_PRODUCTION_MODE', null);
            }
            expect(orderOfCart(attempt.idCart)).toMatchObject({ state: 2, total: attempt.total });
        });

        test('the selected carrier removed, an equally priced one left: total_changed, no create', async ({
            request,
        }) => {
            // Bug caught: core silently picks the other carrier at the same total, and
            // the buyer pays for a delivery they did not choose.
            const carriers = snapshotRows('carrier', 'id_carrier IN (2, 4)');
            const delivery = snapshotRows('delivery', 'id_carrier = 4');
            const taxes = snapshotRows('carrier_tax_rules_group_shop', 'id_carrier = 4');
            try {
                mysql(
                    `UPDATE ps_carrier SET active = 1 WHERE id_carrier = 4; UPDATE ps_delivery SET price = 5 WHERE id_carrier = 4;` +
                        ` UPDATE ps_carrier_tax_rules_group_shop SET id_tax_rules_group = ${taxGroup} WHERE id_carrier = 4;`
                );
                const args = { id: newCheckoutId(), address: MADRID, selected: CARRIER };
                const quote = await answer(await post(request, 'quote', quoteBody(args)));
                const amounts = Object.fromEntries(
                    quote.body.shippingOptions.map((o) => [o.id, o.amount])
                );
                expect(amounts).toMatchObject({ 2: 700, 4: 700 });

                mysql('UPDATE ps_carrier SET active = 0 WHERE id_carrier = 2;');
                const order = await post(
                    request,
                    'order',
                    orderBody({ ...args, expectedTotal: quote.body.totals.total })
                );
                expect(await order.text()).toBe('{"error":"total_changed"}');
                expect(attemptRows(args.id)).toBe('');
            } finally {
                restoreRows('carrier', 'id_carrier IN (2, 4)', carriers);
                restoreRows('delivery', 'id_carrier = 4', delivery);
                restoreRows('carrier_tax_rules_group_shop', 'id_carrier = 4', taxes);
            }
        });

        test.describe.serial('a repriced order (tests 16, 25, 22)', () => {
            const args = { id: newCheckoutId(), address: MADRID, selected: CARRIER };
            let rules;
            let attempt;

            test.afterAll(() => {
                if (rules) {
                    dropCartRules(rules);
                }
            });

            test('the checkout lock held elsewhere: the callback answers 503 and changes nothing', async ({
                request,
            }) => {
                // Bug caught: an agent callback settles outside its checkout lock, so a
                // late failure reads the order as unpaid while another success pays it.
                rules = createCartRules([TEN_PERCENT]);
                attempt = await createAttempt(request, args);
                // 11.90 less 10 % = 10.71, + 21 % = 12.96; shipping 7.00 + 21 % = 8.47.
                expect(attempt.total).toBe(2143);
                const before = attemptRows(args.id);

                const release = await holdLock(lockName(args.id));
                try {
                    expect((await callback(request, succeeded(attempt.paymentId))).status()).toBe(
                        503
                    );
                } finally {
                    release();
                }
                expect(orderOfCart(attempt.idCart)).toBeNull();
                expect(attemptRows(args.id)).toBe(before);
            });

            test('the payment lock held elsewhere: the callback answers 503 and makes no order', async ({
                request,
            }) => {
                // Bug caught: the buyer's return holds the payment lock while it refuses
                // the agent payment, the callback answers 200 without an order, and MONEI
                // never retries. The order is made by the later callbacks of this describe.
                const logLevel = snapshotConfig(['MONEI_LOG_LEVEL']);
                const lastLog = mysql('SELECT IFNULL(MAX(id_log), 0) FROM ps_log;');
                const release = await holdLock(`monei_payment_${attempt.paymentId}_shop_1`);
                try {
                    setEverywhere('MONEI_LOG_LEVEL', '2');
                    const response = await callback(request, succeeded(attempt.paymentId), {
                        timeout: 60000,
                    });
                    // OrderService waits 30 s for the payment lock, as long as the dev
                    // stack's nginx waits for PHP, so nginx may answer 504 first.
                    expect([503, 504]).toContain(response.status());
                    // PHP goes on after a 504: its answer is read from the log, before
                    // the lock goes, so the callback cannot take it late.
                    await expect
                        .poll(
                            () =>
                                mysql(
                                    `SELECT COUNT(*) FROM ps_log WHERE id_log > ${lastLog}` +
                                        ` AND message = '[MONEI] Webhook not processed [reason=lock, payment_id=${attempt.paymentId}]';`
                                ),
                            { timeout: 20000 }
                        )
                        .toBe('1');
                } finally {
                    release();
                    restoreConfig(['MONEI_LOG_LEVEL'], logLevel);
                }
                expect(orderOfCart(attempt.idCart)).toBeNull();
            });

            test('a SUCCEEDED that names no attempt of the checkout makes no order', async ({
                request,
            }) => {
                // Bug caught: a payment the checkout never reserved pays its cart.
                const payment = succeeded(attempt.paymentId);
                payment.metadata = { ...payment.metadata, attempt: 9 };
                expect((await callback(request, payment)).status()).toBe(200);
                expect(orderOfCart(attempt.idCart)).toBeNull();
            });

            test('a promotion that expires before the callback holds the order (test 16)', async ({
                request,
            }) => {
                // Bug caught: a repriced order appears paid, or ordinary checkout loses
                // its amount check.
                const [validCart, validTotal] = createOrdinaryCart();
                const [ordinaryCart, ordinaryTotal] = createOrdinaryCart();
                expect([validTotal, ordinaryTotal]).toEqual([2143, 2143]);

                // The withdrawal before the amount check keeps a rule that is still valid.
                const valid = madeUpPayment({ amount: validTotal, idCart: validCart });
                expect((await callback(request, valid)).status()).toBe(200);
                const paid = orderOfCart(validCart);
                expect([paid.state, paid.total, isPaid(paid.idOrder)]).toEqual([2, 2143, true]);

                mysql(
                    `UPDATE ps_cart_rule SET date_to = NOW() - INTERVAL 1 MINUTE WHERE id_cart_rule IN (${rules});`
                );
                expect((await callback(request, succeeded(attempt.paymentId))).status()).toBe(200);

                const held = orderOfCart(attempt.idCart);
                expect([held.state, isPaid(held.idOrder)]).toEqual([8, false]);
                expect(held.note).toContain(
                    `Payment ${attempt.paymentId} (2143 EUR) does not match`
                );
                const replay = await orderCall(request, args, 1, attempt.total);
                expect(replay.body).toMatchObject({
                    paymentId: attempt.paymentId,
                    orderPaid: false,
                });
                expect(await orderCall(request, args, 2, attempt.total)).toEqual({
                    status: 200,
                    body: { error: 'pending_processing', orderRef: attempt.orderRef },
                });

                // From PrestaShop 9.1, validateOrder withdraws the expired rule after its own
                // total check, so a payment at the old total would give a paid order.
                const ordinary = madeUpPayment({ amount: ordinaryTotal, idCart: ordinaryCart });
                expect((await callback(request, ordinary)).status()).toBe(200);
                const failed = orderOfCart(ordinaryCart);
                expect([failed.state, isPaid(failed.idOrder)]).toEqual([8, false]);
                expect(failed.note).toContain(`Payment ${ordinary.id} (2143 EUR) does not match`);
            });

            test('the merchant marks the held order paid: the replay answers orderPaid true (test 25)', async ({
                request,
            }) => {
                // Bug caught: false unpaid_order alarms after a manual payment.
                setOrderState(orderOfCart(attempt.idCart).idOrder, 'PS_OS_PAYMENT');
                const replay = await orderCall(request, args, 1, attempt.total);
                expect(replay.body).toMatchObject({
                    paymentId: attempt.paymentId,
                    orderPaid: true,
                });
            });

            test('the paid order cancelled by the merchant: a new attempt answers already_paid (test 22)', async ({
                request,
            }) => {
                // Bug caught: a new payment starts on an order the buyer already paid.
                setOrderState(orderOfCart(attempt.idCart).idOrder, 'PS_OS_CANCELED');
                expect(await orderCall(request, args, 2, attempt.total)).toEqual({
                    status: 200,
                    body: { error: 'already_paid', orderRef: attempt.orderRef },
                });
            });
        });

        test.describe.serial('an earlier attempt that succeeds (tests 24, 22)', () => {
            const args = { id: newCheckoutId(), address: MADRID, selected: CARRIER };
            let second;
            let early;

            test('a mismatched earlier success is held with no order, and holds the checkout (test 24)', async ({
                request,
            }) => {
                // Bug caught: the shop ships goods the buyer did not pay for, or a third
                // payment starts while a held one holds the buyer's money.
                const bind = await orderCall(request, args, 1, 1);
                expect(bind.body).toEqual({ error: 'total_changed' });
                const { idCart, orderRef } = checkoutRow(args.id);
                seedAttempt(args.id, 1, {
                    amount: 1234,
                    linesHash: '0'.repeat(64),
                    state: 'finished',
                    startedAt: now() - 60,
                    result: CREATE_FAILED,
                });
                second = await createAttempt(request, { ...args, attempt: 2 });

                early = madeUpPayment({
                    amount: 1234,
                    idCart,
                    orderId: orderRef,
                    metadata: { agentCheckoutId: args.id, attempt: 1 },
                });
                for (let i = 0; i < 2; i++) {
                    expect((await callback(request, early)).status()).toBe(200);
                }
                expect(orderOfCart(idCart)).toBeNull();
                expect(
                    mysql(
                        `SELECT IFNULL(id_order, 0), status FROM ps_monei2_payment WHERE id_payment = '${early.id}';`
                    )
                ).toBe('0\tSUCCEEDED');
                expect(attemptResult(args.id, 1)).toMatchObject({
                    paymentId: early.id,
                    held: true,
                });
                // Bug caught: the payout of the held payment answers 400 (the status column
                // refuses PAID_OUT), so MONEI retries it until it gives up.
                expect((await callback(request, { ...early, status: 'PAID_OUT' })).status()).toBe(
                    200
                );
                expect(orderOfCart(idCart)).toBeNull();
                expect(
                    mysql(
                        `SELECT CONCAT(IFNULL(id_order, 0), ' ', status) FROM ps_monei2_payment WHERE id_payment = '${early.id}';`
                    )
                ).toBe('0 PAID_OUT');
                expect(
                    mysql(
                        `SELECT COUNT(*) FROM ps_log WHERE message LIKE '%Agent payment held%payment_id=${early.id}%';`
                    )
                ).toBe('1');
                const replay = await post(
                    request,
                    'order',
                    orderBody({ ...args, expectedTotal: 1 })
                );
                expect(await replay.text()).toBe(
                    `{"paymentId":"${early.id}","amount":1234,"currency":"EUR","orderRef":"${orderRef}","orderPaid":false}`
                );

                // The hold is sticky: attempt 2's own success does not pay either.
                for (let i = 0; i < 2; i++) {
                    expect((await callback(request, succeeded(second.paymentId))).status()).toBe(
                        200
                    );
                }
                const held = orderOfCart(idCart);
                expect([held.state, isPaid(held.idOrder)]).toEqual([8, false]);
                expect(
                    count(
                        held.note,
                        `Payment ${second.paymentId} succeeded while this agent checkout is held for review`
                    )
                ).toBe(1);
                expect(await orderCall(request, args, 3, second.total)).toEqual({
                    status: 200,
                    body: { error: 'pending_processing', orderRef },
                });
            });

            test('the held order cancelled: a new attempt gets order_cancelled, a late success a refund note (test 22)', async ({
                request,
            }) => {
                // Bug caught: a new payment on an order the merchant cancelled, or a late
                // payment reopens it, or the buyer's money is kept with no note.
                const { idCart } = checkoutRow(args.id);
                const held = orderOfCart(idCart);
                setOrderState(held.idOrder, 'PS_OS_CANCELED');
                // A refund cannot run on the test stack: the attempts are set to refused creates.
                mysql(
                    `UPDATE ps_monei2_agent_attempt SET result = '${CREATE_FAILED}' WHERE checkout_id = '${args.id}';`
                );
                const next = await post(
                    request,
                    'order',
                    orderBody({ ...args, attempt: 3, expectedTotal: second.total })
                );
                expect(await next.text()).toBe(
                    '{"error":"create_failed","code":"order_cancelled","statusCode":"order_cancelled"}'
                );

                const payments = () =>
                    mysql(
                        `SELECT id_order_payment, transaction_id, amount FROM ps_order_payment WHERE order_reference = '${held.reference}' ORDER BY 1;`
                    );
                const before = payments();
                mysql(
                    `UPDATE ps_monei2_agent_attempt SET amount = ${held.total} WHERE checkout_id = '${args.id}' AND attempt = 1;`
                );
                const late = madeUpPayment({
                    amount: held.total,
                    idCart,
                    orderId: early.orderId,
                    metadata: { agentCheckoutId: args.id, attempt: 1 },
                });
                for (let i = 0; i < 2; i++) {
                    expect((await callback(request, late)).status()).toBe(200);
                }
                const after = orderOfCart(idCart);
                expect(after.state).toBe(6);
                expect(
                    count(after.note, `Payment ${late.id} succeeded after this order was cancelled`)
                ).toBe(1);
                expect(payments()).toBe(before);
            });
        });

        test('an earlier success pays only when amount, lines and carrier match (test 24)', async ({
            request,
        }) => {
            // Bug caught: a fingerprint that never matches holds every earlier success, or
            // one that ignores the carrier pays an order for a delivery the buyer did not
            // choose.
            const hashOf = (carrier, name) =>
                psEval(
                    `Module::getInstanceByName('monei'); echo PsMonei\\Service\\Agent\\AgentOrder::linesHash([['id' => '6-0', 'quantity' => 1]], '${carrier}', '${name}');`
                );
            for (const [hash, isPaidExpected] of [
                [hashOf(CARRIER, 'My carrier'), true],
                [hashOf('1', 'Click and collect'), false],
            ]) {
                const args = { id: newCheckoutId(), address: MADRID, selected: CARRIER };
                const second = await createAttempt(request, { ...args, attempt: 2 });
                if (isPaidExpected) {
                    expect(
                        mysql(
                            `SELECT lines_hash FROM ps_monei2_agent_attempt WHERE checkout_id = '${args.id}' AND attempt = 2;`
                        )
                    ).toBe(hash);
                }
                // Closed by time, so attempt 2 could start.
                seedAttempt(args.id, 1, {
                    amount: second.total,
                    linesHash: hash,
                    state: 'unknown',
                    startedAt: now() - 601,
                    result: null,
                });
                const early = madeUpPayment({
                    amount: second.total,
                    idCart: second.idCart,
                    orderId: second.orderRef,
                    metadata: { agentCheckoutId: args.id, attempt: 1 },
                });
                expect((await callback(request, early)).status()).toBe(200);

                const replay = await orderCall(request, args, 1, second.total);
                expect(replay.body).toMatchObject({
                    paymentId: early.id,
                    orderPaid: isPaidExpected,
                });
                const placed = orderOfCart(second.idCart);
                if (isPaidExpected) {
                    expect([placed.state, isPaid(placed.idOrder)]).toEqual([2, true]);
                } else {
                    expect(placed).toBeNull();
                    expect(attemptResult(args.id, 1)).toMatchObject({ held: true });
                }
            }
        });

        test.describe.serial('a paid order of ordinary checkout', () => {
            let idCart;
            let order;
            let paying;

            const paymentRows = (paymentId) =>
                mysql(`SELECT COUNT(*) FROM ps_monei2_payment WHERE id_payment = '${paymentId}';`);
            const transactionIds = () =>
                mysql(
                    `SELECT GROUP_CONCAT(transaction_id) FROM ps_order_payment WHERE order_reference = '${order.reference}';`
                );

            test.beforeAll(async ({ request }) => {
                let total;
                [idCart, total] = createOrdinaryCart();
                paying = madeUpPayment({ amount: total, idCart });
                expect((await callback(request, paying)).status()).toBe(200);
                order = orderOfCart(idCart);
                expect([order.state, isPaid(order.idOrder)]).toEqual([2, true]);
            });

            test('a late FAILED or CANCELED of another payment changes nothing', async ({
                request,
            }) => {
                // Bug caught: the failed payment is linked to the paid order, so a back
                // office refund targets it instead of the payment that paid.
                for (const status of ['FAILED', 'CANCELED']) {
                    const late = madeUpPayment({ status, amount: order.total, idCart });
                    expect((await callback(request, late)).status()).toBe(200);
                    expect(paymentRows(late.id)).toBe('0');
                }
                expect(orderOfCart(idCart)).toEqual(order);
                expect(transactionIds()).toBe(paying.id);
            });

            test('a second SUCCEEDED gets one refund note, also when MONEI retries it', async ({
                request,
            }) => {
                // Bug caught: a duplicate charge goes unnoticed, or every retry adds a note.
                const duplicate = madeUpPayment({ amount: order.total, idCart });
                for (let i = 0; i < 2; i++) {
                    expect((await callback(request, duplicate)).status()).toBe(200);
                }
                const after = orderOfCart(idCart);
                expect(after.state).toBe(2);
                expect(
                    count(
                        after.note,
                        `Payment ${duplicate.id} succeeded on this order, which another payment already paid.`
                    )
                ).toBe(1);
                expect(paymentRows(duplicate.id)).toBe('0');
                expect(transactionIds()).toBe(paying.id);
            });

            test('the paying payment again, with its marker lost, adds no note', async ({
                request,
            }) => {
                // Bug caught: the order's own payment is reported as a duplicate charge.
                const before = orderOfCart(idCart);
                mysql(
                    `DELETE FROM ps_monei2_order_payment WHERE id_order = ${order.idOrder} AND id_payment = '${paying.id}';`
                );
                expect((await callback(request, paying)).status()).toBe(200);
                expect(orderOfCart(idCart)).toEqual(before);
                expect(
                    mysql(
                        `SELECT COUNT(*) FROM ps_monei2_order_payment WHERE id_order = ${order.idOrder} AND id_payment = '${paying.id}';`
                    )
                ).toBe('1');
            });

            test('the payout of the paying payment, with its marker lost, keeps the order paid', async ({
                request,
            }) => {
                // Bug caught: the status column refuses PAID_OUT, so the callback answers
                // 400 and MONEI retries it until it gives up.
                const before = orderOfCart(idCart);
                mysql(
                    `DELETE FROM ps_monei2_order_payment WHERE id_order = ${order.idOrder} AND id_payment = '${paying.id}';`
                );
                try {
                    expect(
                        (await callback(request, { ...paying, status: 'PAID_OUT' })).status()
                    ).toBe(200);
                    expect(orderOfCart(idCart)).toEqual(before);
                    expect(
                        mysql(
                            `SELECT status FROM ps_monei2_payment WHERE id_payment = '${paying.id}';`
                        )
                    ).toBe('PAID_OUT');
                    expect(transactionIds()).toBe(paying.id);
                } finally {
                    mysql(
                        `UPDATE ps_monei2_payment SET status = 'SUCCEEDED' WHERE id_payment = '${paying.id}';`
                    );
                }
            });

            test('with no transaction id, the first succeeded payment row is the order payment', async ({
                request,
            }) => {
                // Bug caught: with two payment rows on the order, the fallback reads any of
                // them, so the order's own payment is reported as a duplicate charge. Also
                // when the paying payment has been paid out since.
                const before = orderOfCart(idCart);
                // Sorts before any real id, and is saved later than the paying payment.
                const later = '0'.repeat(40);
                mysql(
                    `INSERT INTO ps_monei2_payment (id_payment, id_cart, id_order, amount, currency, status, date_add, date_upd)` +
                        ` VALUES ('${later}', ${idCart}, ${order.idOrder}, ${order.total}, 'EUR', 'SUCCEEDED', NOW() + INTERVAL 1 HOUR, NOW());` +
                        ` UPDATE ps_order_payment SET transaction_id = '' WHERE order_reference = '${order.reference}';`
                );
                try {
                    for (const stored of ['SUCCEEDED', 'PAID_OUT']) {
                        mysql(
                            `UPDATE ps_monei2_payment SET status = '${stored}' WHERE id_payment = '${paying.id}';` +
                                ` DELETE FROM ps_monei2_order_payment WHERE id_order = ${order.idOrder} AND id_payment = '${paying.id}';`
                        );
                        expect((await callback(request, paying)).status(), stored).toBe(200);
                        expect(orderOfCart(idCart), stored).toEqual(before);
                    }
                } finally {
                    mysql(
                        `DELETE FROM ps_monei2_payment WHERE id_payment = '${later}';` +
                            ` UPDATE ps_monei2_payment SET status = 'SUCCEEDED' WHERE id_payment = '${paying.id}';` +
                            ` UPDATE ps_order_payment SET transaction_id = '${paying.id}' WHERE order_reference = '${order.reference}';`
                    );
                }
            });

            test('the paying payment again after a crash cleared its links: the refund finds it again', async ({
                request,
            }) => {
                // Bug caught: a crash between setCurrentState and the transaction id write
                // makes the paying payment's retry look like a duplicate charge.
                const before = orderOfCart(idCart);
                mysql(
                    `DELETE FROM ps_monei2_order_payment WHERE id_order = ${order.idOrder};` +
                        ` UPDATE ps_monei2_payment SET id_order = 0 WHERE id_payment = '${paying.id}';` +
                        ` UPDATE ps_order_payment SET transaction_id = '' WHERE order_reference = '${order.reference}';`
                );
                expect((await callback(request, paying)).status()).toBe(200);
                expect(orderOfCart(idCart)).toEqual(before);
                expect(
                    mysql(
                        `SELECT id_order FROM ps_monei2_payment WHERE id_payment = '${paying.id}';`
                    )
                ).toBe(String(order.idOrder));
            });

            test('a SUCCEEDED for a cart another module paid is refused with no note', async ({
                request,
            }) => {
                // Bug caught: the guard notes or marks an order MONEI did not take.
                const before = orderOfCart(idCart);
                mysql(
                    `UPDATE ps_orders SET module = 'ps_wirepayment' WHERE id_order = ${order.idOrder};`
                );
                try {
                    const other = madeUpPayment({ amount: order.total, idCart });
                    expect((await callback(request, other)).status()).toBe(400);
                    expect(orderOfCart(idCart)).toEqual(before);
                    expect(
                        mysql(
                            `SELECT COUNT(*) FROM ps_monei2_order_payment WHERE id_payment = '${other.id}';`
                        )
                    ).toBe('0');
                } finally {
                    mysql(
                        `UPDATE ps_orders SET module = 'monei' WHERE id_order = ${order.idOrder};`
                    );
                }
            });

            test('a payout whose SUCCEEDED callback was lost pays a new order', async ({
                request,
            }) => {
                // Bug caught: the payout makes an order in the failed state, and the row
                // save then answers 400, so staff see a paid-out payment as failed.
                const [payoutCart, total] = createOrdinaryCart();
                const payout = {
                    ...madeUpPayment({ amount: total, idCart: payoutCart }),
                    status: 'PAID_OUT',
                };
                expect((await callback(request, payout)).status()).toBe(200);
                const paid = orderOfCart(payoutCart);
                expect([paid.state, isPaid(paid.idOrder)]).toEqual([2, true]);
                expect(
                    mysql(
                        `SELECT CONCAT(id_order, ' ', status) FROM ps_monei2_payment WHERE id_payment = '${payout.id}';`
                    )
                ).toBe(`${paid.idOrder} PAID_OUT`);
            });
        });

        test('the return of a second SUCCEEDED for a paid cart lands on the order confirmation', async ({
            page,
            request,
        }) => {
            // Bug caught: a buyer who paid twice lands on the checkout error page, or the
            // second charge gets no note. The confirmation GET fetches the payment from
            // MONEI, so this row pays a card checkout of its own.
            const email = await goToPaymentStep(page);
            try {
                await selectPaymentOption(page, /credit card/i);
                await expectCardFieldsReady(page);
                await fillCard(page, CARDS.direct);
                await placeOrder(page);
                await completeThreeDs(page);
                await expectOrderConfirmation(page);
                const [idOrder, reference, paymentId] = mysql(
                    `SELECT o.id_order, o.reference, op.transaction_id FROM ps_orders o JOIN ps_customer c ON c.id_customer = o.id_customer` +
                        ` JOIN ps_order_payment op ON op.order_reference = o.reference WHERE c.email = '${email}';`
                ).split('\t');
                expect(paymentId).toMatch(/^[0-9a-f]{40}$/);

                // The order records another payment, so this one is a second charge.
                mysql(
                    `UPDATE ps_order_payment SET transaction_id = '${crypto.randomBytes(20).toString('hex')}' WHERE order_reference = '${reference}';` +
                        ` DELETE FROM ps_monei2_order_payment WHERE id_order = ${idOrder};`
                );
                const response = await request.get(
                    `/index.php?fc=module&module=monei&controller=confirmation&id=${paymentId}`,
                    { maxRedirects: 0 }
                );
                expect(response.status()).toBe(302);
                expect(response.headers().location).toMatch(
                    /order-confirmation|controller=order-confirmation/
                );
                expect(response.headers().location).toContain(`id_order=${idOrder}`);
                const order = mysql(
                    `SELECT CONCAT(current_state, '|', IFNULL(note, '')) FROM ps_orders WHERE id_order = ${idOrder};`
                );
                expect(order).toContain(
                    `Payment ${paymentId} succeeded on this order, which another payment already paid.`
                );
                expect(order.split('|')[0]).toBe('2');
            } finally {
                dropCustomers(
                    mysql(
                        `SELECT GROUP_CONCAT(id_customer) FROM ps_customer WHERE email = '${email}';`
                    )
                );
            }
        });

        test("the buyer's return with an agent payment settles nothing and shows guest tracking", async ({
            request,
        }) => {
            // Bug caught: the public confirmation page pays an agent order outside its
            // callback checks (a held payment pays, a repriced cart pays the old
            // total), or shows the agent guest's order page to whoever has the payment
            // id. The page fetches the payment from MONEI, where this spec's Bizum
            // payments stay PENDING, so the row takes a succeeded agent payment of the
            // scripted agent e2e.
            const candidates = mysql(
                `SELECT CONCAT(o.id_order, ',', o.id_cart, ',', op.id_payment) FROM ps_monei2_order_payment op` +
                    ` JOIN ps_orders o ON o.id_order = op.id_order JOIN ps_monei2_agent_checkout c ON c.id_cart = o.id_cart` +
                    ` WHERE c.checkout_id NOT LIKE '${ID_PREFIX}%' ORDER BY o.id_order DESC LIMIT 5;`
            )
                .split('\n')
                .filter(Boolean);
            const row = candidates.find(
                (candidate) => moneiPayment(candidate.split(',')[2]).status === 'SUCCEEDED'
            );
            test.skip(!row, 'environmental: no succeeded agent payment of the scripted agent e2e');
            const [idOrder, idCart, paymentId] = row.split(',');
            const confirmation = () =>
                request.get(
                    `/index.php?fc=module&module=monei&controller=confirmation&id=${paymentId}`,
                    {
                        maxRedirects: 0,
                    }
                );
            const expectGuestTracking = (response) => {
                expect(response.status()).toBe(302);
                expect(response.headers().location).toMatch(/guest-tracking/);
                expect(response.headers().location).not.toMatch(/order-confirmation/);
            };

            // The order is made: the guest's order page is never shown.
            expectGuestTracking(await confirmation());

            // No order yet, as for a held payment: the return makes none.
            const tables = [
                ['monei2_order_payment', `id_payment = '${paymentId}'`],
                ['monei2_payment', `id_payment = '${paymentId}'`],
                ['monei2_history', `id_payment = '${paymentId}'`],
            ];
            const snapshot = tables.map(([table, where]) => snapshotRows(table, where));
            mysql(
                `UPDATE ps_orders SET id_cart = 0 WHERE id_order = ${idOrder};` +
                    ` DELETE FROM ps_monei2_order_payment WHERE id_payment = '${paymentId}';`
            );
            try {
                expectGuestTracking(await confirmation());
                expect(mysql(`SELECT COUNT(*) FROM ps_orders WHERE id_cart = ${idCart};`)).toBe(
                    '0'
                );
                expect(
                    mysql(
                        `SELECT COUNT(*) FROM ps_monei2_order_payment WHERE id_payment = '${paymentId}';`
                    )
                ).toBe('0');
            } finally {
                const made = mysql(
                    `SELECT GROUP_CONCAT(id_order) FROM ps_orders WHERE id_cart = ${idCart};`
                );
                if (made && made !== 'NULL') {
                    dropOrders(made);
                }
                mysql(`UPDATE ps_orders SET id_cart = ${idCart} WHERE id_order = ${idOrder};`);
                tables.forEach(([table, where], i) => restoreRows(table, where, snapshot[i]));
            }
        });
    });
    test.describe.serial('product feed (test 20)', () => {
        test.beforeEach(() => clearFeedCache());
        test.afterAll(() => clearFeedCache());

        test('every feed URL answers the same gzip JSON Lines with the contract headers', async ({
            request,
        }) => {
            // Bug caught: a URL Business Hub refuses (plain NDJSON, compressed again,
            // a wrong length), a feed that differs by URL, or a public GET that writes
            // a cart, a customer or a guest for every crawler.
            const visitorRows = () =>
                mysql(
                    "SELECT CONCAT((SELECT COUNT(*) FROM ps_cart), '/', (SELECT COUNT(*) FROM ps_customer), '/', (SELECT COUNT(*) FROM ps_guest));"
                );
            const rowsBefore = visitorRows();
            try {
                for (const rewriting of ['1', '0']) {
                    setEverywhere('PS_REWRITING_SETTINGS', rewriting);
                    clearFeedCache();
                    for (const shopPath of ['', '/shop2']) {
                        const bodies = [];
                        for (const fallback of [false, true]) {
                            const path = feedPath(shopPath, { fallback });
                            const response = await request.get(unseen(path), {
                                maxRedirects: 0,
                                headers: { 'Accept-Encoding': 'gzip, br' },
                            });
                            const where = `${path}, friendly URLs ${rewriting}`;
                            expect(response.status(), where).toBe(200);
                            const headers = response.headers();
                            const body = await response.body();
                            expect(headers['content-type'], where).toBe('application/gzip');
                            expect(headers['content-encoding'], where).toBeUndefined();
                            expect(Number(headers['content-length']), where).toBe(body.length);
                            const rows = feedRows(body);
                            expect(rows.length, where).toBeGreaterThan(0);
                            rows.forEach((row) => expect(typeof row.item_id).toBe('string'));
                            bodies.push(JSON.stringify(rows));

                            const origin = originHeaders(path);
                            expect(origin.status, where).toBe(200);
                            expect(origin.headers['cache-control'], where).toBe(
                                'public, max-age=60'
                            );
                            expect(origin.headers['content-encoding'], where).toBeUndefined();
                            expect(origin.headers['set-cookie'], where).toBeUndefined();
                        }
                        expect(bodies[1], `${shopPath || 'shop 1'}: both URLs`).toBe(bodies[0]);
                    }
                }
                expect(visitorRows(), 'carts/customers/guests').toBe(rowsBefore);
            } finally {
                setEverywhere('PS_REWRITING_SETTINGS', '1');
            }
        });

        test('HEAD answers the GET headers with no body, POST is 405', async ({ request }) => {
            const get = await request.get(unseen(feedPath()), { maxRedirects: 0 });
            const head = await request.head(unseen(feedPath()), { maxRedirects: 0 });
            expect(head.status()).toBe(200);
            expect(head.headers()['content-type']).toBe('application/gzip');
            expect(head.headers()['content-length']).toBe(get.headers()['content-length']);
            expect((await head.body()).length).toBe(0);
            expect(originHeaders(feedPath(), 'HEAD').headers['cache-control']).toBe(
                'public, max-age=60'
            );

            const post = await request.post(unseen(feedPath()), { maxRedirects: 0 });
            expect(post.status()).toBe(405);
            expect(post.headers().allow).toBe('GET, HEAD');
            expect(post.headers()['cache-control']).toBe('no-store');
        });

        test('inactive, invisible, not orderable and image-less products are left out', async ({
            request,
        }) => {
            // Bug caught: the feed exposes unpublished products, or a row OpenAI refuses.
            const products = 'id_product IN (7, 8, 10, 15)';
            const tables = [
                ['product', products],
                ['product_shop', products],
                ['image', 'id_product = 10'],
                ['image_shop', 'id_product = 10'],
                ['image_lang', 'id_image IN (SELECT id_image FROM ps_image WHERE id_product = 10)'],
                [
                    'product_attribute_image',
                    'id_image IN (SELECT id_image FROM ps_image WHERE id_product = 10)',
                ],
            ];
            const snapshot = tables.map(([table, where]) => snapshotRows(table, where));
            try {
                const before = (await getFeed(request)).map((row) => row.item_id);
                expect(before).toEqual(expect.arrayContaining(['7', '8', '15', '10-25']));
                for (const table of ['ps_product', 'ps_product_shop']) {
                    mysql(
                        `UPDATE ${table} SET active = 0 WHERE id_product = 7; UPDATE ${table} SET visibility = 'none' WHERE id_product = 8;` +
                            ` UPDATE ${table} SET available_for_order = 0 WHERE id_product = 15;`
                    );
                }
                mysql(
                    'DELETE FROM ps_product_attribute_image WHERE id_image IN (SELECT id_image FROM ps_image WHERE id_product = 10);' +
                        ' DELETE FROM ps_image_lang WHERE id_image IN (SELECT id_image FROM ps_image WHERE id_product = 10);' +
                        ' DELETE FROM ps_image_shop WHERE id_product = 10; DELETE FROM ps_image WHERE id_product = 10;'
                );
                clearFeedCache();

                const ids = (await getFeed(request)).map((row) => row.item_id);
                expect(ids).toContain('6');
                expect(
                    ids.filter((id) => ['7', '8', '15'].includes(id) || id.startsWith('10-'))
                ).toEqual([]);
            } finally {
                tables.forEach(([table, where], i) => restoreRows(table, where, snapshot[i]));
            }
        });

        test('a product only the guest group may see is in the feed, as the quote sells it', async ({
            request,
        }) => {
            // Bug caught: the feed checks the visitor group, so it leaves out a product
            // the agent's guest can quote and order. Product 12 is in categories 2 and 9.
            const where = 'id_category IN (2, 9) AND id_group = 1';
            const visitor = snapshotRows('category_group', where);
            try {
                mysql(`DELETE FROM ps_category_group WHERE ${where};`);
                clearFeedCache();
                expect((await getFeed(request)).map((row) => row.item_id)).toContain('12');
                const { body } = await answer(
                    await post(
                        request,
                        'quote',
                        quoteBody({ id: newCheckoutId(), lines: [{ id: '12', quantity: 1 }] })
                    )
                );
                expect(body.messages).toEqual([]);
                expect(body.lines.map((l) => l.id)).toEqual(['12']);
            } finally {
                restoreRows('category_group', where, visitor);
                clearFeedCache();
            }
        });

        test('every item_id quotes, and its quote total is the feed price', async ({ request }) => {
            // Bug caught: the feed advertises ids the shop cannot quote, or a price
            // the buyer is not charged (Woo test_plain_permalink…).
            // ⚠️ Known gap: the quote folds a code-less cart rule into the total and the
            // feed's catalog price cannot, so the two are equal only without one.
            expect(
                mysql(
                    "SELECT COUNT(*) FROM ps_cart_rule WHERE active = 1 AND code = '' AND date_to > NOW();"
                ),
                'no code-less cart rule'
            ).toBe('0');
            const rows = await getFeed(request);
            expect(rows.map((row) => row.item_id)).toEqual(
                expect.arrayContaining(['6', '1-1', '12'])
            );
            for (const row of rows) {
                const quote = await answer(
                    await post(
                        request,
                        'quote',
                        quoteBody({
                            id: newCheckoutId(),
                            lines: [{ id: row.item_id, quantity: 1 }],
                        })
                    )
                );
                expect(quote.status, row.item_id).toBe(200);
                expect(
                    codes(quote.body).filter((code) => code !== 'no_shipping'),
                    row.item_id
                ).toEqual([]);
                expect(
                    quote.body.lines.map((line) => line.id),
                    row.item_id
                ).toEqual([row.item_id]);
                expect(quote.body.totals.total, row.item_id).toBe(
                    minorOf(row.sale_price || row.price)
                );
            }
        });

        test('a product on a specific-price sale has a sale_price under its price', async ({
            request,
        }) => {
            // Bug caught: a sale shows as the regular price.
            const regular = (await getFeed(request)).find((row) => row.item_id === '6');
            expect(regular.sale_price).toBeUndefined();
            const idSale = psEval(
                `$p = new SpecificPrice(); $p->id_product = 6; $p->id_product_attribute = 0; $p->id_shop = 0; $p->id_shop_group = 0; $p->id_currency = 0;` +
                    ` $p->id_country = 0; $p->id_group = 0; $p->id_customer = 0; $p->id_cart = 0; $p->price = -1; $p->from_quantity = 1;` +
                    ` $p->reduction = 0.25; $p->reduction_tax = 1; $p->reduction_type = 'percentage'; $p->from = '0000-00-00 00:00:00'; $p->to = '0000-00-00 00:00:00';` +
                    ` $p->add(); echo (int) $p->id;`
            );
            try {
                clearFeedCache();
                const sale = (await getFeed(request)).find((row) => row.item_id === '6');
                expect(sale.price).toBe(regular.price);
                expect(minorOf(sale.sale_price)).toBe(Math.round(minorOf(regular.price) * 0.75));
            } finally {
                mysql(`DELETE FROM ps_specific_price WHERE id_specific_price = ${Number(idSale)};`);
            }
        });

        test('an item with no stock is backorder, and in_stock while stock management is off', async ({
            request,
        }) => {
            // Bug caught: with stock management off, core sells every product, yet
            // its stale quantity of 0 advertises it as backorder.
            const stock = snapshotRows(
                'stock_available',
                'id_product = 6 AND id_product_attribute = 0'
            );
            const managed = snapshotConfig(['PS_STOCK_MANAGEMENT']);
            const availability = async () =>
                (await getFeed(request)).find((row) => row.item_id === '6').availability;
            try {
                mysql(
                    'UPDATE ps_stock_available SET quantity = 0, out_of_stock = 1 WHERE id_product = 6 AND id_product_attribute = 0;'
                );
                clearFeedCache();
                expect(await availability()).toBe('backorder');
                setEverywhere('PS_STOCK_MANAGEMENT', '0');
                clearFeedCache();
                expect(await availability()).toBe('in_stock');
            } finally {
                restoreConfig(['PS_STOCK_MANAGEMENT'], managed);
                restoreRows(
                    'stock_available',
                    'id_product = 6 AND id_product_attribute = 0',
                    stock
                );
                clearFeedCache();
            }
        });

        test('a price for the guest group is the feed price, as the quote charges it', async ({
            request,
        }) => {
            // Bug caught: the feed prices as the visitor's group, while the quote
            // prices as the checkout's guest, so the advertised price is not charged.
            const idPrice = psEval(
                `$p = new SpecificPrice(); $p->id_product = 7; $p->id_product_attribute = 0; $p->id_shop = 0; $p->id_shop_group = 0; $p->id_currency = 0;` +
                    ` $p->id_country = 0; $p->id_group = (int) Configuration::get('PS_GUEST_GROUP'); $p->id_customer = 0; $p->id_cart = 0; $p->price = -1; $p->from_quantity = 1;` +
                    ` $p->reduction = 0.3; $p->reduction_tax = 1; $p->reduction_type = 'percentage'; $p->from = '0000-00-00 00:00:00'; $p->to = '0000-00-00 00:00:00';` +
                    ` $p->add(); echo (int) $p->id;`
            );
            try {
                const row = (await getFeed(request)).find((r) => r.item_id === '7');
                const quote = await answer(
                    await post(
                        request,
                        'quote',
                        quoteBody({ id: newCheckoutId(), lines: [{ id: '7', quantity: 1 }] })
                    )
                );
                expect(row.sale_price).toBeDefined();
                expect(minorOf(row.sale_price)).toBe(quote.body.totals.total);
                expect(quote.body.totals.total).toBe(Math.round(minorOf(row.price) * 0.7));
            } finally {
                mysql(
                    `DELETE FROM ps_specific_price WHERE id_specific_price = ${Number(idPrice)};`
                );
            }
        });

        test('a cached feed is 404 after toggle off and after a switch to an unregistered mode', async ({
            request,
        }) => {
            // Bug caught: the feed stays live in a cache after agent sales are off.
            const expectGone = async (path) => {
                const response = await request.get(unseen(path), { maxRedirects: 0 });
                expect(response.status(), path).toBe(404);
                expect(response.headers()['cache-control'], path).toBe('no-store');
                expect(originHeaders(path).headers['cache-control'], path).toBe('no-store');
            };
            try {
                await getFeed(request);
                await getFeed(request, feedPath('/shop2'));
                feedFile(1);
                feedFile(2);

                setShopConfig(1, 'MONEI_AGENT_ENABLED', '0');
                await expectGone(feedPath());
                setShopConfig(1, 'MONEI_AGENT_ENABLED', '1');
                await getFeed(request);

                // Shop 2 has a test registration only.
                setShopConfig(2, 'MONEI_PRODUCTION_MODE', '1');
                await expectGone(feedPath('/shop2'));
                setShopConfig(2, 'MONEI_PRODUCTION_MODE', '0');
                setShopConfig(2, 'MONEI_AGENT_REGISTRATION_TEST', '');
                await expectGone(feedPath('/shop2'));
            } finally {
                setEverywhere('MONEI_PRODUCTION_MODE', null);
                seedRegistration();
            }
        });

        test('a stale copy is served while another request rebuilds, 503 when none is left', async ({
            request,
        }) => {
            // Bug caught: every request waits on a rebuild, or a copy older than 5
            // minutes is served (Woo test_feed_returns_the_stale_copy…).
            const first = await getFeed(request);
            const file = feedFile(1);
            ageFile(file, 120);
            const stale = mtime(file);
            const release = await holdLock('monei_agent_feed_1_test');
            try {
                expect(await getFeed(request)).toEqual(first);
                expect(mtime(file), 'no rebuild while the lock is held').toBe(stale);

                ageFile(file, 400);
                const response = await request.get(unseen(feedPath()), { maxRedirects: 0 });
                expect(response.status()).toBe(503);
                expect(response.headers()['retry-after']).toBe('1');
                expect(response.headers()['cache-control']).toBe('no-store');
            } finally {
                release();
            }
            await getFeed(request);
            expect(mtime(file)).toBeGreaterThan(now() - 30);
        });

        test('a shop whose currency the quote refuses serves no rows', async ({ request }) => {
            // Bug caught: rows priced in a currency every quote refuses (price_changed).
            const existing = mysql(
                "SELECT id_currency FROM ps_currency WHERE iso_code = 'JPY' AND deleted = 0;"
            );
            const idCurrency =
                existing ||
                psEval(
                    "$c = new Currency(); $c->iso_code = 'JPY'; $c->numeric_iso_code = '392'; $c->precision = 0; $c->conversion_rate = 1; $c->active = 1;" +
                        " foreach (Language::getIDs(false) as $l) { $c->name[$l] = 'JPY'; $c->symbol[$l] = 'JPY'; } $c->add(); echo (int) $c->id;"
                );
            try {
                setEverywhere('PS_CURRENCY_DEFAULT', idCurrency);
                expect(await getFeed(request)).toEqual([]);
            } finally {
                setEverywhere('PS_CURRENCY_DEFAULT', '1');
                if (!existing) {
                    mysql(
                        `DELETE FROM ps_currency_shop WHERE id_currency = ${idCurrency}; DELETE FROM ps_currency_lang WHERE id_currency = ${idCurrency};` +
                            ` DELETE FROM ps_currency WHERE id_currency = ${idCurrency};`
                    );
                }
            }
        });
    });
});
