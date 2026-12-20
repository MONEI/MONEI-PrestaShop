<?php

namespace PsMonei\Service\Agent;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Monei\Model\Payment;
use PsMonei\Exception\AgentRequestException;
use PsMonei\Service\Express\ExpressAddressNormalizer;
use PsMonei\Service\Express\ExpressOrderBuilder;
use PsMonei\Service\LockService;
use PsMonei\Service\Monei\MoneiService;
use PsMonei\Service\Order\OrderService;

/**
 * The shop ports of AgentOrder on PrestaShop core: carts, core pricing, the MONEI
 * create and fetch, the order of a cart and the MySQL lock.
 *
 * Each checkout has one guest, one quote cart and one order cart (AgentAttemptStore).
 * A quote writes the quote cart, prices it and removes its lines again; only an
 * order writes the order cart.
 *
 * Every price is read with the checkout's guest and the priced cart in the
 * Context, as the callback's validateOrder will read it, so group prices and
 * automatic cart rules match. Code cart rules are never added.
 */
class PrestaShopAgentShop implements AgentShopInterface
{
    private const ADDRESS_ALIAS = 'MONEI agent';

    /** @var \Context */
    private $context;
    /** @var AgentAttemptStore */
    private $store;
    /** @var MoneiService */
    private $moneiService;
    /** @var LockService */
    private $locks;

    public function __construct(\Context $context, AgentAttemptStore $store, MoneiService $moneiService, LockService $locks)
    {
        $this->context = $context;
        $this->store = $store;
        $this->moneiService = $moneiService;
        $this->locks = $locks;
    }

    public function store(): AgentAttemptStore
    {
        return $this->store;
    }

    public function withLock(string $name, int $timeout, callable $work): bool
    {
        if (!$this->locks->acquireLock($name, $timeout)) {
            return false;
        }

        try {
            $work();
        } finally {
            $this->locks->releaseLock($name);
        }

        return true;
    }

    public function priceQuote(array $request): ?array
    {
        $checkout = $this->store->ensureCheckout($request['agentCheckoutId'], $request['mode']);
        $customer = new \Customer($checkout['idCustomer']);
        $cart = $this->store->quoteCart($checkout);

        try {
            $this->fillCart($cart, $customer, $request, false);

            return $this->priceCart($cart, $request, false);
        } finally {
            // Abandoned-cart modules never see a quote.
            $this->clearLines($cart);
        }
    }

    public function shopId(): int
    {
        return (int) $this->context->shop->id;
    }

    public function shopCurrency(): string
    {
        return (string) (new \Currency((int) \Configuration::get('PS_CURRENCY_DEFAULT')))->iso_code;
    }

    public function isMethodEnabled(string $instrument): bool
    {
        return (bool) \Configuration::get($instrument === 'card' ? 'MONEI_ALLOW_CARD' : 'MONEI_ALLOW_BIZUM');
    }

    public function rebuildOrderCart(int $idCart, array $request): void
    {
        $cart = new \Cart($idCart);
        $customer = new \Customer((int) $cart->id_customer);
        $this->updateBuyer($customer, $request['buyer']);
        $cart->secure_key = $customer->secure_key;

        $this->fillCart($cart, $customer, $request, true);
    }

    public function price(int $idCart, array $request): ?array
    {
        $cart = new \Cart($idCart);
        $this->useCart($cart, new \Customer((int) $cart->id_customer));

        return $this->priceCart($cart, $request, true);
    }

    public function buildPayment(int $idCart, array $request): array
    {
        $cart = new \Cart($idCart);
        $this->useCart($cart, new \Customer((int) $cart->id_customer));
        $built = $this->moneiService->buildAgentPayment($cart, $request);

        return [
            'amount' => (int) $built['request']->getAmount(),
            'currency' => (string) $built['request']->getCurrency(),
            'built' => $built,
            'lockName' => AgentOrder::callbackLockName($request['agentCheckoutId']),
        ];
    }

    public function sendPayment(array $built): Payment
    {
        return $this->moneiService->sendAgentPayment($built['built'], function (callable $work) use ($built) {
            if (!$this->withLock($built['lockName'], AgentOrder::CALLBACK_LOCK_WAIT, $work)) {
                throw new \RuntimeException('The checkout lock was not taken');
            }
        });
    }

