<?php

namespace PsMonei\Service\Order;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Monei\Model\Payment;
use Monei\Model\PaymentStatus;
use Order;
use PsMonei\Exception\OrderException;
use PsMonei\Helper\PaymentMethodFormatter;
use PsMonei\Service\Agent\AgentAttemptStore;
use PsMonei\Service\Agent\AgentOrder;
use PsMonei\Service\LockService;
use PsMonei\Service\Monei\MoneiService;

class OrderService
{
    private $moneiInstance;
    private $moneiService;
    private $paymentMethodFormatter;
    private $lockService;
    private $context;

    public function __construct(
        $moneiInstance,
        MoneiService $moneiService,
        PaymentMethodFormatter $paymentMethodFormatter,
        LockService $lockService,
        $context
    ) {
        $this->moneiInstance = $moneiInstance;
        $this->moneiService = $moneiService;
        $this->paymentMethodFormatter = $paymentMethodFormatter;
        $this->lockService = $lockService;
        // For PS1.7 compatibility, we accept context directly
        if (is_object($context) && method_exists($context, 'getContext')) {
            $this->context = $context->getContext();
        } else {
            $this->context = $context;
        }
    }

    /**
     * @param Payment|null $verifiedPayment The payment a callback's CallbackVerifier
     *                                      returned, used instead of a new fetch
     * @param string $agentVerdict AgentOrder::rememberCallback for an agent cart: apply,
     *                             or review (a success that must not pay: a new order is
     *                             made in the failed state, an existing one gets a note)
     *                             or cancelled (the cancelled order gets a note)
     *
     * @return bool false when another request holds the payment lock: nothing was done
     */
    public function createOrUpdateOrder($moneiPaymentId, bool $redirectToConfirmationPage = false, ?Payment $verifiedPayment = null, string $agentVerdict = AgentOrder::VERDICT_APPLY): bool
    {
        $connection = \Db::getInstance();

        // Get shop ID for multi-shop support
        $shopId = $this->context->shop->id;

        // Acquire lock for this payment to prevent concurrent processing
        // Include shop ID in lock name for multi-shop compatibility
        $lockName = 'payment_' . $moneiPaymentId . '_shop_' . $shopId;

        if (!$this->lockService->acquireLock($lockName, 30)) {
            return false;
        }

        try {
            // Check if order already exists
            $query = 'SELECT op.*, p.status AS recorded_status FROM ' . _DB_PREFIX_ . 'monei2_order_payment op
                LEFT JOIN ' . _DB_PREFIX_ . 'monei2_payment p ON p.id_payment = op.id_payment AND p.id_order = op.id_order
                WHERE op.id_payment = "' . pSQL($moneiPaymentId) . '"';
            // Doctrine writes the status, so the query cache would keep an old one. A
            // payment that only got a note for staff has a row without the order.
            $orderPaymentExists = $connection->getRow($query, false);

            if ($orderPaymentExists && !($verifiedPayment !== null
                && PaidOrderGuard::settlesPendingPayment((string) $orderPaymentExists['recorded_status'], (string) $verifiedPayment->getStatus()))
            ) {
                // If order already exists and redirect is requested, redirect to confirmation page
                if ($redirectToConfirmationPage) {
                    $order = new \Order($orderPaymentExists['id_order']);
                    if (\Validate::isLoadedObject($order) && $verifiedPayment === null && AgentAttemptStore::isOrderCart((int) $order->id_cart)) {
                        $this->refuseAgentReturn((string) $moneiPaymentId, $lockName, $redirectToConfirmationPage);
                    } elseif (\Validate::isLoadedObject($order)) {
                        $cart = new \Cart($order->id_cart);
                        $customer = new \Customer($order->id_customer);
                        $this->handlePostOrderCreation($redirectToConfirmationPage, $cart, $customer, $order);
                    }
                }

                return true;
            }

            $moneiPayment = $verifiedPayment ?? $this->moneiService->getMoneiPayment($moneiPaymentId);
            if ($verifiedPayment === null && !empty(((array) $moneiPayment->getMetadata())['agentCheckoutId'])) {
                $this->refuseAgentReturn((string) $moneiPaymentId, $lockName, $redirectToConfirmationPage);

                return true;
            }

            $cartId = $this->moneiService->getCartIdFromPayment($moneiPayment);

            $cart = $this->validateCart($cartId);
            $customer = $this->validateCustomer($cart->id_customer);

            $paymentStatus = $moneiPayment->getStatus();
            $orderStateId = $this->determineOrderStateId($paymentStatus);

            // Define terminal failure statuses that should not create orders
            $terminalFailureStatuses = [
                PaymentStatus::FAILED,
                PaymentStatus::CANCELED,
                PaymentStatus::EXPIRED,
            ];
            $isTerminalFailure = in_array($paymentStatus, $terminalFailureStatuses, true);

            // The verifier read the order before its API call and before this lock.
            \Cache::clean('objectmodel_Order_*');
            $existingOrder = \Order::getByCartId($cartId);
            $existingOrder = \Validate::isLoadedObject($existingOrder) ? $existingOrder : null;
            if ($existingOrder !== null && $existingOrder->module !== $this->moneiInstance->name) {
                \Monei::logWarning('[MONEI] Order conflict - Different payment method [order_id=' . $existingOrder->id . ', existing_module=' . $existingOrder->module . ']');

                throw new OrderException('Order (' . $existingOrder->id . ') already exists with a different payment method.', OrderException::ORDER_ALREADY_EXISTS);
            }

            // Read inside the payment lock: a paid order keeps its state and its payment.
            $guard = $existingOrder === null ? 'apply' : PaidOrderGuard::decide(
                self::isOrderPaid((int) $existingOrder->id),
                (string) $paymentStatus,
                in_array(self::recordedPaymentId((int) $existingOrder->id, (string) $existingOrder->reference), [null, $moneiPaymentId], true)
            );

            if ($guard !== 'apply' || ($existingOrder !== null && $agentVerdict !== AgentOrder::VERDICT_APPLY)) {
                $this->keepOrderUnchanged($existingOrder, $moneiPayment, $guard, $agentVerdict);
                $postProcessData = [
                    'redirect' => $redirectToConfirmationPage,
                    'cart' => $cart,
                    'customer' => $customer,
                    'order' => $existingOrder,
                ];
            } else {
                $order = $existingOrder;
                if ($order !== null) {
                    $this->updateExistingOrder($order, $orderStateId, $moneiPayment);
                }

                // Create order only for non-terminal-failure payments
                if (!$order && !$isTerminalFailure) {
                    $order = $this->createNewOrder($cart, $customer, $orderStateId, $moneiPayment, $agentVerdict);
                    // Update payment method name and details for new orders
                    $this->updateOrderPaymentMethodName($order, $moneiPayment);
                    $this->updateOrderPaymentDetails($order, $moneiPayment);
                }

                // For terminal failure payments without an existing order, exit gracefully
                if (!\Validate::isLoadedObject($order)) {
                    if ($isTerminalFailure) {
                        \Monei::logDebug('[MONEI] Terminal failure payment without existing order - skipping order creation [payment_id=' . $moneiPaymentId . ', status=' . $paymentStatus . ']');

                        return true;
                    }

                    throw new OrderException('Order not found', OrderException::ORDER_NOT_FOUND);
                }

                if (!$isTerminalFailure) {
                    $this->moneiService->saveMoneiToken($moneiPayment, $customer->id);
                }

                // Allow modules to retrieve custom data after order creation
                // Example: Retrieve tracking data from metadata, restore state, etc.
                \Hook::exec('actionMoneiAfterOrderCreate', [
                    'order' => $order,
                    'payment' => $moneiPayment,
                    'cart' => $cart,
                    'customer' => $customer,
                ]);

                $this->moneiService->saveMoneiPayment($moneiPayment, $order->id);

                // Flag order created or updated
                $sql = 'INSERT IGNORE INTO ' . _DB_PREFIX_ . 'monei2_order_payment (id_order, id_payment, date_add)
                    VALUES (' . (int) $order->id . ', "' . pSQL($moneiPaymentId) . '", NOW())';
                if ($connection->execute($sql)) {
                }

                // Store variables for post-processing
                $postProcessData = [
                    'redirect' => $redirectToConfirmationPage,
                    'cart' => $cart,
                    'customer' => $customer,
                    'order' => $order,
                ];
            }
        } catch (OrderException $e) {
            \Monei::logWarning('[MONEI] Order processing warning [payment_id=' . $moneiPaymentId . ', error=' . $e->getMessage() . ']');

            throw $e;
        } catch (\Throwable $e) {
            // Catch any unexpected exceptions to ensure they're logged before lock release
            \Monei::logError('[MONEI] Unexpected error during order processing [payment_id=' . $moneiPaymentId
                . ', error=' . $e->getMessage()
                . ', file=' . $e->getFile()
                . ', line=' . $e->getLine() . ']');

            throw $e;
        } finally {
            // Always release the lock before any operation that might exit
            $this->lockService->releaseLock($lockName);
        }

        // Call handlePostOrderCreation only if no exception was thrown
        // Variables are guaranteed to be set here since we only reach this point on success
        if (isset($postProcessData)) {
            $this->handlePostOrderCreation(
                $postProcessData['redirect'],
                $postProcessData['cart'],
                $postProcessData['customer'],
                $postProcessData['order']
            );
        }

        return true;
    }

