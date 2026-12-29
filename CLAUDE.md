# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

MONEI PrestaShop payment gateway module that enables merchants to accept various payment methods (Card, Apple Pay, Google Pay, Bizum, PayPal, etc.) in PrestaShop 8+ stores.

## Key Commands

### Development
```bash
# Install PHP dependencies
composer install

# Fix PHP code style
./vendor/bin/php-cs-fixer fix

# Create release (from /build directory) - bumps version in monei.php
cd build && yarn release
```

### Code Quality
- PHP code style: Uses PHP-CS-Fixer with custom Symfony-based configuration (see `.php-cs-fixer.php`)
- JavaScript: ESLint and Prettier, PHP: PHPUnit and a Playwright e2e suite — see
  Code Quality Tooling below for the commands

### Dev Environment

The Docker stack lives in its own repository:
**https://github.com/MONEI/monei-prestashop-dev-env**. It runs PrestaShop behind a
Cloudflare tunnel (3D Secure and webhooks both need a public HTTPS origin) and
mounts this module into the container. Its Dockerfile carries two fixes worth
knowing about: PrestaShop builds `http://` links behind the tunnel unless
`X-Forwarded-Proto` is mapped through, and the image's five php-fpm workers are
not enough for order confirmation, which surfaces as a 502 on a payment that
succeeded. ⚠️ They are build steps, not init scripts: Flashlight now runs
init scripts as `www-data`, which cannot write `/etc/nginx` — so bring the stack
up with `docker compose up -d --build`, and if the back office refuses to log
in over the tunnel, that is the first thing to check.

The agent specs need more setup (shop 2, Connect keys, the dev API): see
"Agent seller specs" in `tests/playwright/README.md`.

### Cache Clearing (PrestaShop Flashlight)
When using PrestaShop Flashlight Docker environment, clear cache after module changes:
```bash
# Find the container name
docker ps | grep prestashop

# Clear all caches (replace 'tunnel1-prestashop-1' with your container name)
docker exec tunnel1-prestashop-1 bash -c "rm -rf /var/www/html/var/cache/*"
docker exec tunnel1-prestashop-1 bash -c "php /var/www/html/bin/console cache:clear"

# Reset module to force configuration reload
docker exec tunnel1-prestashop-1 bash -c "php /var/www/html/bin/console prestashop:module reset monei"
```
Then hard refresh browser (Ctrl+F5 or Cmd+Shift+R).

### Checking Logs (PrestaShop Flashlight)

**IMPORTANT**: MONEI module logs are stored in the database (`ps_log` table), not in log files. Use these commands to check them:

```bash
# View recent MONEI logs from database (most useful for debugging)
docker exec tunnel1-prestashop-1 bash -c "mysql -h mysql -u root -pprestashop prestashop -e \"SELECT * FROM ps_log WHERE message LIKE '%MONEI%' ORDER BY id_log DESC LIMIT 20;\" 2>/dev/null"

# View MONEI logs from a specific time period
docker exec tunnel1-prestashop-1 bash -c "mysql -h mysql -u root -pprestashop prestashop -e \"SELECT * FROM ps_log WHERE message LIKE '%MONEI%' AND date_add >= '$(date +%Y-%m-%d) 00:00:00' ORDER BY id_log DESC;\" 2>/dev/null"

# Check for MONEI errors specifically (severity 3 = error, 2 = warning)
docker exec tunnel1-prestashop-1 bash -c "mysql -h mysql -u root -pprestashop prestashop -e \"SELECT * FROM ps_log WHERE message LIKE '%MONEI%' AND severity >= 2 ORDER BY id_log DESC LIMIT 20;\" 2>/dev/null"
```

For general PrestaShop and PHP errors:
```bash
# View recent PrestaShop application logs
docker exec tunnel1-prestashop-1 bash -c "tail -100 /var/www/html/var/logs/prod-$(date +%Y-%m-%d).log"

# Check dev environment logs (often more detailed)
docker exec tunnel1-prestashop-1 bash -c "tail -100 /var/www/html/var/logs/dev-$(date +%Y-%m-%d).log"

# Live monitoring of logs
docker exec tunnel1-prestashop-1 bash -c "tail -f /var/www/html/var/logs/prod-$(date +%Y-%m-%d).log"
```