    public function fetchPayment(string $paymentId): Payment
    {
        return $this->moneiService->getMoneiPayment($paymentId);
    }

    public function findOrder(int $idCart): ?array
    {
        $order = \Db::getInstance()->getRow(
            'SELECT `id_order`, `reference`, `current_state`, `id_customer` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . (int) $idCart . ' ORDER BY `id_order` ASC',
            false
        );
        if (!$order) {
            return null;
        }
        $idOrder = (int) $order['id_order'];
        $paymentId = OrderService::recordedPaymentId($idOrder, (string) $order['reference']);

        $customer = new \Customer((int) $order['id_customer']);

        return [
            'isPaid' => OrderService::isOrderPaid($idOrder),
            'isCancelled' => (int) $order['current_state'] === (int) \Configuration::get('PS_OS_CANCELED'),
            'paymentId' => $paymentId,
            'url' => $this->context->link->getPageLink('guest-tracking', true, null, [
                'order_reference' => $order['reference'],
                'email' => $customer->email,
            ]),
        ];
    }

    public function liveLines(int $idCart): array
    {
        $db = \Db::getInstance();
        $order = $db->getRow(
            'SELECT `id_order`, `id_carrier`, `id_currency`, `total_paid_tax_incl` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . (int) $idCart . ' ORDER BY `id_order` ASC',
            false
        );
        $cart = new \Cart($idCart);

        $lines = [];
        if ($order) {
            $rows = $db->executeS(
                'SELECT `product_id` AS id_product, `product_attribute_id` AS id_product_attribute, `product_quantity` AS quantity FROM `'
                . _DB_PREFIX_ . 'order_detail` WHERE `id_order` = ' . (int) $order['id_order'],
                true,
                false
            );
            $idCarrier = (int) $order['id_carrier'];
            $idCurrency = (int) $order['id_currency'];
            $amount = $this->minor((float) $order['total_paid_tax_incl'], $idCurrency);
        } else {
            $this->useCart($cart, new \Customer((int) $cart->id_customer));
            $rows = [];
            foreach ($cart->getProducts(true) as $product) {
                $rows[] = ['id_product' => $product['id_product'], 'id_product_attribute' => $product['id_product_attribute'], 'quantity' => $product['cart_quantity']];
            }
            $idCarrier = $cart->isVirtualCart() ? 0 : (int) $cart->id_carrier;
            $idCurrency = (int) $cart->id_currency;
            $amount = $this->moneiService->getCartAmount($cart->getSummaryDetails(null, true), $idCurrency);
        }

        foreach (is_array($rows) ? $rows : [] as $row) {
            $lines[] = ['id' => (int) $row['id_product'] . '-' . (int) $row['id_product_attribute'], 'quantity' => (int) $row['quantity']];
        }

        return [
            'lines' => $lines,
            'shippingMethod' => $idCarrier ? (string) $idCarrier : '',
            'shippingLabel' => $idCarrier ? (string) (new \Carrier($idCarrier))->name : '',
            'amount' => (int) $amount,
            'currency' => (string) (new \Currency($idCurrency))->iso_code,
        ];
    }

    /**
     * Price the order cart in the callback as the quote and the order priced it: its
     * guest, its address and the shop's default currency in the Context.
     *
     * A cart rule that expired since the order call is withdrawn first. validateOrder
     * reads the cart total before it withdraws such a rule, so without this the
     * order would be paid at the old price (contract v1.2 test 16).
     */
    public function useOrderCart(int $idCart): void
    {
        $cart = new \Cart($idCart);
        $this->useCart($cart, new \Customer((int) $cart->id_customer));
        \CartRule::autoRemoveFromCart($this->context);
        \Cart::resetStaticCache();
        \CartRule::resetStaticCache();
    }

    /**
     * Whether a quote of one unit of this line id gives no not_found or out_of_stock.
     */
    public function isSellable(string $id): bool
    {
        return !isset($this->sellable($id, 1)['code']);
    }

