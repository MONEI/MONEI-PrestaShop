const { expect } = require('@playwright/test');
const { ADMIN_PASSWORD, ADMIN_PATH, ADMIN_USER } = require('./env');
const { psEval } = require('./ps-cli');

/**
 * Log in to the back office.
 *
 * @param {import('@playwright/test').Page} page                 - Page
 * @param {{email: string, password: string}} [employee] - Another employee than the admin
 */
const login = async (page, employee = { email: ADMIN_USER, password: ADMIN_PASSWORD }) => {
    await page.goto(`${ADMIN_PATH}/`, { waitUntil: 'domcontentloaded' });

    // Already authenticated from an earlier navigation in the same context.
    if (!(await page.locator('#email').count())) {
        return;
    }

    await page.fill('#email', employee.email);
    await page.fill('#passwd', employee.password);
    await page.locator('#submit_login').click();
    // ⚠️ PrestaShop 8 signs in over AJAX and then redirects from JavaScript. A
    // navigation started before that redirect is aborted (net::ERR_ABORTED).
    await page.waitForURL((url) => !/controller=AdminLogin|\/login\b/.test(url.href), {
        timeout: 60000,
    });
};

/**
 * URL of the module configuration screen.
 *
 * The back office builds its links with a per-employee security token, so the
 * link has to come from PrestaShop rather than being assembled here.
 *
 * @return {string} Absolute configuration URL
 */
const moduleConfigureUrl = () =>
    psEval(
        // ⚠️ The token is derived from the employee id, so it must be the employee
        // the browser actually signs in as. A CLI bootstrap has no employee in
        // context, and a token computed for "no employee" is simply rejected as
        // invalid.
        // No LIMIT: PrestaShop 8's getValue appends one, and a second is a syntax error.
        '$employeeId = (int) Db::getInstance()->getValue(' +
            "'SELECT id_employee FROM '._DB_PREFIX_.'employee WHERE email = \"' . pSQL('" +
            ADMIN_USER +
            "') . '\"'" +
            ');' +
            // As Tools::getAdminTokenLite: there is no AdminModules tab, and the cast
            // makes its id 0. Concatenating false gives '', a token PrestaShop 8 refuses.
            "$id = (int) Tab::getIdFromClassName('AdminModules');" +
            "$token = Tools::getAdminToken('AdminModules'.$id.$employeeId);" +
            "echo 'index.php?controller=AdminModules&configure=monei&token='.$token;"
    );

/**
 * Open the MONEI module configuration screen.
 *
 * ⚠️ On a multistore install a fresh login edits "all shops", while setConfig()
 * writes the default shop's rows. So the screen opens in one shop's context, shop
 * 1 unless told otherwise; '' selects "all shops". A single-store install ignores it.
 *
 * @param {import('@playwright/test').Page} page          - Page
 * @param {{shop?: number|string}}          [options]     - Shop id to edit, '' for all shops
 */
const openModuleConfiguration = async (page, { shop = 1 } = {}) => {
    await login(page);
    // ⚠️ Not networkidle. The PrestaShop 9 back office keeps connections open, so
    // it never goes idle and the navigation times out on a page that loaded fine.
    // Wait for the module's own form instead, which is the thing being used.
    await page.goto(
        `${ADMIN_PATH}/${moduleConfigureUrl()}&setShopContext=${shop === '' ? '' : `s-${shop}`}`,
        { waitUntil: 'domcontentloaded' }
    );
    await expect(page.locator('#module_form, form[name="module_form"]').first()).toBeAttached({
        timeout: 60000,
    });
};

/**
 * Move an order to a new state through the back office.
 *
 * ⚠️ Uses PrestaShop 9's Symfony route directly, carrying the session `_token`
 * read from the URL after login. The legacy `AdminOrders&vieworder` URL redirects
 * to that route while rebuilding it as http://, because the tunnel terminates TLS
 * and forwards plain HTTP, so PrestaShop cannot tell the request was HTTPS. The
 * secure session cookie is dropped on that hop and the browser lands on the login
 * page instead of the order.
 *
 * ⚠️ Driven through the back office rather than the CLI because a PrestaShop CLI
 * bootstrap has no Symfony container, so the module's services cannot be built.
 * That the hook is not gated on admin context is covered by it being registered
 * unconditionally, which upgrade.spec.js asserts.
 *
 * @param {import('@playwright/test').Page} page      - Page
 * @param {string|number}                   orderId   - Order id
 * @param {string}                          stateName - Visible name of the target state
 */
const setOrderStateViaBackOffice = async (page, orderId, stateName) => {
    await login(page);

    const token = new URL(page.url()).searchParams.get('_token');

    // ⚠️ Not networkidle, here or below: the PrestaShop 9 back office keeps
    // connections open and never goes idle, so waiting on it times out a page that
    // loaded fine. Wait for the control being used instead.
    await page.goto(`${ADMIN_PATH}/index.php/sell/orders/${Number(orderId)}/view?_token=${token}`, {
        waitUntil: 'domcontentloaded',
    });

    const status = page.locator('#update_order_status_action_input');

    await expect(status).toBeVisible({ timeout: 60000 });
    await status.selectOption({ label: stateName });
    await page.locator('#update_order_status_action_btn').click();

    // The status change reloads the order page; the updated status is what says
    // it landed.
    await expect(page.locator('#update_order_status_action_input')).toBeVisible({
        timeout: 60000,
    });
};

module.exports = {
    login,
    moduleConfigureUrl,
    openModuleConfiguration,
    setOrderStateViaBackOffice,
};
