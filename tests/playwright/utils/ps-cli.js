const { execFileSync, spawnSync } = require('child_process');
const { containerName } = require('./env');

/**
 * PrestaShop root inside the Flashlight container.
 */
const PS_FOLDER = '/var/www/html';

/**
 * Run a command inside the Flashlight container.
 *
 * Throws on a non zero exit so a broken fixture fails the test instead of
 * silently leaving the store in the wrong state.
 *
 * @param {string[]}         args      - Command and arguments
 * @param {{user?: string}}  [options] - Container user, the image's own by default
 * @return {string} Trimmed stdout
 */
const exec = (args, { user } = {}) =>
    execFileSync('docker', ['exec', ...(user ? ['-u', user] : []), containerName(), ...args], {
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'pipe'],
        // A container that accepts the command and never answers would otherwise
        // hold a seed or a beforeAll hook with no upper bound. A wedged Docker
        // daemon is a real failure mode, not a hypothetical one.
        timeout: 120000,
    }).trim();

/**
 * Run a PrestaShop console command.
 *
 * @param {string[]} args - Console arguments
 * @return {string} Trimmed stdout
 */
const console_ = (args) =>
    exec(['php', '-d', 'memory_limit=-1', `${PS_FOLDER}/bin/console`, '--no-interaction', ...args]);

/**
 * Evaluate PHP with PrestaShop bootstrapped.
 *
 * PrestaShop has no `wp eval` equivalent: the console exposes a fixed command
 * list and nothing that reads or writes a Configuration value. Bootstrapping
 * `config.inc.php` and running PHP is the supported way to reach the same API the
 * module itself uses, so a fixture manipulates the store exactly as the module
 * would rather than writing rows behind its back.
 *
 * ⚠️ The snippet is passed as a single argv element, never through a shell, so it
 * needs no quoting. Do not interpolate untrusted values into it.
 *
 * @param {string} code - PHP statements to run
 * @return {string} Trimmed stdout
 */
const psEval = (code) =>
    exec([
        'php',
        '-d',
        'memory_limit=-1',
        '-r',
        `define('_PS_ADMIN_DIR_', '${PS_FOLDER}/admin-dev'); require '${PS_FOLDER}/config/config.inc.php'; ${code}`,
    ]);

/**
 * Run a MySQL query against the store database.
 *
 * The MONEI module writes its own log lines to the `ps_log` table rather than to
 * a log file, so reading them back is a database query. See the module CLAUDE.md.
 *
 * @param {string} sql - Query to run
 * @return {string} Trimmed stdout, tab separated
 */
const mysql = (sql) =>
    exec([
        'mysql',
        '-h',
        'mysql',
        '-u',
        'root',
        '-pprestashop',
        'prestashop',
        '-N',
        '-B',
        '-e',
        sql,
    ]);

/**
 * Read a Configuration value, or an empty string when it is not set.
 *
 * @param {string} key - Configuration key
 * @return {string} Stored value
 */
const getConfig = (key) => psEval(`echo (string) Configuration::get('${key}');`);

/**
 * Write a Configuration value.
 *
 * @param {string} key   - Configuration key
 * @param {string} value - Value to store
 */
const setConfig = (key, value) =>
    psEval(`Configuration::updateValue('${key}', ${JSON.stringify(String(value))});`);

/**
 * Clear the PrestaShop cache and reset the module.
 *
 * Module changes on disk do not take effect until both happen. This is the same
 * dance the module CLAUDE.md documents for manual development, and skipping it
 * makes a spec assert against the previous build of the code.
 */
const resetModule = () => {
    exec(['sh', '-c', `rm -rf ${PS_FOLDER}/var/cache/*`]);
    console_(['cache:clear']);
    console_(['prestashop:module', 'reset', 'monei']);
};

/**
 * Install the module.
 *
 * @return {string} Console output
 */
const installModule = () => console_(['prestashop:module', 'install', 'monei']);

/**
 * Uninstall the module.
 *
 * @return {string} Console output
 */
const uninstallModule = () => console_(['prestashop:module', 'uninstall', 'monei']);

/**
 * Upgrade the module, running any pending scripts in `upgrade/`.
 *
 * This is what proves an upgrade script actually fires. A fresh install runs
 * `install()` and never touches `upgrade/`, so hooks and defaults added only to
 * `install()` would pass a fresh-install test and still reach no existing
 * merchant.
 *
 * @return {string} Console output
 */
const upgradeModule = () => console_(['prestashop:module', 'upgrade', 'monei']);

/**
 * Whether a hook is registered for the module.
 *
 * @param {string} hookName - Hook name
 * @return {boolean} Whether the module is attached to it
 */
const isHookRegistered = (hookName) =>
    psEval(
        `$m = Module::getInstanceByName('monei');` +
            `echo $m && $m->isRegisteredInHook('${hookName}') ? '1' : '';`
    ) === '1';