    /**
     * The price of one unit as an address-less quote charges it, minor units: the
     * guest group, the Context currency, the Context country's tax and the cart's
     * rounding. Code-less cart rules are not in it; the quote folds them in.
     *
     * Core's own calculation with the group given, because getPriceStatic() takes
     * the group of the Context customer, which is the visitor.
     */
    public function unitPrice(int $idProduct, int $idAttribute, bool $withReduction): int
    {
        // As getPriceStatic() and the quote's address-less cart locate the tax.
        $address = \Address::initialize(null, true);
        $specificPrice = null;
        $price = \Product::priceCalculation(
            (int) $this->context->shop->id,
            $idProduct,
            $idAttribute,
            (int) $address->id_country,
            (int) $address->id_state,
            $address->postcode,
            (int) $this->context->currency->id,
            \Group::isFeatureActive() ? (int) \Configuration::get('PS_GUEST_GROUP') : (int) \Configuration::get('PS_CUSTOMER_GROUP'),
            1,
            !\Tax::excludeTaxeOption(),
            6,
            false,
            $withReduction,
            true,
            $specificPrice,
            true
        );

        return $this->minor(\Tools::ps_round((float) $price, $this->context->getComputingPrecision()), (int) $this->context->currency->id);
    }

    /**
     * Write the request's lines, address and shipping to a cart. A line the shop
     * cannot sell is left out; priceCart() names it.
     *
     * @throws AgentRequestException when the address names an unknown country or state
     */
    private function fillCart(\Cart $cart, \Customer $customer, array $request, bool $isOrder): void
    {
        // A cart made before the shop currency changed would quote or order in the old one.
        $cart->id_currency = (int) \Configuration::get('PS_CURRENCY_DEFAULT');
        $this->useCart($cart, $customer);
        $this->clearLines($cart);

        foreach ($request['lines'] as $line) {
            $item = $this->sellable($line['id'], $line['quantity']);
            if (!isset($item['code'])) {
                $cart->updateQty($line['quantity'], $item['idProduct'], $item['idAttribute'] ?: null, false, 'up', (int) $cart->id_address_delivery, null, false);
            }
        }
        \Cart::resetStaticCache();

        $source = $request['shippingAddress'] ?? ($isOrder ? ($request['billingAddress'] ?? null) : null);
        $buyerPhone = $isOrder ? (string) ($request['buyer']['phone'] ?? '') : '';
        $idAddress = $this->writeAddress($cart, $customer, self::withPhone((array) $source, $buyerPhone), $isOrder ? (string) $request['buyer']['name'] : '', $isOrder);
        // The lines follow the address, as Cart::updateAddressId moves them.
        \Db::getInstance()->execute(
            'UPDATE `' . _DB_PREFIX_ . 'cart_product` SET `id_address_delivery` = ' . (int) $idAddress . ' WHERE `id_cart` = ' . (int) $cart->id
        );
        $cart->id_address_delivery = $idAddress;
        $cart->id_address_invoice = $idAddress;
        $cart->update();
        if ($isOrder && $idAddress && isset($request['shippingAddress'], $request['billingAddress'])) {
            $this->writeBillingAddress($cart, $customer, self::withPhone($request['billingAddress'], $buyerPhone), new \Address($idAddress));
        }
        $this->useCart($cart, $customer);

        // Code-less rules only: a fresh cart has no code rule, and nothing adds one.
        \CartRule::autoAddToCart($this->context);
        $this->setShipping($cart, $this->validShipping($cart, $request['selectedShipping'] ?? null));
        $cart->update();
        \Cart::resetStaticCache();
    }