    private function determineOrderStateId($moneiPaymentStatus)
    {
        $statusMap = [
            PaymentStatus::REFUNDED => 'MONEI_STATUS_REFUNDED',
            PaymentStatus::PARTIALLY_REFUNDED => 'MONEI_STATUS_PARTIALLY_REFUNDED',
            PaymentStatus::PENDING => 'MONEI_STATUS_PENDING',
            PaymentStatus::PENDING_PROCESSING => 'MONEI_STATUS_PENDING',
            PaymentStatus::AUTHORIZED => 'MONEI_STATUS_AUTHORIZED',
        ];
        $configKey = in_array($moneiPaymentStatus, PaidOrderGuard::SUCCESS_STATUSES, true)
            ? 'MONEI_STATUS_SUCCEEDED'
            : ($statusMap[$moneiPaymentStatus] ?? 'MONEI_STATUS_FAILED');

        return (int) \Configuration::get($configKey);
    }

    private function isValidStateTransition($currentOrderState, $newOrderState)
    {
        $validTransitions = [
            \Configuration::get('MONEI_STATUS_PENDING') => [
                \Configuration::get('MONEI_STATUS_SUCCEEDED'),
                \Configuration::get('MONEI_STATUS_FAILED'),
                \Configuration::get('MONEI_STATUS_AUTHORIZED'),
            ],
            \Configuration::get('MONEI_STATUS_AUTHORIZED') => [
                \Configuration::get('MONEI_STATUS_SUCCEEDED'),
                \Configuration::get('MONEI_STATUS_FAILED'),
            ],
            \Configuration::get('MONEI_STATUS_FAILED') => [
                \Configuration::get('MONEI_STATUS_SUCCEEDED'),
                \Configuration::get('MONEI_STATUS_AUTHORIZED'),
            ],
            \Configuration::get('MONEI_STATUS_SUCCEEDED') => [
                \Configuration::get('MONEI_STATUS_REFUNDED'),
                \Configuration::get('MONEI_STATUS_PARTIALLY_REFUNDED'),
            ],
        ];

        return isset($validTransitions[$currentOrderState])
               && in_array($newOrderState, $validTransitions[$currentOrderState]);
    }