/**
 * Read the installed module version as PrestaShop records it.
 *
 * Read from the database rather than from `monei.php`, because that is the value
 * the upgrade machinery compares against when deciding which scripts to run.
 *
 * @return {string} Installed version
 */
const installedVersion = () =>
    psEval(
        `echo (string) Db::getInstance()->getValue('SELECT version FROM '._DB_PREFIX_.'module WHERE name = "monei"');`
    );

/**
 * Force the version PrestaShop believes is installed.
 *
 * This is what the upgrade machinery compares against when deciding which
 * scripts in `upgrade/` to run, so rewinding it is how an upgrade is replayed
 * against a store that is already current.
 *
 * @param {string} version - Version to record
 */
const setInstalledVersion = (version) =>
    mysql(`UPDATE ps_module SET version = '${version}' WHERE name = 'monei';`);

/**
 * Detach the module from a hook.
 *
 * @param {string} hookName - Hook name
 */
const unregisterHook = (hookName) =>
    psEval(
        `$m = Module::getInstanceByName('monei');` +
            `if ($m) { $m->unregisterHook('${hookName}'); }`
    );

/**
 * Delete a Configuration value.
 *
 * @param {string} key - Configuration key
 */
const deleteConfig = (key) => psEval(`Configuration::deleteByName('${key}');`);

let configSnapshots = 0;

/**
 * Copy the rows of these names, of every shop, to a table of their own. Keys and
 * signing secrets stay inside MySQL, so they never pass through a command line or
 * a test report.
 *
 * @param {string[]} names - Configuration names
 * @return {string} The table restoreConfig() needs
 */
const snapshotConfig = (names) => {
    configSnapshots += 1;
    const table = `ps_e2e_config_${configSnapshots}`;
    mysql(
        `DROP TABLE IF EXISTS ${table}; CREATE TABLE ${table} AS SELECT * FROM ps_configuration WHERE name IN ('${names.join("','")}');`
    );

    return table;
};

/**
 * Put back the rows snapshotConfig() copied, per shop, and drop its table. The
 * first query fails when the table is gone, so the rows are not deleted then.
 *
 * @param {string[]} names - The names given to snapshotConfig()
 * @param {string}   table - Its table
 */
const restoreConfig = (names, table) =>
    mysql(
        `SELECT 1 FROM ${table} LIMIT 0; DELETE FROM ps_configuration WHERE name IN ('${names.join("','")}'); INSERT INTO ps_configuration SELECT * FROM ${table}; DROP TABLE ${table};`
    );

const OUTAGE_TAG = 'monei-e2e-outage';

/**
 * Remove what withMoneiOutage() wrote. Does nothing without an outage.
 *
 * ⚠️ Docker mounts /etc/hosts into the container, so it cannot be replaced: write
 * its content back.
 */
const endMoneiOutage = () =>
    exec(
        [
            'sh',
            '-c',
            `kept=$(grep -v ${OUTAGE_TAG} /etc/hosts) && printf '%s\\n' "$kept" > /etc/hosts`,
        ],
        { user: '0' }
    );

/**
 * Run a function while the shop gets no answer from the MONEI API.
 *
 * The API host points at 192.0.2.1 (TEST-NET-1), which never answers. An address
 * that refuses at once, as localhost does, would prove no timeout, so a call from
 * the container must first fail after the connect limit of 3 s.
 *
 * @param {Function} run - What to do during the outage
 * @return {Promise<*>} What it returns
 */
const withMoneiOutage = async (run) => {
    const factory = '\\PsMonei\\Service\\Monei\\MoneiClientFactory';
    const host = new URL(
        psEval(`Module::getInstanceByName('monei'); echo ${factory}::apiBaseUrl();`)
    ).hostname;

    try {
        exec(['sh', '-c', `echo '192.0.2.1 ${host} # ${OUTAGE_TAG}' >> /etc/hosts`], { user: '0' });
        const seconds = Number(
            psEval(
                "Module::getInstanceByName('monei'); $start = microtime(true); $seconds = 0;" +
                    `try { ${factory}::fetchAllowedPaymentMethods('not-a-key', 'monei-e2e'); }` +
                    'catch (Throwable $e) { $seconds = microtime(true) - $start; } echo $seconds;'
            )
        );
        if (!(seconds > 2.5 && seconds < 4.5)) {
            throw new Error(
                `This is no outage: a call to ${host} must fail after about 3 s (0 = it got an answer), and took ${seconds} s.`
            );
        }

        return await run();
    } finally {
        endMoneiOutage();
    }
};