    /**
     * Price a written cart into the quote body, with the messages of its request.
     */
    private function priceCart(\Cart $cart, array $request, bool $isOrder): ?array
    {
        $messages = $this->lineMessages($cart, $request['lines']);
        $hasAddress = (int) $cart->id_address_delivery > 0;
        $isPhysical = $cart->hasProducts() && !$cart->isVirtualCart();

        $options = $isPhysical && $hasAddress ? $this->shippingOptions($cart) : [];
        // A physical cart needs a carrier; an order also needs an invoice address.
        if (($isPhysical && !$options) || ($isOrder && !$hasAddress)) {
            $messages[] = ['code' => 'no_shipping'];
        }

        $selected = in_array($request['selectedShipping'] ?? null, array_column($options, 'id'), true) ? $request['selectedShipping'] : null;
        foreach ($options as $i => $option) {
            if (!$option['freeShipping'] && $option['amount'] + $option['tax'] > 0) {
                // A valid free-shipping rule makes BOTH equal BOTH_WITHOUT_SHIPPING.
                $this->setShipping($cart, $option['id']);
                $options[$i]['freeShipping'] = $this->total($cart, true, \Cart::BOTH) === $this->total($cart, true, \Cart::BOTH_WITHOUT_SHIPPING);
            }
        }
        $this->setShipping($cart, $selected);

        $discount = $this->total($cart, false, \Cart::ONLY_PRODUCTS) - $this->total($cart, false, \Cart::BOTH_WITHOUT_SHIPPING);
        $discountGross = $this->total($cart, true, \Cart::ONLY_PRODUCTS) - $this->total($cart, true, \Cart::BOTH_WITHOUT_SHIPPING);
        // The figure the create charges.
        $total = $selected !== null
            ? (int) $this->moneiService->getCartAmount($cart->getSummaryDetails(null, true), (int) $cart->id_currency)
            : $this->total($cart, true, \Cart::BOTH_WITHOUT_SHIPPING);

        $ids = [];
        foreach ($request['lines'] as $line) {
            $item = $this->sellable($line['id'], $line['quantity']);
            $ids[$item['idProduct'] . '-' . $item['idAttribute']] = $line['id'];
        }
        $lines = [];
        foreach ($cart->getProducts(true) as $product) {
            $key = (int) $product['id_product'] . '-' . (int) $product['id_product_attribute'];
            $net = $this->minor((float) $product['total'], (int) $cart->id_currency);
            $lines[] = [
                'id' => $ids[$key] ?? ((int) $product['id_product_attribute'] ? $key : (string) (int) $product['id_product']),
                'title' => trim($product['name'] . (empty($product['attributes_small']) ? '' : ' - ' . $product['attributes_small'])) ?: $key,
                'quantity' => (int) $product['cart_quantity'],
                'net' => $net,
                'tax' => $this->minor((float) $product['total_wt'], (int) $cart->id_currency) - $net,
            ];
        }

        return AgentQuoteMath::build(
            $lines,
            $options,
            $selected,
            ['discount' => $discount, 'discountTax' => $discountGross - $discount, 'total' => $total],
            (string) (new \Currency((int) $cart->id_currency))->iso_code,
            $messages
        );
    }

    /**
     * A not_found or out_of_stock message per request line the cart does not hold.
     */
    private function lineMessages(\Cart $cart, array $requestLines): array
    {
        $held = [];
        foreach ($cart->getProducts(true) as $product) {
            $key = (int) $product['id_product'] . '-' . (int) $product['id_product_attribute'];
            $held[$key] = ($held[$key] ?? 0) + (int) $product['cart_quantity'];
        }

        // Lines of one product, such as 42 and 42-0, fill one cart line.
        $items = [];
        $wanted = [];
        foreach ($requestLines as $i => $line) {
            $items[$i] = $this->sellable($line['id'], $line['quantity']);
            $key = $items[$i]['idProduct'] . '-' . $items[$i]['idAttribute'];
            $wanted[$key] = ($wanted[$key] ?? 0) + $line['quantity'];
        }

        $messages = [];
        foreach ($requestLines as $i => $line) {
            $key = $items[$i]['idProduct'] . '-' . $items[$i]['idAttribute'];
            $code = $items[$i]['code'] ?? null;
            if ($code === null && ($held[$key] ?? 0) < $wanted[$key]) {
                $code = 'out_of_stock';
            }
            if ($code !== null) {
                $messages[] = ['code' => $code, 'lineId' => $line['id']];
            }
        }

        return $messages;
    }