    public function validateCart($cartId)
    {
        $cart = new \Cart($cartId);
        if (!\Validate::isLoadedObject($cart)) {
            throw new OrderException('Cart #' . $cartId . ' not valid', OrderException::CART_NOT_VALID);
        }

        return $cart;
    }

    public function validateCustomer($customerId)
    {
        $customer = new \Customer($customerId);
        if (!\Validate::isLoadedObject($customer)) {
            throw new OrderException('Customer #' . $customerId . ' not valid', OrderException::CUSTOMER_NOT_VALID);
        }

        return $customer;
    }

    /**
     * The buyer's return with an agent payment changes nothing: only its verified
     * callback settles it, under the checkout lock (AgentOrder::rememberCallback).
     * The buyer goes to guest tracking, the agent completeUrl, never to the order
     * page of the checkout's guest.
     */
    private function refuseAgentReturn(string $moneiPaymentId, string $lockName, bool $redirect): void
    {
        \Monei::logWarning('[MONEI] Agent payment return not processed: only its callback settles it [payment_id=' . $moneiPaymentId . ']');
        if ($redirect) {
            // Tools::redirect() exits, so the finally block does not run.
            $this->lockService->releaseLock($lockName);
            \Tools::redirect($this->context->link->getPageLink('guest-tracking'));
        }
    }

