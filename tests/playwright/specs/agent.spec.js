const crypto = require('crypto');
const { test, expect } = require('../utils/test');
const { mysql, psEval, setStock } = require('../utils/ps-cli');
const { moneiOrderIdFor, moneiPayment } = require('../utils/customers');

/**
 * The agent.quote and agent.order routes of shop contract v1.2, driven as MONEI
 * drives them: signed POSTs to the pinned routes, no browser session.
 *
 * Orders are Bizum creates with the MONEI test phone, so every success is a real
 * PENDING payment. Rows that need a terminal payment or a callback run in later
 * tasks.
 */

const SECRET = 'mksec_spec_agent';
const SHOP_IDS = {
    1: '00000000-0000-4000-8000-0000000000a1',
    2: '00000000-0000-4000-8000-0000000000a2',
};
const BIZUM_PHONE = '+34500000000';
// Every checkout this spec makes starts with it, so afterAll can find them.
const ID_PREFIX = 'ucs_e2e0';
const CARRIER = '2';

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

const newCheckoutId = () => ID_PREFIX + crypto.randomBytes(14).toString('hex');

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
            `foreach (${php64(rows)} as $r) { $r['date_add'] = $r['date_upd'] = date('Y-m-d H:i:s'); $db->insert('configuration', $r, true); }`
    );

