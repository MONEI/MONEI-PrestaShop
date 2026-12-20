<?php

namespace PsMonei\Service\Agent;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * monei2_agent_checkout and monei2_agent_attempt through Db.
 *
 * A checkout row also holds its guest customer and its quote cart, so this store
 * makes the guest (first quote or first order) and the order cart (first order).
 *
 * ⚠️ Every read passes `$use_cache = false`: the re-read after a conditional write
 * must see the row as the database holds it. Every value is cast to the type the
 * interface documents, because AgentOrder compares strictly.
 */
class AgentAttemptStore implements AgentAttemptStoreInterface
{
    /** @var \Context */
    private $context;
    /** @var callable(int, int): string The MONEI orderId of a cart in a shop */
    private $orderRef;

    public function __construct(\Context $context, callable $orderRef)
    {
        $this->context = $context;
        $this->orderRef = $orderRef;
    }

    /**
     * Whether the cart is the order cart of an agent checkout.
     */
    public static function isOrderCart(int $idCart): bool
    {
        return (bool) \Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'monei2_agent_checkout` WHERE `id_cart` = ' . $idCart,
            false
        );
    }

    /**
     * @return array|null the interface shape, plus idCustomer, idQuoteCart and idShop
     */
    public function checkout(string $checkoutId): ?array
    {
        $row = \Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'monei2_agent_checkout` WHERE `checkout_id` = \'' . pSQL($checkoutId) . '\'',
            false
        );
        if (!$row) {
            return null;
        }

        return [
            'checkoutId' => (string) $row['checkout_id'],
            'mode' => (string) $row['mode'],
            'idCart' => $row['id_cart'] === null ? null : (int) $row['id_cart'],
            'orderRef' => $row['order_ref'] === null ? null : (string) $row['order_ref'],
            'idCustomer' => (int) $row['id_customer'],
            'idQuoteCart' => $row['id_quote_cart'] === null ? null : (int) $row['id_quote_cart'],
            'idShop' => (int) $row['id_shop'],
        ];
    }

    /**
     * The checkout row, made with a new guest customer when it does not exist.
     */
    public function ensureCheckout(string $checkoutId, string $mode): array
    {
        $checkout = $this->checkout($checkoutId);
        if ($checkout !== null) {
            return $checkout;
        }

        $customer = $this->newGuest($checkoutId);
        \Db::getInstance()->execute(
            'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'monei2_agent_checkout` (`checkout_id`, `id_customer`, `id_shop`, `mode`) VALUES (\''
            . pSQL($checkoutId) . '\', ' . (int) $customer->id . ', ' . (int) $this->context->shop->id . ', \'' . pSQL($mode) . '\')'
        );
        $checkout = $this->checkout($checkoutId);
        if ($checkout['idCustomer'] !== (int) $customer->id) {
            $customer->delete();
        }

        return $checkout;
    }

    public function quoteCart(array $checkout): \Cart
    {
        $cart = $checkout['idQuoteCart'] === null ? null : new \Cart($checkout['idQuoteCart']);
        if ($cart !== null && \Validate::isLoadedObject($cart)) {
            return $cart;
        }

        $cart = $this->newCart($checkout['idCustomer']);
        $isLinked = \Db::getInstance()->execute(
            'UPDATE `' . _DB_PREFIX_ . 'monei2_agent_checkout` SET `id_quote_cart` = ' . (int) $cart->id
            . ' WHERE `checkout_id` = \'' . pSQL($checkout['checkoutId']) . '\''
        );
        if (!$isLinked) {
            $cart->delete();

            throw new \RuntimeException('The agent quote cart was not linked to its checkout');
        }

        return $cart;
    }

    public function bindCheckout(string $checkoutId, string $mode): array
    {
        $checkout = $this->ensureCheckout($checkoutId, $mode);
        if ($checkout['idCart'] !== null) {
            return $checkout;
        }

        $cart = $this->newCart($checkout['idCustomer']);
        // The cart's own shop, as buildAgentPayment hashes it, so every attempt sends the same orderId.
        $orderRef = (string) ($this->orderRef)((int) $cart->id, (int) $cart->id_shop);
        \Db::getInstance()->execute(
            'UPDATE `' . _DB_PREFIX_ . 'monei2_agent_checkout` SET `id_cart` = ' . (int) $cart->id . ', `order_ref` = \'' . pSQL($orderRef) . '\''
            . ' WHERE `checkout_id` = \'' . pSQL($checkoutId) . '\' AND `id_cart` IS NULL'
        );

        $checkout = $this->checkout($checkoutId);
        if ($checkout['idCart'] !== (int) $cart->id) {
            $cart->delete();
        }

        return $checkout;
    }

    public function find(string $checkoutId, int $attempt): ?array
    {
        $row = \Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'monei2_agent_attempt` WHERE `checkout_id` = \'' . pSQL($checkoutId) . '\' AND `attempt` = ' . (int) $attempt,
            false
        );

        return $row ? self::attemptOf($row) : null;
    }

    public function attempts(string $checkoutId): array
    {
        $rows = \Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'monei2_agent_attempt` WHERE `checkout_id` = \'' . pSQL($checkoutId) . '\' ORDER BY `attempt` ASC',
            true,
            false
        );

        return array_map([self::class, 'attemptOf'], is_array($rows) ? $rows : []);
    }

    public function reserve(string $checkoutId, int $attempt, array $values): bool
    {
        $db = \Db::getInstance();
        $db->execute(
            'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'monei2_agent_attempt` (`checkout_id`, `attempt`, `amount`, `currency`, `lines_hash`, `state`, `started_at`, `result`) VALUES (\''
            . pSQL($checkoutId) . '\', ' . (int) $attempt . ', ' . (int) $values['amount'] . ', \'' . pSQL($values['currency']) . '\', \''
            . pSQL($values['linesHash']) . '\', \'creating\', ' . (int) $values['startedAt'] . ', NULL)'
        );
        if ((int) $db->Affected_Rows() === 1) {
            return true;
        }

        // A duplicate refusal of payments-service retries on the same reservation.
        $db->execute(
            'UPDATE `' . _DB_PREFIX_ . 'monei2_agent_attempt` SET `amount` = ' . (int) $values['amount'] . ', `currency` = \'' . pSQL($values['currency'])
            . '\', `lines_hash` = \'' . pSQL($values['linesHash']) . '\', `state` = \'creating\', `started_at` = ' . (int) $values['startedAt'] . ', `result` = NULL'
            . ' WHERE `checkout_id` = \'' . pSQL($checkoutId) . '\' AND `attempt` = ' . (int) $attempt . ' AND `state` = \'blocked\''
        );

        return (int) $db->Affected_Rows() === 1;
    }

    public function finish(string $checkoutId, int $attempt, string $state, array $result, string $from): void
    {
        \Db::getInstance()->execute(
            'UPDATE `' . _DB_PREFIX_ . 'monei2_agent_attempt` SET `state` = \'' . pSQL($state) . '\', `result` = \'' . pSQL((string) json_encode($result, JSON_UNESCAPED_SLASHES)) . '\''
            . ' WHERE `checkout_id` = \'' . pSQL($checkoutId) . '\' AND `attempt` = ' . (int) $attempt . ' AND `state` = \'' . pSQL($from) . '\''
        );
    }

    private static function attemptOf(array $row): array
    {
        $result = $row['result'] === null ? null : json_decode((string) $row['result'], true);

        return [
            'attempt' => (int) $row['attempt'],
            'amount' => (int) $row['amount'],
            'currency' => (string) $row['currency'],
            'linesHash' => (string) $row['lines_hash'],
            'state' => (string) $row['state'],
            'startedAt' => (int) $row['started_at'],
            'result' => is_array($result) ? $result : null,
        ];
    }

    /**
     * The checkout's guest, in the guest group so group prices and rules match the
     * order. The buyer's name and email replace the placeholders at the order.
     */
    private function newGuest(string $checkoutId): \Customer
    {
        $customer = new \Customer();
        $customer->firstname = 'Agent';
        $customer->lastname = 'Buyer';
        $customer->email = $checkoutId . '@agent.invalid';
        $customer->is_guest = true;
        $customer->id_default_group = (int) \Configuration::get('PS_GUEST_GROUP');
        $customer->id_shop = (int) $this->context->shop->id;
        $customer->id_shop_group = (int) $this->context->shop->id_shop_group;
        $customer->id_lang = (int) $this->context->language->id;
        $customer->passwd = \Tools::hash(\Tools::passwdGen());
        // Customer::add() refuses a guest while guest checkout is off; an agent
        // checkout needs one all the same. Set for this request only.
        $isGuestCheckoutEnabled = \Configuration::get('PS_GUEST_CHECKOUT_ENABLED');
        \Configuration::set('PS_GUEST_CHECKOUT_ENABLED', '1');

        try {
            $isAdded = $customer->add();
        } finally {
            \Configuration::set('PS_GUEST_CHECKOUT_ENABLED', $isGuestCheckoutEnabled);
        }
        if (!$isAdded || !$customer->id) {
            throw new \RuntimeException('The agent checkout guest was not created');
        }

        return $customer;
    }

    private function newCart(int $idCustomer): \Cart
    {
        $customer = new \Customer($idCustomer);
        $cart = new \Cart();
        $cart->id_customer = $idCustomer;
        $cart->id_shop = (int) $this->context->shop->id;
        $cart->id_shop_group = (int) $this->context->shop->id_shop_group;
        $cart->id_lang = (int) $this->context->language->id;
        $cart->id_currency = (int) \Configuration::get('PS_CURRENCY_DEFAULT');
        $cart->secure_key = $customer->secure_key;
        if (!$cart->add() || !$cart->id) {
            throw new \RuntimeException('The agent checkout cart was not created');
        }

        return $cart;
    }
}