    /**
     * A callback that must not change the order: a payment that is not the paid
     * order's own (PaidOrderGuard), or an agent success that must not pay. A success
     * gets a note for staff and the monei2_order_payment marker, so a repeated
     * callback returns early and adds no second note. Nothing else is written: the
     * order's state and the payment createRefund finds stay as they are.
     */
    private function keepOrderUnchanged(\Order $order, Payment $payment, string $guard, string $agentVerdict): void
    {
        $paymentId = (string) $payment->getId();
        if ($guard === 'ignore') {
            \Monei::logWarning('[MONEI] Callback of another payment ignored on a paid order [order_id=' . $order->id
                . ', payment_id=' . $paymentId . ', status=' . $payment->getStatus() . ']');

            return;
        }

        if ($guard === 'flag') {
            $message = 'Payment ' . $paymentId . ' succeeded on this order, which another payment already paid. Refund it if it is a duplicate charge.';
        } elseif ($agentVerdict === AgentOrder::VERDICT_CANCELLED) {
            $message = 'Payment ' . $paymentId . ' succeeded after this order was cancelled. The order stays cancelled. Refund the payment.';
        } else {
            $message = 'Payment ' . $paymentId . ' succeeded while this order is held for review. The order state was not changed. Check the payments before fulfillment and refund what is not needed.';
        }
        // The marker of a payment that made this order while it was pending exists already.
        if (strpos((string) $order->note, $message) !== false) {
            return;
        }
        \Monei::logWarning('[MONEI] ' . $message . ' [order_id=' . $order->id . ']');
        $this->moneiInstance->addOrderNote($order, '[MONEI] ' . $message);

        \Db::getInstance()->execute('INSERT IGNORE INTO ' . _DB_PREFIX_ . 'monei2_order_payment (id_order, id_payment, date_add)
            VALUES (' . (int) $order->id . ', "' . pSQL($paymentId) . '", NOW())');
    }

    /**
     * Whether the order ever reached a paid state. A direct query, not
     * Order::hasBeenPaid(): its history cache can predate the lock.
     */
    public static function isOrderPaid(int $idOrder): bool
    {
        return (int) \Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'order_history` oh INNER JOIN `' . _DB_PREFIX_ . 'order_state` os'
            . ' ON os.`id_order_state` = oh.`id_order_state` WHERE oh.`id_order` = ' . $idOrder . ' AND os.`paid` = 1',
            false
        ) > 0;
    }

    /**
     * The MONEI payment the order records: its order_payment transaction id, else the
     * first succeeded (or since paid out or refunded) monei2_payment row linked to it. Null when
     * it records none, as after a crash between setCurrentState and the transaction
     * id write.
     */
    public static function recordedPaymentId(int $idOrder, string $reference): ?string
    {
        $db = \Db::getInstance();
        $paymentId = (string) $db->getValue(
            'SELECT `transaction_id` FROM `' . _DB_PREFIX_ . 'order_payment` WHERE `order_reference` = \'' . pSQL($reference)
            . '\' AND `transaction_id` <> \'\' ORDER BY `id_order_payment` ASC',
            false
        );
        if ($paymentId === '') {
            // id_payment is a VARCHAR key, so date_add is the only insertion order.
            $paymentId = (string) $db->getValue(
                'SELECT `id_payment` FROM `' . _DB_PREFIX_ . 'monei2_payment` WHERE `id_order` = ' . $idOrder
                . ' AND `status` IN (\'SUCCEEDED\', \'PAID_OUT\', \'REFUNDED\', \'PARTIALLY_REFUNDED\') ORDER BY `date_add` ASC, `id_payment` ASC',
                false
            );
        }

        return $paymentId === '' ? null : $paymentId;
    }

    private function updateExistingOrder($order, $orderStateId, $moneiPayment)
    {
        $orderState = new \OrderState($orderStateId);
        if (!\Validate::isLoadedObject($orderState)) {
            return;
        }

        $orders = $this->cartOrders($order);
        $changingOrders = [];
        foreach ($orders as $cartOrder) {
            if ($this->isValidStateTransition($cartOrder->current_state, $orderStateId)) {
                $changingOrders[] = $cartOrder;
            } else {
                \Monei::logWarning('[MONEI] Invalid order state transition [order_id=' . $cartOrder->id . ', from_state=' . $cartOrder->current_state . ', to_state=' . $orderStateId . ']');
            }
        }
        if (!$changingOrders || !$this->paymentMatchesOrders($orders, $moneiPayment)) {
            return;
        }
        if (count($orders) > 1 && $orderState->paid) {
            $this->addSplitOrderPayment(end($changingOrders), $moneiPayment);
        }

        foreach ($changingOrders as $changingOrder) {
            \Monei::logDebug('[MONEI] Order status transition [order_id=' . $changingOrder->id
                . ', from_state=' . $changingOrder->current_state
                . ', to_state=' . $orderStateId
                . ', payment_status=' . $moneiPayment->getStatus() . ']');

            $changingOrder->setCurrentState($orderStateId);
            $this->updateOrderPaymentTransactionId($changingOrder, $moneiPayment->getId());
            $this->updateOrderPaymentMethodName($changingOrder, $moneiPayment);
            $this->updateOrderPaymentDetails($changingOrder, $moneiPayment);
        }
    }