    /**
     * Whether the shop sells this line to the checkout's guest, as its own add to
     * cart would. A product with combinations needs its combination in the id.
     *
     * @return array{idProduct: int, idAttribute: int, code?: string}
     */
    private function sellable(string $id, int $quantity): array
    {
        if (!preg_match('/^([1-9][0-9]*)(?:-([0-9]+))?\z/', $id, $match)) {
            return ['idProduct' => 0, 'idAttribute' => 0, 'code' => 'not_found'];
        }
        $item = ['idProduct' => (int) $match[1], 'idAttribute' => (int) ($match[2] ?? 0)];

        $idShop = (int) $this->context->shop->id;
        $product = new \Product($item['idProduct'], false, (int) $this->context->language->id, $idShop);
        $hasCombinations = (bool) \Product::getProductAttributesIds($item['idProduct']);
        // A combination the shop does not carry has no price in it, so it would cost 0.
        $isOwnCombination = $item['idAttribute'] === 0 ? !$hasCombinations : (int) \Db::getInstance()->getValue(
            'SELECT pa.`id_product` FROM `' . _DB_PREFIX_ . 'product_attribute` pa JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` pas'
            . ' ON pas.`id_product_attribute` = pa.`id_product_attribute` AND pas.`id_shop` = ' . $idShop
            . ' WHERE pa.`id_product_attribute` = ' . $item['idAttribute'],
            false
        ) === $item['idProduct'];

        if (!\Validate::isLoadedObject($product)
            || !$product->active
            || !$product->available_for_order
            || $product->visibility === 'none'
            || \Configuration::isCatalogMode()
            || !$product->isAssociatedToShop($idShop)
            || !$this->hasGuestAccess($product)
            || \Product::getRequiredCustomizableFieldsStatic($item['idProduct'])
            || !$isOwnCombination) {
            return $item + ['code' => 'not_found'];
        }

        $minimum = $item['idAttribute'] ? (int) \ProductAttribute::getAttributeMinimalQty($item['idAttribute']) : (int) $product->minimal_quantity;
        if ($quantity < max(1, $minimum)
            || (!\Product::isAvailableWhenOutOfStock(\StockAvailable::outOfStock($item['idProduct']))
                && \Product::getQuantity($item['idProduct'], $item['idAttribute'] ?: null) < $quantity)) {
            return $item + ['code' => 'out_of_stock'];
        }

        return $item;
    }