/**
 * Count the agent rows, of every shop, that may stand for an AgentShop enabled at
 * MONEI: a toggle on, a failed disable, or a registration that is enabled, pending
 * or possibly applied (AgentRegistration::mayBeRegistered). A disabled
 * registration and the rows a Disconnect leaves do not count.
 *
 * @return {string} The count
 */
const countRegisteredAgentShops = () =>
    psEval(
        "$rows = Db::getInstance()->executeS(\"SELECT value FROM \" . _DB_PREFIX_ . \"configuration WHERE name IN ('MONEI_AGENT_ENABLED', 'MONEI_AGENT_DISABLE_WARNING', 'MONEI_AGENT_REGISTRATION_TEST', 'MONEI_AGENT_REGISTRATION_LIVE')\", true, false);" +
            '$count = 0;' +
            'foreach ($rows as $row) {' +
            '  $state = json_decode((string) $row["value"], true);' +
            '  $count += is_array($state)' +
            '    ? (!empty($state["enabled"]) || isset($state["pending"]) || !empty($state["mayBeRegistered"]))' +
            '    : $row["value"] === "1";' +
            '}' +
            'echo $count;'
    );

/**
 * Read the current state of an order.
 *
 * The confirmation page only says the browser landed somewhere; the order state
 * is what says money moved, so a payment test has to read it from the store.
 *
 * @param {string|number} orderId - Order id
 * @return {string} Current state id
 */
const getOrderState = (orderId) =>
    psEval(`$o = new Order(${Number(orderId)}); echo (string) $o->current_state;`);

/**
 * Move an order to a state without going through the back office.
 *
 * This is the point of the auto-capture specs: capture must fire for any context
 * that changes an order, not only an admin click. Driving the change from the CLI
 * is what tells those two apart.
 *
 * @param {string|number} orderId - Order id
 * @param {string|number} stateId - Target state id
 */
const setOrderState = (orderId, stateId) =>
    psEval(
        // ⚠️ An employee has to be in context. Moving an order to a shipped state
        // records a stock movement, and StockMvt::setIdEmployee refuses null — a
        // CLI bootstrap has no employee, so the change dies before reaching any
        // module hook.
        // A CLI bootstrap leaves the context half built. Moving an order pulls in
        // stock movements, locale formatting and currency precision, each of which
        // fails on a null it will not accept.
        `$c = Context::getContext();` +
            `$c->employee = new Employee(1);` +
            `$c->language = new Language((int) Configuration::get('PS_LANG_DEFAULT'));` +
            `$c->currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));` +
            `$c->shop = new Shop((int) Configuration::get('PS_SHOP_DEFAULT'));` +
            `$o = new Order(${Number(orderId)});` +
            `$h = new OrderHistory();` +
            `$h->id_order = $o->id;` +
            `$h->changeIdOrderState(${Number(stateId)}, $o->id);` +
            // add() rather than addWithemail(): the suite has no working mail
            // transport, and the notification is not what is under test.
            `$h->add();`
    );

/**
 * Set the stock of a product or combination, and the product's out-of-stock policy.
 *
 * ⚠️ An employee has to be in context, as in setOrderState. PrestaShop 9 records
 * a stock movement that refuses a null employee, and a CLI bootstrap has none:
 * the quantity is written, then the call dies, and the product stays out of stock
 * for every spec after it.
 *
 * @param {string|number} productId     - Product id
 * @param {string|number} combinationId - Combination id, 0 for the product
 * @param {string|number} quantity      - Quantity
 * @param {string|number} outOfStock    - Out-of-stock policy
 */
const setStock = (productId, combinationId, quantity, outOfStock) =>
    psEval(
        `Context::getContext()->employee = new Employee(1);` +
            `StockAvailable::setQuantity(${Number(productId)}, ${Number(combinationId)}, ${Number(quantity)});` +
            `StockAvailable::setProductOutOfStock(${Number(productId)}, ${Number(outOfStock)});`
    );

/**
 * Id of the most recently created order.
 *
 * @return {string} Order id, empty when the store has no orders
 */
const latestOrderId = () => mysql('SELECT id_order FROM ps_orders ORDER BY id_order DESC LIMIT 1;');

/**
 * Capture state of the MONEI payment behind an order.
 *
 * @param {string|number} orderId - Order id
 * @return {{status: string, captured: boolean, amount: string}} Payment state
 */
const paymentForOrder = (orderId) => {
    const row = mysql(
        `SELECT status, is_captured, amount FROM ps_monei2_payment WHERE id_order = ${Number(orderId)} LIMIT 1;`
    );
    const [status = '', captured = '', amount = ''] = row.split('\t');

    return { amount, captured: captured === '1', status };
};

/**
 * Id of a PrestaShop order state by configuration key.
 *
 * @param {string} configKey - e.g. PS_OS_SHIPPING
 * @return {string} State id
 */
const orderStateId = (configKey) => getConfig(configKey);