    /**
     * One payment line for all orders of a cart, as validateOrder makes it. Without it,
     * a change to a paid state adds a line per order, and PrestaShop subtracts the lines
     * of the other orders from it.
     */
    private function addSplitOrderPayment(\Order $order, Payment $payment): void
    {
        foreach ($order->getOrderPaymentCollection() as $orderPayment) {
            if ($orderPayment->transaction_id === $payment->getId()) {
                return;
            }
        }

        $order->addOrderPayment($payment->getAmount() / 100, $this->getPaymentMethodDisplayName($payment), $payment->getId());
    }

    /**
     * The orders of the order's cart. PrestaShop makes one order per package, and one
     * payment pays them all.
     *
     * @return \Order[] the given order first
     */
    private function cartOrders(\Order $order): array
    {
        $rows = \Db::getInstance()->executeS(
            'SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . (int) $order->id_cart
            . ' AND `id_order` <> ' . (int) $order->id . ' ORDER BY `id_order` ASC',
            true,
            false
        );
        $orders = [$order];
        foreach ($rows ?: [] as $row) {
            $orders[] = new \Order((int) $row['id_order']);
        }

        return $orders;
    }

    /**
     * A payment changes the state of existing orders only when it is for their
     * combined total and their currency.
     *
     * @param \Order[] $orders the orders of one cart
     */
    private function paymentMatchesOrders(array $orders, $moneiPayment): bool
    {
        $order = $orders[0];
        $orderAmount = 0;
        foreach ($orders as $cartOrder) {
            $orderAmount += PaymentAmountMatcher::toMinorUnits((float) $cartOrder->total_paid_tax_incl);
        }
        $orderCurrency = (string) (new \Currency((int) $order->id_currency))->iso_code;

        if (PaymentAmountMatcher::matches(
            (int) $moneiPayment->getAmount(),
            (string) $moneiPayment->getCurrency(),
            $orderAmount,
            $orderCurrency,
            count($orders)
        )) {
            return true;
        }

        \Monei::logWarning('[MONEI] Payment does not match order, state not changed [order_id=' . $order->id
            . ', payment_id=' . $moneiPayment->getId()
            . ', payment_amount=' . $moneiPayment->getAmount()
            . ', payment_currency=' . $moneiPayment->getCurrency()
            . ', order_amount=' . $orderAmount
            . ', order_currency=' . $orderCurrency . ']');

        $this->moneiInstance->addOrderNote($order, '[MONEI] Payment ' . $moneiPayment->getId()
            . ' (' . $moneiPayment->getAmount() . ' ' . $moneiPayment->getCurrency() . ')'
            . ' does not match the order total (' . $orderAmount . ' ' . $orderCurrency . ').'
            . ' The order state was not changed.');

        return false;
    }

    public function updateOrderStateAfterRefund(int $orderId)
    {
        if ((int) \Configuration::get('MONEI_SWITCH_REFUNDS') === 0) {
            return;
        }

        $order = new \Order($orderId);

        // Get refunded amount in cents from MONEI
        $totalRefundedCents = $this->moneiService->getTotalRefundedByIdOrder($orderId);

        // Convert order total to cents for consistent comparison
        // Use round to avoid float precision issues
        $totalPaidCents = (int) round($order->getTotalPaid() * 100);

        if ($totalPaidCents > $totalRefundedCents) {
            $newState = \Configuration::get('MONEI_STATUS_PARTIALLY_REFUNDED');
            \Monei::logDebug('[MONEI] Order partially refunded [order_id=' . $orderId
                . ', total_paid_cents=' . $totalPaidCents
                . ', total_refunded_cents=' . $totalRefundedCents . ']');
            $order->setCurrentState($newState);
        } else {
            $newState = \Configuration::get('MONEI_STATUS_REFUNDED');
            \Monei::logDebug('[MONEI] Order fully refunded [order_id=' . $orderId
                . ', total_paid_cents=' . $totalPaidCents
                . ', total_refunded_cents=' . $totalRefundedCents . ']');
            $order->setCurrentState($newState);
        }
    }

    private function updateOrderPaymentTransactionId($order, $transactionId)
    {
        $orderPayment = $order->getOrderPaymentCollection();
        if (count($orderPayment) > 0) {
            $orderPayment[0]->transaction_id = $transactionId;
            $orderPayment[0]->save();
        }
    }