const CONFIG = [
    'MONEI_AGENT_ENABLED',
    'MONEI_AGENT_REGISTRATION_TEST',
    'MONEI_AGENT_REGISTRATION_LIVE',
    'MONEI_ALLOW_BIZUM',
    'MONEI_PRODUCTION_MODE',
    'PS_CURRENCY_DEFAULT',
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

const setDni = (isNeeded) =>
    mysql(
        `UPDATE ps_country SET need_identification_number = ${isNeeded ? 1 : 0} WHERE iso_code = 'ES';`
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

/**
 * Remove every checkout this spec made, with its guest, carts and addresses.
 */
const dropCheckouts = () => {
    const where = `checkout_id LIKE '${ID_PREFIX}%' OR checkout_id LIKE 'ucs_aaaa%' OR checkout_id LIKE 'ucs_AAAA%'`;
    const customers = mysql(
        `SELECT GROUP_CONCAT(id_customer) FROM ps_monei2_agent_checkout WHERE ${where};`
    );
    if (customers && customers !== 'NULL') {
        const carts = mysql(
            `SELECT GROUP_CONCAT(id_cart) FROM ps_cart WHERE id_customer IN (${customers});`
        );
        if (carts && carts !== 'NULL') {
            mysql(
                `DELETE FROM ps_cart_product WHERE id_cart IN (${carts}); DELETE FROM ps_cart_cart_rule WHERE id_cart IN (${carts});` +
                    ` DELETE FROM ps_monei2_payment WHERE id_cart IN (${carts}); DELETE FROM ps_cart WHERE id_cart IN (${carts});`
            );
        }
        mysql(
            `DELETE FROM ps_address WHERE id_customer IN (${customers}); DELETE FROM ps_customer_group WHERE id_customer IN (${customers});` +
                ` DELETE FROM ps_customer WHERE id_customer IN (${customers}) AND email LIKE '%@agent.invalid';`
        );
    }
    mysql(
        `DELETE FROM ps_monei2_agent_attempt WHERE ${where}; DELETE FROM ps_monei2_agent_checkout WHERE ${where};`
    );
};

test.describe('agent seller: quote and order routes', () => {
    let configRows;
    let taxGroup;

    test.beforeAll(() => {
        configRows = snapshotConfig(CONFIG);
        seedRegistration();
        setEverywhere('MONEI_PRODUCTION_MODE', null);
        // Bizum is Spain only, and stock PrestaShop needs a DNI for a Spanish address.
        setDni(false);
        taxGroup = createTaxes();
        assignTaxes(taxGroup);
    });

    test.afterAll(() => {
        restoreConfig(CONFIG, configRows);
        setDni(true);
        assignTaxes(1);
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

    // The restricted-country page needs core geolocation, which runs only with a
    // MaxMind database in app/Resources/geoip. The dev stack has none.
    test.skip('a request from a restricted country answers JSON', () => {});

    test.describe('quote messages', () => {
        test('unsellable products are not_found and left out of lines', async ({ request }) => {
            // Bug caught: an agent buys what the shop does not sell, or a line is
            // sent with quantity 0.
            const flags = mysql(
                'SELECT id_product, active, visibility, available_for_order FROM ps_product_shop WHERE id_product IN (7, 8, 15);'
            );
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
                for (const row of flags.split('\n')) {
                    const [id, active, visibility, available] = row.split('\t');
                    const set = `active = ${active}, visibility = '${visibility}', available_for_order = ${available}`;
                    mysql(
                        `UPDATE ps_product SET ${set} WHERE id_product = ${id}; UPDATE ps_product_shop SET ${set} WHERE id_product = ${id};`
                    );
                }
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

        test('a Spanish address on a shop that needs a DNI is no_shipping', async ({ request }) => {
            // Decision: no agent supplies a DNI, and one is never invented.
            try {
                setDni(true);
                const { body } = await answer(
                    await post(
                        request,
                        'quote',
                        quoteBody({ id: newCheckoutId(), address: MADRID, selected: CARRIER })
                    )
                );
                expectQuoteShape(body);
                expect(codes(body)).toEqual(['no_shipping']);
            } finally {
                setDni(false);
            }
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
        const rules = psEval(
            `$ids = []; foreach ([['Agent spec 10%', 10, 0], ['Agent spec free shipping', 0, 1]] as [$name, $percent, $free]) {` +
                `$r = new CartRule(); foreach (Language::getIDs(false) as $l) { $r->name[$l] = $name; }` +
                `$r->date_from = date('Y-m-d H:i:s', time() - 3600); $r->date_to = date('Y-m-d H:i:s', time() + 86400);` +
                `$r->quantity = 100; $r->quantity_per_user = 100; $r->reduction_percent = $percent; $r->free_shipping = $free; $r->active = 1; $r->add(); $ids[] = (int) $r->id; }` +
                `echo implode(',', $ids);`
        );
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
            mysql(
                `DELETE FROM ps_cart_cart_rule WHERE id_cart_rule IN (${rules}); DELETE FROM ps_cart_rule_lang WHERE id_cart_rule IN (${rules});` +
                    ` DELETE FROM ps_cart_rule WHERE id_cart_rule IN (${rules});`
            );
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
            // An order that rebuilds its cart, then refuses: the ES DNI is needed again.
        ];
        try {
            setDni(true);
            responses.push(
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
                )
            );
        } finally {
            setDni(false);
        }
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
                    };
                }
                const idCurrency = psEval(
                    `$c = new Currency(); $c->iso_code = '${iso}'; $c->numeric_iso_code = '${numeric}'; $c->precision = ${precision}; $c->conversion_rate = 1; $c->active = 1;` +
                        `foreach (Language::getIDs(false) as $l) { $c->name[$l] = '${iso}'; $c->symbol[$l] = '${iso}'; } $c->add(); echo (int) $c->id;`
                );
                created.push(idCurrency);

                return { id: idCurrency, active: '0' };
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
                    expect(codes(quote.body)).toContain('price_changed');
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
                }
            } finally {
                setEverywhere('PS_CURRENCY_DEFAULT', '1');
                for (const { id: idCurrency, active } of currencies) {
                    mysql(
                        `UPDATE ps_currency SET active = ${active} WHERE id_currency = ${idCurrency};`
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

            const lower = `ucs_aaaa${'0'.repeat(28)}`;
            const upper = `ucs_AAAA${'0'.repeat(28)}`;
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
});