Log locations:
- **MONEI module logs**: Database table `ps_log` (use MySQL queries above)
- PrestaShop app logs: `/var/www/html/var/logs/`
- PHP error logs: `/var/log/php/error.log` (if configured)
- Cache logs: `/var/www/html/var/cache/dev/admin/AdminKernelDevDebugContainerDeprecations.log`

## Architecture

### Module Structure
- **Main Class**: `monei.php` extends PrestaShop's `PaymentModule`
- **Namespace**: `PsMonei` (PSR-4 autoloaded from `/src`)
- **Service Container**: Uses PrestaShop's dependency injection
  - Admin services: `/config/admin/services.yml`
  - Front services: `/config/front/services.yml`
  - Common services: `/config/common.yml`

### Key Directories
- `/src`: Business logic with PSR-4 autoloading
  - `Controller/`: Shared base front controllers (the agent routes)
  - `Entity/`: Database models extending PrestaShop's ObjectModel
  - `Repository/`: Data access layer (e.g., MoneiPaymentRepository)
  - `Service/`: Core services (MoneiService, OrderService, PaymentOptionService)
  - `Exception/`: Custom exceptions
  - `Enum/`: Enumerations for statuses and types
- `/controllers`: PrestaShop controllers
  - `/admin`: Admin panel controllers
  - `/front`: Frontend controllers (redirect, validation, check, cards)
- `/views`: Frontend resources
  - `/templates`: Smarty templates
  - `/js/_dev/`: Development JavaScript (source files)
  - `/js/`: Minified production JavaScript (generated via uglifyjs-folder)
  - `/css`: Stylesheets
- `/build`: Build tooling with Yarn 4.5.0 and release-it configuration
- `/sql`: Database schema (install.sql, uninstall.sql)
- `/translations`: Module translations

### Database Schema
Tables (prefixed with `monei2_`):
- `monei2_payment`: Payment records linked to orders
- `monei2_customer_card`: Tokenized customer cards
- `monei2_history`: Payment event history
- `monei2_refund`: Refund records
- `monei2_order_payment`: Links orders to payments
- `monei2_customer`: PrestaShop customer → MONEI customer, per account and mode.
  Kept on uninstall, so a later erasure can still reach the MONEI customers
- `monei2_agent_checkout`, `monei2_agent_attempt`: agent checkouts and their
  payment attempts (see Agent Seller)
- `monei2_payment_methods`: the payment methods that are on in MONEI, one row per
  API key, under its SHA-256 hash (see Payment Methods List)

⚠️ The `status` columns of `monei2_payment` and `monei2_history` are ENUMs, and
the connection runs in strict SQL mode: a MONEI status the ENUM does not list
makes `saveMoneiPayment` throw. Add each new status that the module must handle to
`sql/install.php`, to an upgrade script that runs `ALTER TABLE … MODIFY`, and to
`KnownPaymentStatus`. A payment with a status that is not in that list changes
nothing in the shop, also when the SDK knows the status.

⚠️ The state of a pending payment must not be one that PrestaShop counts as paid
(`order_state.paid`): the return page makes a Multibanco order before the buyer pays.
The default is the module's own "Awaiting payment" state.

⚠️ PrestaShop makes one order per package of a cart, and one payment pays them all.
`OrderService::updateExistingOrder()` changes all orders of the cart. The
`monei2_payment` row is linked to the first one only.

### Payment Flow
1. **Initiation**: Customer selects MONEI payment → `RedirectModuleFrontController`
2. **Processing**: Creates payment via MONEI API → redirects to MONEI hosted page
3. **Validation**: Return from MONEI → `ValidationModuleFrontController`
4. **Webhook**: Async status updates → `CheckModuleFrontController`
5. **Completion**: Order status update based on payment result