    public function updateOrderPaymentMethodName($order, $moneiPayment)
    {
        $paymentMethodName = $this->getPaymentMethodDisplayName($moneiPayment);
        // Update the order payment method name
        $order->payment = $paymentMethodName;
        $order->update();

        // Force update in database to ensure it's saved
        $updated = \Db::getInstance()->update(
            'orders',
            ['payment' => pSQL($paymentMethodName)],
            'id_order = ' . (int) $order->id
        );
        // Also update in order_payment table if exists
        $orderPayment = $order->getOrderPaymentCollection();
        if (count($orderPayment) > 0) {
            $orderPayment[0]->payment_method = $paymentMethodName;
            $orderPayment[0]->update();

            // Force update in database
            \Db::getInstance()->update(
                'order_payment',
                ['payment_method' => pSQL($paymentMethodName)],
                'order_reference = "' . pSQL($order->reference) . '"'
            );
        }
    }

    private function createNewOrder($cart, $customer, $orderStateId, $moneiPayment, string $agentVerdict)
    {
        // Prepare extra vars with payment details
        $extraVars = ['transaction_id' => $moneiPayment->getId()];

        $paymentMethod = $moneiPayment->getPaymentMethod();
        if ($paymentMethod) {
            $method = $paymentMethod->getMethod();

            if ($method === 'bizum' && $paymentMethod->getBizum()) {
                // Bizum payment
                $bizum = $paymentMethod->getBizum();
                if ($bizum->getPhoneNumber()) {
                    $last4 = substr($bizum->getPhoneNumber(), -4);
                    $extraVars['card_number'] = '••••' . $last4;
                    $extraVars['card_brand'] = 'Bizum';
                }
            } elseif ($method === 'card' && $paymentMethod->getCard()) {
                // Card payments (including Apple Pay, Google Pay)
                $card = $paymentMethod->getCard();

                if ($card->getLast4()) {
                    $extraVars['card_number'] = '•••• ' . $card->getLast4();
                }

                // Determine card brand or wallet type
                if ($card->getTokenizationMethod()) {
                    switch ($card->getTokenizationMethod()) {
                        case 'applePay':
                            $extraVars['card_brand'] = 'Apple Pay';

                            break;
                        case 'googlePay':
                            $extraVars['card_brand'] = 'Google Pay';

                            break;
                        default:
                            if ($card->getBrand()) {
                                $extraVars['card_brand'] = ucfirst(strtolower($card->getBrand()));
                            }

                            break;
                    }
                } elseif ($card->getBrand()) {
                    $extraVars['card_brand'] = ucfirst(strtolower($card->getBrand()));
                }

                // Card expiration
                if ($card->getExpiration()) {
                    // Convert timestamp to MM/YY format
                    $extraVars['card_expiration'] = date('m/y', $card->getExpiration());
                }

                // Cardholder name
                if ($card->getCardholderName()) {
                    $extraVars['card_holder'] = $card->getCardholderName();
                }
            }
        }

        // Store the MONEI order ID in context to use as PrestaShop order reference
        $context = \Context::getContext();
        $context->monei_order_reference = $moneiPayment->getOrderId();

        $this->withdrawInvalidCartRules($cart, $customer);
        $cartAmount = $this->moneiService->getCartAmount($cart->getSummaryDetails(null, true), (int) $cart->id_currency);
        $cartCurrency = (string) (new \Currency((int) $cart->id_currency))->iso_code;
        $paymentMatchesCart = PaymentAmountMatcher::matches(
            (int) $moneiPayment->getAmount(),
            (string) $moneiPayment->getCurrency(),
            (int) $cartAmount,
            $cartCurrency
        );

        if (!$paymentMatchesCart) {
            \Monei::logWarning('[MONEI] Payment does not match cart, creating order in failed state [cart_id=' . $cart->id
                . ', payment_id=' . $moneiPayment->getId()
                . ', payment_amount=' . $moneiPayment->getAmount()
                . ', payment_currency=' . $moneiPayment->getCurrency()
                . ', cart_amount=' . $cartAmount
                . ', cart_currency=' . $cartCurrency . ']');

            $orderStateId = (int) \Configuration::get('MONEI_STATUS_FAILED');
        }
        if ($agentVerdict === AgentOrder::VERDICT_REVIEW) {
            \Monei::logWarning('[MONEI] Agent checkout held for review, creating order in failed state [cart_id=' . $cart->id
                . ', payment_id=' . $moneiPayment->getId() . ']');

            $orderStateId = (int) \Configuration::get('MONEI_STATUS_FAILED');
        }

        \Monei::logDebug('[MONEI] Creating new order [cart_id=' . $cart->id
            . ', payment_id=' . $moneiPayment->getId()
            . ', amount=' . ($moneiPayment->getAmount() / 100)
            . ', currency=' . $cart->id_currency
            . ', payment_status=' . $moneiPayment->getStatus() . ']');

        $this->moneiInstance->validateOrder(
            $cart->id,
            $orderStateId,
            $moneiPayment->getAmount() / 100,
            $this->getPaymentMethodDisplayName($moneiPayment),
            '',
            $extraVars,
            $cart->id_currency,
            false,
            $customer->secure_key
        );

        $order = \Order::getByCartId($cart->id);

        if ($order && \Validate::isLoadedObject($order)) {
            \Monei::logDebug('[MONEI] Order created successfully [order_id=' . $order->id
                . ', reference=' . $order->reference . ']');

            if (!$paymentMatchesCart) {
                $this->moneiInstance->addOrderNote($order, '[MONEI] Payment ' . $moneiPayment->getId()
                    . ' (' . $moneiPayment->getAmount() . ' ' . $moneiPayment->getCurrency() . ')'
                    . ' does not match the cart total (' . $cartAmount . ' ' . $cartCurrency . ').'
                    . ' The order was created in the failed state.');
            }
            if ($agentVerdict === AgentOrder::VERDICT_REVIEW) {
                $this->moneiInstance->addOrderNote($order, '[MONEI] Payment ' . $moneiPayment->getId()
                    . ' succeeded while this agent checkout is held for review: an earlier payment did not match the order.'
                    . ' The order was created in the failed state. Check the payments before fulfillment and refund what is not needed.');
            }
        }

        return $order;
    }