/**
 * Read recent MONEI log lines from the database.
 *
 * @param {number} limit - How many lines
 * @return {string} Tab separated rows
 */
const moneiLogs = (limit = 20) =>
    mysql(
        `SELECT severity, message FROM ps_log WHERE message LIKE '%MONEI%' ORDER BY id_log DESC LIMIT ${Number(limit)};`
    );

/**
 * Public URL of the tunnel fronting the store, if any.
 *
 * Cloudflare Quick Tunnels announce their hostname once, in the container log,
 * and it changes on every start — so the log is the only place to read it. ngrok
 * is still supported as a fallback for a stack that has not been switched over.
 *
 * @return {string} Tunnel URL, empty when there is no tunnel
 */
const tunnelUrl = () => {
    try {
        const container = containerName().replace('-prestashop-', '-cloudflared-');
        // ⚠️ cloudflared announces the hostname on stderr, and execFileSync
        // returns stdout only, so both streams are read. Through spawnSync with
        // an argument array — not `sh -c` — so a container name from the
        // environment cannot smuggle a shell command onto the host.
        const result = spawnSync('docker', ['logs', container], {
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
            timeout: 30000,
        });
        const logs = `${result.stdout || ''}${result.stderr || ''}`;
        const found = logs.match(/https:\/\/[a-z0-9-]+\.trycloudflare\.com/g);

        // The last one wins: a reconnect announces a new hostname and leaves the
        // previous, now dead, one earlier in the same log.
        if (found && found.length) {
            return found[found.length - 1];
        }
    } catch (error) {
        // No cloudflared container; fall through to ngrok.
    }

    try {
        const raw = exec(['sh', '-c', 'curl -sf http://ngrok:4040/api/tunnels']);
        const { tunnels = [] } = JSON.parse(raw);
        const https = tunnels.find((t) => (t.public_url || '').startsWith('https://'));

        return https ? https.public_url : '';
    } catch (error) {
        return '';
    }
};

/**
 * Point the store at the URL it is actually reachable on.
 *
 * ⚠️ A free ngrok tunnel gets a new hostname every time the agent reconnects, and
 * the store keeps serving the hostname it detected at boot. Once they diverge the
 * old URL 404s, every navigation fails, and the suite goes red in a way that looks
 * like the module broke — the handful of container fixtures keep passing, which
 * makes it more confusing, not less. Re-syncing on every seed keeps the two
 * together.
 *
 * @return {string} The domain now configured, empty when there is no tunnel
 */
const syncShopDomain = () => {
    const url = tunnelUrl();

    if (!url) {
        return '';
    }

    const { hostname } = new URL(url);

    // ⚠️ `ps_shop_url` is the one that matters. PrestaShop issues its canonical
    // redirect from that table, so updating only the PS_SHOP_DOMAIN configuration
    // leaves the store 302-ing every request to the previous, now dead, tunnel —
    // the new URL answers, then bounces to a 404 on the old one.
    mysql(
        `UPDATE ps_shop_url SET domain = '${hostname}', domain_ssl = '${hostname}' WHERE id_shop = 1;`
    );

    setConfig('PS_SHOP_DOMAIN', hostname);
    setConfig('PS_SHOP_DOMAIN_SSL', hostname);
    setConfig('PS_SSL_ENABLED', '1');
    // ⚠️ Also force SSL everywhere. The tunnel terminates TLS and forwards plain
    // HTTP to the container, so PrestaShop cannot tell the original request was
    // HTTPS and happily builds http:// links. Following one drops the secure
    // session cookie, which shows up as being bounced to the login page
    // mid-session for no visible reason.
    setConfig('PS_SSL_ENABLED_EVERYWHERE', '1');
    console_(['cache:clear']);

    return hostname;
};

/**
 * Name of the active front office theme.
 *
 * Screenshot baselines are keyed by it: classic and hummingbird lay the checkout
 * out differently on purpose, so one baseline cannot serve both.
 *
 * @return {string} Theme directory name, e.g. classic
 */
const storeTheme = () => mysql('SELECT theme_name FROM ps_shop LIMIT 1;').trim();

module.exports = {
    storeTheme,
    PS_FOLDER,
    latestOrderId,
    orderStateId,
    paymentForOrder,
    deleteConfig,
    setInstalledVersion,
    unregisterHook,
    syncShopDomain,
    tunnelUrl,
    console: console_,
    countRegisteredAgentShops,
    endMoneiOutage,
    exec,
    getConfig,
    getOrderState,
    installModule,
    installedVersion,
    isHookRegistered,
    moneiLogs,
    mysql,
    psEval,
    resetModule,
    restoreConfig,
    setConfig,
    setOrderState,
    setStock,
    snapshotConfig,
    uninstallModule,
    upgradeModule,
    withMoneiOutage,
};