### Service Container Pattern
```php
// Access services via static helper
$paymentService = Monei::getService('monei.service.payment');

// Common services defined in config/common.yml:
// - monei.service.monei: Core MONEI API integration
// - monei.service.order: Order management
// - monei.service.payment.option: Payment method configuration
// - monei.repository.*: Data repositories
```

### Express Checkout

- Services in `/src/Service/Express/`, registered in `config/front/services.yml`
- One front controller, `controllers/front/express.php`, dispatching on `action`
- Hooks, verified against both the classic and hummingbird themes:
  - product → `displayProductAdditionalInfo`
  - cart → `displayExpressCheckout`
  - checkout → `displayPaymentTop` (above the payment options)
- ⚠️ `page_name` is empty when `actionFrontControllerSetMedia` fires on a product or
  cart page. Key page detection off `php_self` instead, or nothing registers.
- Product page express uses a cart of its own and points the context back
  afterwards, so the shopper's cart is never emptied.
- ⚠️ The product page button is priced without a cart (`getSelectedProductData`).
  The express cart is created when the shopper opens a wallet, never at mount: a
  cart at mount added a `ps_cart` and a `ps_guest` row on every page view.
- The wallet's shipping callbacks call `getShippingOptions`, which prices the
  wallet's partial address and writes nothing. `createOrder` takes the wallet's
  carrier and refuses a total that differs from the one the sheet showed.
- ⚠️ A visitor gets a guest id only through the `statsdata` module. The express
  cart is owned by that id, so `ExpressCartService::create()` assigns one through
  `ensureGuest()`; without it every guest express payment is refused. Never assign
  one at render or mount time: every page view would add a `ps_guest` row.
- The client reads the combination from the product details block and also posts
  the `group[]` values: neither stock theme puts `id_product_attribute` in the
  product form, and some themes have no details block.
  `ExpressCartService::resolveCombination()` decides on the server.

### Payment Methods List

- Read and refresh the list only through `PaymentMethodList`, from the static
  `MoneiService::getPaymentMethodList()`. It is pure and holds all timing rules; the
  SQL is in `PaymentMethodStore`. No public method of it throws.
- The checkout (`forCheckout()`) asks MONEI again after 5 minutes. When MONEI does
  not answer or rejects the key, the last good list stays usable until it is 1 hour
  old. A page that can show no MONEI method must not read the list: the read can
  call MONEI.
- After no answer, the next checkout call waits 30 s. After a rejected key it waits
  5 minutes, or 1 hour without a usable list. The refresh button skips each wait.
- The refresh button (`ask()`) always asks MONEI. A settings save calls
  `askOnSave()` only when the mode, a key, an account ID or a method switch changed.
- The settings page checks the format of a key before it asks MONEI
  (`unusableKeyText()`). A save refuses a new key with a wrong format, also the key of
  the other mode.
- ⚠️ Never call the SDK's `getAllowed()`: it throws for the whole list when one
  method is not in its enum. The one HTTP call is
  `MoneiClientFactory::fetchAllowedPaymentMethods()`.
- ⚠️ The module never changes a method switch (`MONEI_ALLOW_*`). It only shows a
  notice when a method is on in the shop and off in MONEI.

### Customers API

- Shared with the WooCommerce and Magento plugins through one contract:
  `docs/plans/20261105-monei-customers-api-contract.md`. Change it there first.
- `CustomerService`, `PaymentCustomerLink`, `GdprPayload` and `MoneiClientFactory`
  are pure: no PrestaShop classes, so the unit suite can load them.
  `tests/Unit/ArchitectureTest.php` enforces it.
- ⚠️ Build every MONEI client with `MoneiClientFactory`. `new MoneiClient($key)`
  writes the key into the SDK's shared default Configuration, and every other
  client in the request then sends it.
- `MoneiClientFactory::create()` checks the API key format and throws a
  `MoneiException` for a key that is not valid. An empty key passes. Code that sends
  a key without `create()` calls `isValidKeyFormat()` first.
- ⚠️ Customer data goes through `Db` with the query cache off, never Doctrine: the
  delete hooks run from cron, webservice and CLI, where the repositories are null.
- A PrestaShop guest has an `id_customer` too; guests are never linked.