    /**
     * Withdraw the cart rules that are no longer valid, such as one that expired after
     * the payment was created. validateOrder reads the cart total before it withdraws
     * them, so without this a payment at the old price gives a paid order. With a
     * withdrawn promo code and a customer, validateOrder also redirects and exits,
     * and no order is made.
     *
     * The context is the order cart's, as validateOrder sets it: checkValidity reads
     * the context customer and currency.
     */
    private function withdrawInvalidCartRules(\Cart $cart, \Customer $customer): void
    {
        $context = \Context::getContext();
        $context->cart = $cart;
        $context->customer = $customer;
        $context->currency = new \Currency((int) $cart->id_currency);
        \CartRule::autoRemoveFromCart($context);
        \Cart::resetStaticCache();
        \CartRule::resetStaticCache();
    }

    private function handlePostOrderCreation($redirectToConfirmationPage, $cart, $customer, $order)
    {
        if ($redirectToConfirmationPage) {
            // Use context link for proper URL generation in PS1.7
            $confirmationUrl = $this->context->link->getPageLink(
                'order-confirmation',
                null,
                null,
                [
                    'id_cart' => (int) $cart->id,
                    'id_module' => (int) $this->moneiInstance->id,
                    'id_order' => (int) $order->id,
                    'key' => $customer->secure_key,
                ]
            );

            \Tools::redirect($confirmationUrl);
        } else {
            header('HTTP/1.1 200 OK');
            echo '<h1>OK</h1>';
        }
    }

    /**
     * Get formatted payment method display name
     */
    private function getPaymentMethodDisplayName($moneiPayment)
    {
        $paymentMethodName = 'Card';

        $paymentMethod = $moneiPayment->getPaymentMethod();
        if (!$paymentMethod) {
            return $paymentMethodName;
        }

        // Build flattened data array using SDK methods
        $flattenedData = [
            'method' => $paymentMethod->getMethod(),
        ];

        // Handle card payments
        if ($paymentMethod->getMethod() === 'card' && $paymentMethod->getCard()) {
            $card = $paymentMethod->getCard();

            // Add card details
            if ($card->getLast4()) {
                $flattenedData['last4'] = $card->getLast4();
            }
            if ($card->getBrand()) {
                $flattenedData['brand'] = $card->getBrand();
            }
            if ($card->getType()) {
                $flattenedData['type'] = $card->getType();
            }
            if ($card->getExpiration()) {
                $flattenedData['expiration'] = $card->getExpiration();
            }
            if ($card->getCardholderName()) {
                $flattenedData['cardholderName'] = $card->getCardholderName();
            }

            // IMPORTANT: Check for tokenizationMethod for wallet payments
            if ($card->getTokenizationMethod()) {
                $flattenedData['tokenizationMethod'] = $card->getTokenizationMethod();
            }
        }
        // Handle Bizum payments
        elseif ($paymentMethod->getMethod() === 'bizum' && $paymentMethod->getBizum()) {
            $bizum = $paymentMethod->getBizum();
            if ($bizum->getPhoneNumber()) {
                $flattenedData['phoneNumber'] = $bizum->getPhoneNumber();
            }
        }
        // Handle PayPal payments
        elseif ($paymentMethod->getMethod() === 'paypal' && $paymentMethod->getPaypal()) {
            $paypal = $paymentMethod->getPaypal();
            if ($paypal->getEmail()) {
                $flattenedData['email'] = $paypal->getEmail();
            }
        }
        // Format the payment method display name
        if (!empty($flattenedData)) {
            $displayName = $this->paymentMethodFormatter->formatPaymentMethodDisplay($flattenedData);
            if ($displayName) {
                $paymentMethodName = $displayName;
            }
        }

        return $paymentMethodName;
    }

