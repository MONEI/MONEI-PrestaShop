# MONEI PrestaShop Official Module

[![PrestaShop Addons](https://img.shields.io/badge/PrestaShop-Addons-blue.svg)](https://addons.prestashop.com/)
[![Latest Version](https://img.shields.io/github/v/release/MONEI/MONEI-PrestaShop)](https://github.com/MONEI/MONEI-PrestaShop/releases)
[![Minimum PHP Version](https://img.shields.io/badge/php-%3E%3D%207.4-8892BF.svg)](https://php.net/)

Accept payments through [MONEI](https://monei.com) in your PrestaShop store with our official module.

## Table of Contents

- [Overview](#overview)
- [Live Demo](#live-demo)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
  - [Production Installation](#production-installation)
  - [Composer Installation](#composer-installation)
- [Local Development](#local-development)
  - [PrestaShop Flashlight Setup](#prestashop-flashlight-setup)
  - [Docker Container Management](#docker-container-management)
  - [Development Workflow](#development-workflow)
  - [Debugging](#debugging)
- [Development Commands](#development-commands)
- [Module Structure](#module-structure)
- [Configuration](#configuration)
  - [Connect with MONEI](#connect-with-monei)
  - [Sell through AI agents](#sell-through-ai-agents)
- [Troubleshooting](#troubleshooting)
- [Documentation](#documentation)

## Overview

MONEI PrestaShop Official Module enables merchants to seamlessly integrate MONEI's payment processing capabilities into their PrestaShop stores. This module provides a secure, reliable, and user-friendly payment experience for your customers with support for various payment methods.

## Live Demo

Experience the module in action: [PrestaShop Demo Store](https://prestashop-demo.monei.com/)

## Features

- Accept multiple payment methods:
  - Credit and debit cards
  - Apple Pay
  - Google Pay
  - Bizum
  - PayPal
  - MBWAY
  - Multibanco
- Express checkout — pay with Apple Pay, Google Pay or PayPal straight from the
  product page, the cart or the checkout, without filling in the full form. Off by
  default; enable it under **Express Checkout** and choose where it appears
- Split card fields — optional separate inputs for card number, expiry and CVC;
  the single line field stays the default
- Sell through AI agents — AI agents quote and order your products through MONEI,
  and an OpenAI product feed lists them. Off by default; set per shop
- Automatic capture of pre-authorized payments when an order reaches a status you
  choose, from any source: the back office, a shipping module, a scheduled task or
  the API
- Seamless checkout experience with embedded payment forms
- Secure payment processing with full PCI compliance
- Real-time payment notifications via webhooks
- Tokenization for saved cards with customer card management
- Pre-authorization support (Authorization/Capture flow):
  - Supported for: Card, Apple Pay, Google Pay, PayPal
  - Not supported for: MBWay, Multibanco. ⚠️ While pre-authorization is selected
    these two are **removed from your checkout entirely** — they do not fall back
    to an immediate charge. The settings screen warns you when this is happening.
- Partial captures and refunds with admin interface
- Automatic Apple Pay domain verification
- Multi-language support (translations included)
- Customizable payment experience to match your store's design
- Integration with the official MONEI PHP SDK for reliable API communication
- Detailed transaction reporting in your MONEI Dashboard
- Payment status history tracking
- Admin order messages for payment events

## Upgrading to 2.6.0

**Check your API key.** The module now checks the API key when it reads the payment
methods. If MONEI rejects the key, the checkout shows no MONEI methods until you
correct it. Other payment methods keep working. After the upgrade, open the
**Payment methods** tab and click **Refresh payment methods**. The page then shows
which methods are on in MONEI, or tells you to check the key.

Three more changes:

- Saving the settings no longer turns a payment method off. A method that is on in
  the shop and off in MONEI stays on in the settings, but buyers do not see it. When
  you change a key or a method, a notice names these methods. The upgrade does not
  turn on a method that an earlier version turned off, so check your methods.
- The shop stores the list of payment methods. A change in MONEI shows in the shop
  within about 5 minutes, or sooner after a refresh. If MONEI does not answer, the
  checkout uses the last list for up to 1 hour.
- You can save the settings when MONEI does not answer. An Account ID that does not
  belong to the API key gives a warning and no longer stops the save.

## Upgrading to 2.4.0

AI agent sales are **off** after upgrading. Nothing changes for agents until you
turn them on (see [Sell through AI agents](#sell-through-ai-agents)).

Two changes reach ordinary checkout:

- A second successful payment for an order that another payment already paid
  does not change the order. The order gets a note that asks you to refund the
  duplicate charge.
- A payout callback (`PAID_OUT`) counts as a paid payment. The upgrade lets the
  MONEI payment tables store `PAID_OUT` and `PENDING_PROCESSING`.

## Upgrading to 2.1.0

The card form keeps its one-line field. Split fields — separate inputs for
number, expiry and CVC — are available under **Component Style → Card field
layout** and are off by default, so nothing about your checkout changes.

Express checkout is **off** after upgrading, and automatic capture stays off until
you choose which statuses should trigger it. Neither changes your storefront until
you turn it on.

### Express checkout and countries that require an identification number

Some countries — Spain among them, in stock PrestaShop data — are configured with
**"Do you need an identification number?"** enabled, which makes the field
mandatory on every address. No digital wallet supplies a national identification
number, so express checkout cannot build a valid address for those countries: the
shopper is told to use the standard checkout instead, and nothing is charged.

To offer express checkout there, clear that flag for the country under
**International → Locations → Countries**. The module writes the country it
refused, and this instruction, to the shop log each time it happens.

## Requirements

- **PHP**: ≥7.4
- **MySQL**: ≥5.7.5 or **MariaDB** ≥10.0.2 for AI agent sales
- **PrestaShop**: ≥8.0 (v2.x releases)
  - For PrestaShop 1.7, please use the [prestashop-1.7 branch](https://github.com/MONEI/MONEI-PrestaShop/tree/prestashop-1.7) (v1.x releases)
- **MONEI Account**: [Sign up here](https://dashboard.monei.com/signup)
- **Composer**: For dependency management (development)

## Installation

### Production Installation

1. Download the appropriate version for your PrestaShop:
   - **PrestaShop 8.x**: Download the [latest v2.x release](https://github.com/MONEI/MONEI-PrestaShop/releases/latest/download/monei.zip)
   - **PrestaShop 1.7**: Download from [releases page](https://github.com/MONEI/MONEI-PrestaShop/releases) (look for v1.x versions)
2. Go to your PrestaShop admin panel
3. Navigate to **Modules → Module Manager**
4. Click on **Upload a module**
5. Select the downloaded `monei.zip` file
6. Configure the module with your MONEI API credentials

### Composer Installation

For development environments or if you prefer using Composer:

```bash
cd modules/
composer create-project monei/prestashop-module monei
cd monei/
composer install
```

## Local Development

### PrestaShop Flashlight Setup

The recommended way to run the module locally is using [PrestaShop Flashlight](https://github.com/PrestaShop/prestashop-flashlight), a Docker-based development environment.

1. **Clone PrestaShop Flashlight** in your development directory:
```bash
cd ~/Work/prestashop
git clone https://github.com/PrestaShop/prestashop-flashlight.git .
```

2. **Set up the MONEI module**:
```bash
cd modules/
git clone https://github.com/MONEI/MONEI-PrestaShop.git monei
cd monei/
composer install
```

3. **Start the Docker environment**:
```bash
cd ~/Work/prestashop
docker-compose up -d
```

4. **Install module dependencies**:
```bash
cd modules/monei/
composer install
cd build/
yarn install
```

### Docker Container Management

When using PrestaShop Flashlight, the container is typically named `tunnel1-prestashop-1`. Common commands:

#### Clear Cache
```bash
# Find your container name
docker ps | grep prestashop

# Clear all caches (replace 'tunnel1-prestashop-1' with your container name)
docker exec tunnel1-prestashop-1 bash -c "rm -rf /var/www/html/var/cache/*"
docker exec tunnel1-prestashop-1 bash -c "php /var/www/html/bin/console cache:clear"

# Reset module to force configuration reload
docker exec tunnel1-prestashop-1 bash -c "php /var/www/html/bin/console prestashop:module reset monei"
```

After clearing cache, perform a hard refresh in your browser (Ctrl+F5 or Cmd+Shift+R).

#### Check Logs
```bash
# View recent PrestaShop application logs
docker exec tunnel1-prestashop-1 bash -c "tail -100 /var/www/html/var/logs/prod-$(date +%Y-%m-%d).log"

# Search for MONEI-specific errors
docker exec tunnel1-prestashop-1 bash -c "grep -i 'monei' /var/www/html/var/logs/prod-$(date +%Y-%m-%d).log | tail -50"

# Check PHP error logs
docker exec tunnel1-prestashop-1 bash -c "tail -100 /var/log/php/error.log"

# Live monitoring of logs
docker exec tunnel1-prestashop-1 bash -c "tail -f /var/www/html/var/logs/prod-$(date +%Y-%m-%d).log"
```

### Development Workflow

1. **Make code changes** in your local `modules/monei/` directory
2. **Build JavaScript assets** (if needed):
```bash
cd modules/monei/build/
yarn build
```
3. **Clear cache** in the Docker container (see commands above)
4. **Test changes** in your browser

### Debugging

Log locations inside the Docker container:
- PrestaShop app logs: `/var/www/html/var/logs/`
- PHP error logs: `/var/log/php/error.log`
- Cache logs: `/var/www/html/var/cache/dev/admin/AdminKernelDevDebugContainerDeprecations.log`

## Development Commands

### PHP Dependencies
```bash
# Install dependencies
composer install

# Update dependencies
composer update
```

### Code Quality
```bash
# Fix PHP code style
./vendor/bin/php-cs-fixer fix

# Check PHP code style without fixing
./vendor/bin/php-cs-fixer fix --dry-run
```

### JavaScript Build
```bash
cd build/

# Install dependencies (first time)
yarn install

# Build for production
yarn build

# Watch for changes (development)
yarn watch
```

### Create Release
```bash
cd build/

# Create a new release (bumps version in monei.php)
yarn release
```

## Module Structure

```
monei/
├── config/              # Service container configuration
│   ├── admin/          # Admin services
│   ├── front/          # Frontend services
│   └── common.yml      # Common services
├── controllers/        # PrestaShop controllers
│   ├── admin/         # Admin panel controllers
│   └── front/         # Frontend controllers
├── src/               # Business logic (PSR-4)
│   ├── Controller/    # Shared base front controllers (agent routes)
│   ├── Entity/        # Database models
│   ├── Repository/    # Data access layer
│   ├── Service/       # Core services
│   └── Exception/     # Custom exceptions
├── views/             # Frontend resources
│   ├── templates/     # Smarty templates
│   ├── js/           # JavaScript files
│   └── css/          # Stylesheets
├── build/             # Build tools
├── sql/              # Database schema
├── translations/      # Module translations
└── monei.php         # Main module class
```

## Configuration

1. **Connect the shop** in PrestaShop admin → Modules → MONEI → Settings → **Connect with MONEI** (see below), or enter API keys from [MONEI Dashboard → Settings → API Access](https://dashboard.monei.com/settings/api)
2. **Test mode**: turn **Real environment** off for test payments. A connect never switches a shop with a Live key to test mode
4. **Payment methods**: Enable/disable specific payment methods as needed. Buyers
   see a method only when it is on in MONEI and in the shop. A change in MONEI shows
   in the shop within about 5 minutes. To show it sooner, click **Refresh payment
   methods** on the **Payment methods** tab
5. **Webhook URL**: Configure in MONEI Dashboard for real-time notifications

### Connect with MONEI

From 2.3.0, the shop gets its own API keys from MONEI, so you never copy a key.
**Connect with MONEI** opens MONEI in a new tab. Sign in, select the account and
approve. The shop gets a Test key at once, and a Live key when the account is
approved. **Disconnect** removes the connected keys from the shop; a key stays
active until you revoke it in the MONEI Dashboard. Guide:
[docs.monei.com/e-commerce/prestashop](https://docs.monei.com/e-commerce/prestashop/#connect).

- The shop needs a public HTTPS address. Otherwise the panel shows **Use manual
  keys**, and the key fields stay open.
- Connect, Disconnect, **Refresh payment methods** and every settings save need
  **configure** on the MONEI module and **edit** on Modules.
- Callbacks: a connected (`mk_`) key verifies the `v2` signature with its signing
  secret, or fetches the payment from MONEI. A manual `pk_` key verifies `v1`, then
  fetches the payment.

**Development broker.** The connect goes to `https://oauth.monei.com`. To use
another broker, define `MONEI_CONNECT_BASE_URL` in `config/defines_custom.inc.php`
or set it in the PHP environment:

```php
define('MONEI_CONNECT_BASE_URL', 'https://oauth.example.dev');
```

### Sell through AI agents

From 2.4.0, AI agents can quote and order the products of your shop through
MONEI. Your shop stays the source of products, prices, tax, shipping and stock.
Agent payments are always charged at once, also when you use pre-authorization.

1. **Reconnect**: agent sales need the key that **Connect with MONEI** gives. A
   shop with manual keys sees a prompt to reconnect.
2. **Turn it on**: on the **Settings** tab, set **Sell through AI agents** to
   Enabled and save. The switch shows only when MONEI offers agent sales, or
   when they are already on. It is set per shop: in a multistore back office,
   select one shop first.
3. **Feed URL**: after the save, the settings page shows the **Agent shop
   profile** link and the **OpenAI product feed** URL. With friendly URLs off,
   the feed URL contains `index.php/`.

- Agents can pay in EUR, USD, GBP, CHF, SEK, DKK and PLN. A shop in another
  currency gets no agent orders, and its feed is empty.
- Your web server must send the feed URL, which ends in `.gz`, to PrestaShop.
  A rule that serves every `.gz` file as a static file answers 404.
- Agents send no identification number. In a country that needs one (Spain, in
  stock PrestaShop data), the agent order is still placed, with an order note
  that asks you to get the number from the buyer if you need it.
- A failed registration is retried when you open the back office.

Known limits:

- The feed is rebuilt inside the request that finds it older than 60 seconds.
  On a very large catalog the rebuild can pass PHP's `max_execution_time`; the
  feed then answers 503 until a rebuild completes.
- Each agent checkout adds a guest customer (`ucs_…@agent.invalid` until the
  agent orders, then the buyer's name and email) and a cart. They are never
  removed, also not on uninstall. Modules that act on new customers, such as CRM
  or newsletter modules, see these guests.
- In a multistore install, a change of the default shop after agent sales are
  on can stop agent sales of a shop. Turn **Sell through AI agents** of that
  shop off and on again to repair it.
- If you save manual keys and reconnect at the same time, for example in two
  browser tabs, agents can stop seeing your shop while the
  settings show it as registered. Turn **Sell through AI agents** off and on
  again to repair it.
- In a multistore install, a change of the MONEI keys (connect, manual keys or
  Disconnect) in the context of a shop group or of all shops does not update the
  agent registrations of the shops. Change the keys in the context of each shop.
  If you changed them at group or all-shops level, connect again in the context
  of each shop that sells through AI agents, and turn **Sell through AI agents**
  on again where it is off.
- With taxes based on the invoice address (**International > Taxes**, *Based
  on*), an agent order whose billing address is taxed differently from its
  shipping address is refused: the quote prices the tax of the shipping address.

## Developer Hooks

The MONEI module provides hooks that allow you to customize the payment flow and preserve custom data through payment redirects.

### Available Hooks

Both hooks also run for AI agent payments. MONEI calls the shop for those, so no
shopper cookie or session exists: `$_COOKIE` is empty and `payment_method` is
`card` or `bizum`. `actionMoneiBeforePaymentCreate` runs before the module adds
`agentCheckoutId` and `attempt` to the metadata, so the hook cannot read or set
them. In `actionMoneiAfterOrderCreate`, `$params['payment']->getMetadata()`
holds both for an agent payment.

#### actionMoneiBeforePaymentCreate

Executed before creating a payment in MONEI API. This hook allows you to add custom data to the payment metadata that will be preserved throughout the entire payment flow.

**Parameters:**
- `cart` (Cart) - The shopping cart object
- `metadata` (stdClass) - Payment metadata object (passed by reference). It holds `cart_id`, `shop_id` and `shop_name`
- `payment_method` (string) - Selected payment method (e.g., 'card', 'bizum', 'paypal')

**Example usage:**
```php
// In your custom module
public function hookActionMoneiBeforePaymentCreate($params)
{
    $cart = $params['cart'];
    $metadata = &$params['metadata'];

    // Preserve custom cookies or session data
    if (isset($_COOKIE['tutor_id'])) {
        $metadata->tutor_id = $_COOKIE['tutor_id'];
    }

    // Add custom tracking information
    if (isset($_COOKIE['utm_source'])) {
        $metadata->utm_source = $_COOKIE['utm_source'];
        $metadata->utm_campaign = $_COOKIE['utm_campaign'];
    }

    // Add any custom business logic data
    $metadata->custom_field = 'custom_value';
}
```

#### actionMoneiAfterOrderCreate

Executed after successfully creating or updating an order. This hook allows you to retrieve custom data from payment metadata and perform actions based on it.

**Parameters:**
- `order` (Order) - The PrestaShop order object
- `payment` (Monei\Model\Payment) - The MONEI payment; `getMetadata()` returns its metadata, or null
- `cart` (Cart) - The shopping cart object
- `customer` (Customer) - The customer object

**Example usage:**
```php
// In your custom module
public function hookActionMoneiAfterOrderCreate($params)
{
    $order = $params['order'];
    $payment = $params['payment'];
    $cart = $params['cart'];
    $customer = $params['customer'];
    $metadata = (array) $payment->getMetadata();

    // Retrieve preserved data from metadata
    if (isset($metadata['tutor_id'])) {
        $tutorId = $metadata['tutor_id'];

        // Restore cookie
        setcookie('tutor_id', $tutorId, time() + 3600 * 24 * 30, '/');

        // Or save to database
        Db::getInstance()->insert('custom_order_tutor', [
            'id_order' => (int)$order->id,
            'tutor_id' => pSQL($tutorId),
        ]);
    }

    // Retrieve tracking information
    if (isset($metadata['utm_source'])) {
        // Save marketing attribution
        Db::getInstance()->insert('order_attribution', [
            'id_order' => (int)$order->id,
            'utm_source' => pSQL($metadata['utm_source']),
            'utm_campaign' => pSQL($metadata['utm_campaign']),
        ]);
    }
}
```

### Use Cases

1. **Preserve cookies during payment redirect** - Store cookie values in metadata before payment, restore them after order creation
2. **Marketing attribution tracking** - Preserve UTM parameters and marketing source information
3. **Custom business logic** - Add and retrieve any custom data needed for your business processes
4. **Multi-tenant applications** - Track which sub-account or reseller initiated the payment
5. **A/B testing** - Preserve experiment variants and track conversions

## Troubleshooting

### Common Issues

1. **Module not appearing after installation**
   - Clear PrestaShop cache
   - Check file permissions
   - Verify PHP version compatibility

2. **Payment methods not showing**
   - Verify API credentials. When MONEI rejects the API key, the module settings show
     a warning, and the checkout stops showing MONEI methods, at the latest 1 hour
     after the last good answer
   - Click **Refresh payment methods** on the **Payment methods** tab: it shows which
     methods are on in MONEI
   - Check payment method configuration
   - Ensure customer country/currency is supported

3. **JavaScript errors**
   - Rebuild assets: `cd build && yarn build`
   - Clear browser cache
   - Check browser console for errors

4. **Webhook issues**
   - Verify webhook URL in MONEI Dashboard
   - Check server logs for incoming requests
   - Ensure firewall allows MONEI IPs

### Getting Help

- Check the [official documentation](https://docs.monei.com/docs/e-commerce/prestashop/)
- View [GitHub issues](https://github.com/MONEI/MONEI-PrestaShop/issues)
- Contact [MONEI support](https://support.monei.com)

## Documentation

For detailed configuration and usage instructions, please refer to the [official MONEI PrestaShop documentation](https://docs.monei.com/docs/e-commerce/prestashop/).