### Agent Seller

- Shop contract **v1.2.1** in MONEI/common, shared with the WooCommerce and Magento
  plugins. Every plugin answers with the same fields, statuses and error codes.
  Reference implementation: MONEI-WooCommerce 7.6.0, `src/Services/agent/`.
- Routes: `index.php?fc=module&module=monei&controller=agentquote` and
  `…=agentorder`, POST only, signed `v2` for the registered agent shop
  (`AgentSignature`).
  Shared base `src/Controller/AgentModuleFrontController.php`: no cookie write, no
  geolocation block, JSON also in maintenance.
- Product feed: `{base URI}monei-agent-feed.jsonl.gz` and
  `{base URI}index.php/monei-agent-feed.jsonl.gz`, served from
  `hookActionDispatcherBefore`. The Dispatcher routes neither path, so there is
  no controller. Cached in `_PS_CACHE_DIR_/monei/` per shop and mode: fresh 60 s,
  stale copy up to 300 s while one request rebuilds.
  - ⚠️ A web server rule that serves every `.gz` URI as a static file answers 404
    before PHP runs. Both paths must reach `index.php`.
  - ⚠️ No controller has run at `actionDispatcherBefore`, so the hook builds the
    front container itself when `Context::$container` is null.
  - The feed price is the catalog price for the guest group. It differs from the
    quote total while an automatic cart rule is active. One row per combination,
    no parent row.
- Tables: `monei2_agent_checkout` (guest, quote cart, order cart, `orderRef`,
  mode) and `monei2_agent_attempt` (amount, currency, lines fingerprint, state,
  result). ⚠️ The checkout id columns are `ascii_bin`: the default collation would
  make `ucs_a…` and `ucs_A…` one checkout.
- Currencies: EUR, USD, GBP, CHF, SEK, DKK, PLN. Any other request currency or
  shop currency (`PS_CURRENCY_DEFAULT`) answers `total_changed`; JPY and JOD are
  refused because MONEI amounts are major × 100 for every currency. Such a shop
  serves an empty feed.
- Pure modules (`AgentSignature`, `AgentRequest`, `AgentRegistration`,
  `AgentQuoteMath`, `AgentAddress`, `AgentOrder`, `AgentFeedRow`,
  `PaidOrderGuard`) hold the contract rules; `tests/Unit/ArchitectureTest.php`
  keeps PrestaShop classes out of them. `AgentOrder` reads the shop through two
  ports: `AgentShopInterface` (adapter `PrestaShopAgentShop`, unit fake
  `InMemoryAgentShop`) and `AgentAttemptStoreInterface` (adapter
  `AgentAttemptStore`).
- Carts: each checkout has one guest customer, one quote cart and one order
  cart. The quote rewrites the quote cart and removes its lines afterwards. The
  first order binds the order cart; every attempt reuses it, so `orderRef` stays
  the same. The visitor's cart and cookie are never touched. The guest is made
  even with guest checkout off (`Customer::add()` refuses one then).
- A checkout belongs to the shop that made it. The quote and order routes of
  another shop answer 400 for it (`AgentOrder`, through `shopId()`); the callback
  does not check the shop.
- Automatic (code-less) cart rules are priced in: core re-adds them in
  `validateOrder`. `AgentQuoteMath` folds the discount into the line amounts.
- Agent payments are always SALE, whatever `MONEI_PAYMENT_ACTION` says.
- Callback: a payment with `metadata.agentCheckoutId` settles under the checkout
  lock (`AgentOrder::callbackLockName`), which the order route also takes.
  `AgentOrder::rememberCallback` answers `ignore`, `apply`, `hold`, `review` or
  `cancelled`. `createOrUpdateOrder` then takes its payment lock inside it, so the
  toggle refuses MySQL < 5.7.5, where a second `GET_LOCK` releases the first.
- `PaidOrderGuard` runs for every checkout: a callback of another payment never
  changes a paid order, and a second success gets a refund note.
  `PAID_OUT` counts as `SUCCEEDED`.