    /**
     * Flatten payment method data structure (like Magento does)
     */
    private function flattenPaymentMethodData($paymentMethodData)
    {
        $result = [];
        foreach ($paymentMethodData as $key => $value) {
            if (!is_array($value)) {
                $result[$key] = $value;

                continue;
            }

            // Special handling for method-specific data (card, paypal, bizum, etc.)
            if ($key === 'card' || $key === 'paypal' || $key === 'bizum') {
                // Flatten the nested payment method data
                foreach ($value as $nestedKey => $nestedValue) {
                    if (!is_array($nestedValue)) {
                        $result[$nestedKey] = $nestedValue;
                    }
                }
            } else {
                // For other arrays, try to flatten them
                foreach ($value as $nestedKey => $nestedValue) {
                    if (is_array($nestedValue)) {
                        foreach ($nestedValue as $deepKey => $deepValue) {
                            $result[$deepKey] = $deepValue;
                        }
                    } else {
                        $result[$nestedKey] = $nestedValue;
                    }
                }
            }
        }

        // No need to map tokenizationMethod as it's already in camelCase in the API response
        // But keep the mapping for other fields that might be in snake_case
        if (isset($result['cardholder_name'])) {
            $result['cardholderName'] = $result['cardholder_name'];
        }
        if (isset($result['cardholder_email'])) {
            $result['cardholderEmail'] = $result['cardholder_email'];
        }

        return $result;
    }

    /**
     * Update order payment details with card information
     *
     * @param \Order $order
     * @param Payment $moneiPayment
     */
    public function updateOrderPaymentDetails($order, $moneiPayment)
    {
        $orderPayment = $order->getOrderPaymentCollection();
        if (count($orderPayment) > 0) {
            $payment = $orderPayment[0];

            // Extract payment details using SDK methods
            $cardNumber = null;
            $cardBrand = null;
            $cardExpiration = null;
            $cardHolder = null;

            $paymentMethod = $moneiPayment->getPaymentMethod();
            if ($paymentMethod) {
                $method = $paymentMethod->getMethod();

                if ($method === 'bizum' && $paymentMethod->getBizum()) {
                    // Bizum payment
                    $cardBrand = 'Bizum';
                    $bizum = $paymentMethod->getBizum();
                    if ($bizum->getPhoneNumber()) {
                        $last4 = substr($bizum->getPhoneNumber(), -4);
                        $cardNumber = '••••' . $last4;
                    }
                } elseif ($method === 'card' && $paymentMethod->getCard()) {
                    // Card payments (including Apple Pay, Google Pay)
                    $card = $paymentMethod->getCard();

                    // Card number
                    if ($card->getLast4()) {
                        $cardNumber = '•••• ' . $card->getLast4();
                    }

                    // Determine card brand or wallet type
                    if ($card->getTokenizationMethod()) {
                        switch ($card->getTokenizationMethod()) {
                            case 'applePay':
                                $cardBrand = 'Apple Pay';

                                break;
                            case 'googlePay':
                                $cardBrand = 'Google Pay';

                                break;
                            default:
                                if ($card->getBrand()) {
                                    $cardBrand = ucfirst(strtolower($card->getBrand()));
                                }

                                break;
                        }
                    } elseif ($card->getBrand()) {
                        $cardBrand = ucfirst(strtolower($card->getBrand()));
                    }

                    // Expiration
                    if ($card->getExpiration()) {
                        $cardExpiration = date('m/y', $card->getExpiration());
                    }

                    // Cardholder
                    if ($card->getCardholderName()) {
                        $cardHolder = $card->getCardholderName();
                    }
                }
            }

            // Update the order payment object
            if ($cardNumber !== null) {
                $payment->card_number = $cardNumber;
            }
            if ($cardBrand !== null) {
                $payment->card_brand = $cardBrand;
            }
            if ($cardExpiration !== null) {
                $payment->card_expiration = $cardExpiration;
            }
            if ($cardHolder !== null) {
                $payment->card_holder = $cardHolder;
            }

            $payment->save();
        }
    }
}