    /**
     * Whether the checkout's guest may see the product. The feed runs with no
     * customer, where core would check the visitor group; the quote's guest is in
     * the guest group.
     */
    private function hasGuestAccess(\Product $product): bool
    {
        $idCustomer = (int) $this->context->customer->id;
        if ($idCustomer || !\Group::isFeatureActive()) {
            return $product->checkAccess($idCustomer);
        }

        return (bool) \Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'category_product` cp INNER JOIN `' . _DB_PREFIX_ . 'category_group` cg ON cg.`id_category` = cp.`id_category`'
            . ' WHERE cp.`id_product` = ' . (int) $product->id . ' AND cg.`id_group` = ' . (int) \Configuration::get('PS_GUEST_GROUP'),
            false
        );
    }

    /**
     * The cart's single-carrier delivery options for its address, net and tax in
     * minor units, ids as strings.
     *
     * @return array<int, array{id: string, title: string, amount: int, tax: int, freeShipping: bool}>
     */
    private function shippingOptions(\Cart $cart): array
    {
        $list = $cart->getDeliveryOptionList(null, true);
        $options = [];
        foreach ($list[(int) $cart->id_address_delivery] ?? [] as $option) {
            if (count($option['carrier_list']) !== 1) {
                continue;
            }
            $carrier = reset($option['carrier_list'])['instance'];
            $amount = $this->minor((float) $option['total_price_without_tax'], (int) $cart->id_currency);
            $options[] = [
                'id' => (string) (int) $carrier->id,
                'title' => $carrier->name === '0' || $carrier->name === '' ? (string) \Configuration::get('PS_SHOP_NAME') : (string) $carrier->name,
                'amount' => $amount,
                'tax' => $this->minor((float) $option['total_price_with_tax'], (int) $cart->id_currency) - $amount,
                'freeShipping' => !empty($option['is_free']),
            ];
        }

        return $options;
    }

    private function validShipping(\Cart $cart, ?string $selected): ?string
    {
        if ($selected === null || !(int) $cart->id_address_delivery || !$cart->hasProducts() || $cart->isVirtualCart()) {
            return null;
        }

        return in_array($selected, array_column($this->shippingOptions($cart), 'id'), true) ? $selected : null;
    }

    private function setShipping(\Cart $cart, ?string $idCarrier): void
    {
        $cart->setDeliveryOption($idCarrier === null ? null : [(int) $cart->id_address_delivery => $idCarrier . ',']);
        \Cart::resetStaticCache();
    }

    /**
     * The cart's address from a UCP address: the agent address of this cart,
     * changed in place, else a new one.
     *
     * @return int the address id, 0 when the cart cannot have this address: no
     *             country (a virtual order takes the shop's), an inactive country,
     *             or no state
     *
     * @throws AgentRequestException for an unknown country or state
     */
    private function writeAddress(\Cart $cart, \Customer $customer, array $ucp, string $fallbackName, bool $isOrder): int
    {
        $fields = AgentAddress::fromUcp($ucp);
        $normalized = ExpressAddressNormalizer::normalize($fields);
        $iso = $normalized['countryIso'];
        $fallbackState = null;
        if ($iso === '') {
            $isVirtual = $cart->hasProducts() && $cart->isVirtualCart();
            if (!$isOrder || !$isVirtual) {
                return 0;
            }
            $idDefault = (int) \Configuration::get('PS_COUNTRY_DEFAULT');
            $iso = (string) \Country::getIsoById($idDefault);
            // The state and postcode core's Address::initialize() priced the
            // address-free quote with, so the order is taxed as quoted. The state
            // may be 0 where the country has states.
            $isShopCountry = $idDefault === (int) \Configuration::get('PS_SHOP_COUNTRY_ID');
            $fallbackState = $isShopCountry ? (int) \Configuration::get('PS_SHOP_STATE_ID') : 0;
            $normalized['postcode'] = $isShopCountry ? (string) \Configuration::get('PS_SHOP_CODE') : '';
        }

        $idCountry = (int) \Country::getByIso($iso);
        if (!$idCountry) {
            throw new AgentRequestException('Unknown country');
        }
        $country = new \Country($idCountry);
        $idState = 0;
        if ($fallbackState !== null) {
            $idState = $fallbackState;
        } elseif (\Country::containsStates($idCountry)) {
            if ($normalized['state'] === '') {
                return 0;
            }
            $idState = ExpressOrderBuilder::resolveState($idCountry, $normalized['state']);
            if (!$idState) {
                throw new AgentRequestException('Unknown state');
            }
        }
        if (!$country->active) {
            return 0;
        }

        $names = self::names($fields['firstName'], $fields['lastName'], $fallbackName);
        // Only where the country asks for an ID number, so other addresses keep
        // core's actionObjectAddress* hooks.
        $class = $country->need_identification_number ? AddressWithoutIdNumber::class : \Address::class;
        $address = new $class((int) $cart->id_address_delivery);
        if (!\Validate::isLoadedObject($address) || $address->alias !== self::ADDRESS_ALIAS || (int) $address->id_customer !== (int) $customer->id) {
            $address = new $class();
        }
        $address->id_customer = (int) $customer->id;
        $address->alias = self::ADDRESS_ALIAS;
        $address->id_country = $idCountry;
        $address->id_state = $idState;
        $address->firstname = $names[0];
        $address->lastname = $names[1];
        $address->address1 = \Validate::isAddress($normalized['address1']) ? $normalized['address1'] : ExpressAddressNormalizer::PLACEHOLDER;
        $address->address2 = \Validate::isAddress($normalized['address2']) ? $normalized['address2'] : '';
        $address->city = \Validate::isCityName($normalized['city']) ? $normalized['city'] : ExpressAddressNormalizer::PLACEHOLDER;
        $address->postcode = \Validate::isPostCode($normalized['postcode']) ? $normalized['postcode'] : '';
        $address->phone = \Validate::isPhoneNumber($normalized['phone']) ? $normalized['phone'] : '';

        try {
            $isSaved = $address->id ? $address->update() : $address->add();
        } catch (\PrestaShopException $e) {
            $isSaved = false;
        }

        return $isSaved ? (int) $address->id : 0;
    }

    /**
     * A usable billing address becomes the invoice address; any other keeps the
     * delivery address, as express does.
     */
    private function writeBillingAddress(\Cart $cart, \Customer $customer, array $ucp, \Address $delivery): void
    {
        $fields = AgentAddress::fromUcp($ucp);
        $normalized = ExpressAddressNormalizer::normalize($fields);
        $idCountry = $normalized['countryIso'] === '' ? 0 : (int) \Country::getByIso($normalized['countryIso'], true);
        if (!$idCountry || $normalized['incomplete']) {
            return;
        }

        $names = self::names($fields['firstName'], $fields['lastName'], $customer->firstname . ' ' . $customer->lastname);
        $normalized['firstName'] = $names[0];
        $normalized['lastName'] = $names[1];

        try {
            $address = (new \Country($idCountry))->need_identification_number ? new AddressWithoutIdNumber() : null;
            (new ExpressOrderBuilder())->applyBillingAddress($this->context, $cart, $customer, $normalized, $delivery, $address);
        } catch (\PrestaShopException $e) {
            // The delivery address stays the invoice address.
        }
    }

    /**
     * The buyer's name and email on the checkout's guest, cleaned the express way.
     */
    private function updateBuyer(\Customer $customer, array $buyer): void
    {
        [$first, $last] = ExpressAddressNormalizer::splitName((string) $buyer['name']);
        $customer->firstname = self::cleanName($first, 'isCustomerName');
        $customer->lastname = self::cleanName($last, 'isCustomerName');
        $customer->email = (string) $buyer['email'];

        try {
            $customer->update();
        } catch (\PrestaShopException $e) {
            $customer->firstname = ExpressAddressNormalizer::PLACEHOLDER;
            $customer->lastname = ExpressAddressNormalizer::PLACEHOLDER;
            $customer->update();
        }
    }

    /**
     * The UCP address with the buyer's phone where it has none: the order's contact
     * number and the payment's customer phone are read from the addresses. An
     * invalid phone is left out, as the billing address would then not save.
     */
    private static function withPhone(array $ucp, string $phone): array
    {
        if ($phone !== '' && (string) ($ucp['phone_number'] ?? '') === '' && \Validate::isPhoneNumber($phone)) {
            $ucp['phone_number'] = $phone;
        }

        return $ucp;
    }

    /**
     * @return array{0: string, 1: string} address first and last name
     */
    private static function names(string $firstName, string $lastName, string $fallback): array
    {
        if ($firstName === '' && $lastName === '') {
            [$firstName, $lastName] = ExpressAddressNormalizer::splitName($fallback);
        }

        return [self::cleanName($firstName, 'isName'), self::cleanName($lastName !== '' ? $lastName : $firstName, 'isName')];
    }

    private static function cleanName(string $name, string $rule): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[0-9!<>,;?=+()@#"°{}_$%:¤|\/\\\\*`^\[\]]/u', '', $name)));

        return $name !== '' && call_user_func(['Validate', $rule], $name) ? $name : ExpressAddressNormalizer::PLACEHOLDER;
    }

    /**
     * Point the Context at the checkout's guest and the cart being priced, in the
     * shop's default currency, and drop core's per-request price caches.
     */
    private function useCart(\Cart $cart, \Customer $customer): void
    {
        $this->context->cart = $cart;
        $this->context->customer = $customer;
        $this->context->currency = new \Currency((int) $cart->id_currency);
        $idAddress = (int) $cart->{\Configuration::get('PS_TAX_ADDRESS_TYPE') ?: 'id_address_delivery'};
        $location = $idAddress ? \Address::getCountryAndState($idAddress) : false;
        $idCountry = is_array($location) ? (int) $location['id_country'] : 0;
        $this->context->country = new \Country($idCountry ?: (int) \Configuration::get('PS_COUNTRY_DEFAULT'));

        \Cart::resetStaticCache();
        \CartRule::resetStaticCache();
        \Address::resetStaticCache();
        // Tax reads this; updateQty() fills it before the address is written.
        \Cache::clean('Address::initialize_*');
        \Product::resetStaticCache();
    }

    private function clearLines(\Cart $cart): void
    {
        $db = \Db::getInstance();
        $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'cart_product` WHERE `id_cart` = ' . (int) $cart->id);
        $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'cart_cart_rule` WHERE `id_cart` = ' . (int) $cart->id);
        \Cart::resetStaticCache();
        \CartRule::resetStaticCache();
    }

    private function total(\Cart $cart, bool $withTax, int $type): int
    {
        return $this->minor((float) $cart->getOrderTotal($withTax, $type), (int) $cart->id_currency);
    }

    /**
     * Minor units with the create's own rounding (MoneiService::getCartAmount).
     */
    private function minor(float $amount, int $idCurrency): int
    {
        return (int) $this->moneiService->getCartAmount(['total_price_without_tax' => $amount, 'total_tax' => 0], $idCurrency);
    }
}