- ⚠️ Core reprice limit: from PrestaShop 9.1, `validateOrder` reads the cart total
  before it withdraws an expired cart rule (8.x and 9.0 keep a rule that is already
  in the cart). The agent order cart (`PrestaShopAgentShop::useOrderCart`) and
  ordinary checkout (`OrderService::withdrawInvalidCartRules`) withdraw them first,
  so a repriced cart gives a held, unpaid order with a note.
- Registration: `MONEI_AGENT_ENABLED` and `MONEI_AGENT_REGISTRATION_TEST|LIVE` per
  shop; the toggle changes only in a one-shop context and needs a Connect (`mk_`)
  key. `MONEI_AGENT_AVAILABILITY` is a global row (the availability call carries
  no key). A failed registration is retried only on a back-office page load, at
  most once a minute per shop: there is no cron. A reconnect re-registers before
  the Apple Pay early return.
- ⚠️ A shop reads the toggle and its registrations at its own scope
  (`ConfigurationStore::getOwn`): an inherited row is "not registered", so a
  subshop never disables another shop's AgentShop. The default shop also owns the
  rows of no shop, which a single-store install wrote before multistore.
- ⚠️ No agent sends a DNI. An agent address in a country that needs an ID number
  is saved as `AddressWithoutIdNumber`, and the order gets a note for staff.
  Modules hooked on `actionObjectAddress*` see `actionObjectAddressWithoutIdNumber*`
  for those rows.
- `MONEI_API_ENVIRONMENT=dev` sends every API call to `api.monei-dev.com`, where
  the dev Connect keys live. ⚠️ Define it as a constant in
  `config/defines_custom.inc.php`: Flashlight starts php-fpm with a cleared
  environment, so `getenv()` is false in web requests and a dev key goes to the
  prod API. The storefront still loads the production `monei.js`, so a browser card
  payment hangs on a dev-API shop; the Playwright fixture serves the dev build.

### Frontend JavaScript Architecture
- Runtime uses JavaScript files in `/views/js/` directly (vanilla JavaScript, no build required)
- Key files:
  - `checkout.js`: Payment form handling, Apple/Google Pay detection
  - `saved-cards.js`: Tokenized card management
  - `admin/admin.js`: Admin panel functionality, refund handling
- **Development Note**: A legacy build pipeline exists (`/views/js/_dev/` → uglifyjs-folder → `/views/js/`) but is deprecated. The files in `/views/js/` are used directly in production without requiring any build step
- `payment.js` holds the checkout payment components. It used to live inline in
  `views/templates/hook/displayPaymentByBinaries.tpl`; that template is now markup
  only
- ⚠️ `Media::addJsDef` values must be published from `hookActionFrontControllerSetMedia`.
  PrestaShop collects the `js_def` block before content hooks render, so publishing
  from a display hook reaches the page as nothing at all
- ⚠️ Nothing in `payment.js` may read an `addJsDef` value at load time: the theme
  prints that block after the external scripts. Read them inside functions
- ⚠️ `registerJavascript` takes `'attributes' => 'defer'`, plural. The singular key
  is silently ignored, and with "Smart cache for JavaScript" on the script is then
  bundled ahead of the remote `monei.js`
- The five `initMonei*` functions are global on purpose — `front.js` calls them by
  name to re-initialise MONEI when the `onepagecheckoutps` module rebuilds the
  payment list

### Code Quality Tooling

```bash
npm install          # ESLint + Prettier + Playwright
npm run lint         # ESLint over views/js and tests
npm run format       # Prettier (JavaScript only)
composer test        # PHPUnit unit tests
npm run test:e2e     # Playwright, see tests/playwright/README.md
```

⚠️ PHP-CS-Fixer refuses to run on PHP newer than 8.3. CI pins 8.3; locally, run it
in a container rather than forcing `PHP_CS_FIXER_IGNORE_ENV`.

## Version Compatibility
- PHP: ≥7.4 (composer platform configured)
- PrestaShop: ≥8.0 (minimum supported version)
- MONEI PHP SDK: ^2.21.4
- Build tools: Yarn 4.5.0 (packageManager field enforced)