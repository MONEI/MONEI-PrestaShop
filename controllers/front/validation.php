<?php

use Monei\Model\Payment;
use PsMonei\Repository\ConfigurationStore;
use PsMonei\Service\Agent\AgentOrder;
use PsMonei\Service\Monei\CallbackVerifier;
use PsMonei\Service\Monei\MoneiClientFactory;
use PsMonei\Service\Monei\MoneiService;

if (!defined('_PS_VERSION_')) {
    exit;
}

class MoneiValidationModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        // If the module is not active anymore, no need to process anything.
        if (!$this->module->active) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Service Unavailable';
            exit;
        }

        // Enforce POST-only webhook endpoint
        if (Tools::strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Method Not Allowed';
            exit;
        }

        $verifier = $this->callbackVerifier();

        // A shop with a scoped key verifies a callback without the header by fetching the payment.
        if (!isset($_SERVER['HTTP_MONEI_SIGNATURE']) && !$verifier->anyModeConnected()) {
            Monei::logWarning('[MONEI] Missing webhook signature header');
            http_response_code(401);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Unauthorized';
            exit;
        }

        $requestBody = (string) Tools::file_get_contents('php://input');
        $signature = isset($_SERVER['HTTP_MONEI_SIGNATURE']) ? (string) $_SERVER['HTTP_MONEI_SIGNATURE'] : null;
        $decision = $verifier->verify($requestBody, $signature);

        if ($decision['payment'] === null) {
            if ($decision['status'] === 401) {
                Monei::logError('[MONEI] Webhook signature verification failed');
            } else {
                Monei::logWarning('[MONEI] Webhook not processed [reason=' . $decision['reason']
                    . (isset($decision['detail']) ? ', detail=' . $decision['detail'] : '') . ']');
            }

            http_response_code($decision['status']);
            header('Content-Type: text/plain; charset=utf-8');
            echo [200 => 'OK', 401 => 'Unauthorized'][$decision['status']] ?? 'Not processed';
            exit;
        }

        // Only the payment the verifier returns is processed, never the request body.
        $payment = $decision['payment'];

        try {
            // An allowlist: a payment also holds customer and card data.
            Monei::logDebug('[MONEI] Webhook received [payment_id=' . $payment->getId()
                . ', order_id=' . $payment->getOrderId()
                . ', status=' . $payment->getStatus()
                . ', status_code=' . $payment->getStatusCode()
                . ', amount=' . $payment->getAmount()
                . ', currency=' . $payment->getCurrency()
                . ', livemode=' . ($payment->getLivemode() ? '1' : '0') . ']');

            $checkoutId = self::agentCheckoutId($payment);
            $isSettled = $checkoutId === null
                ? Monei::getService('service.order')->createOrUpdateOrder($payment->getId(), false, $payment)
                : $this->settleAgentPayment($payment, $checkoutId);
            if (!$isSettled) {
                // Temporary: MONEI retries a 503.
                Monei::logWarning('[MONEI] Webhook not processed [reason=lock, payment_id=' . $payment->getId() . ']');
                http_response_code(503);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Service Unavailable';
                exit;
            }

            Monei::logDebug('[MONEI] Webhook processed successfully [payment_id=' . $payment->getId() . ']');

            // Success response
            http_response_code(200);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'OK';
        } catch (Exception $e) {
            Monei::logError('[MONEI] Webhook processing error: ' . $e->getMessage());

            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Bad Request';
        }

        exit;
    }

    /**
     * An agent payment settles under its checkout lock, which the agent order route
     * also takes: a late failure of one attempt cannot read the order as unpaid
     * while another attempt's success is paying it.
     *
     * @return bool false when the checkout lock or the payment lock was not taken:
     *              the order is not settled, and MONEI retries the 503
     */
    private function settleAgentPayment(Payment $payment, string $checkoutId): bool
    {
        $shop = $this->module->agentShop();
        $store = $shop->store();
        $orders = new AgentOrder($shop, $store, 'time');
        $isSettled = true;

        $isLocked = $shop->withLock(AgentOrder::callbackLockName($checkoutId), AgentOrder::CALLBACK_LOCK_WAIT, function () use ($payment, $checkoutId, $store, $shop, $orders, &$isSettled) {
            $fields = [
                'id' => $payment->getId(),
                'amount' => $payment->getAmount(),
                'currency' => $payment->getCurrency(),
                'status' => $payment->getStatus(),
                'livemode' => $payment->getLivemode(),
                'metadata' => (array) $payment->getMetadata(),
            ];
            // A retried callback gets the same verdict: the refund log and the note are written once.
            $number = AgentOrder::attemptNumber($fields['metadata']['attempt'] ?? null);
            $attempt = $number === null ? null : $store->find($checkoutId, $number);
            $wasHeld = !empty($attempt['result']['held']);

            $verdict = $orders->rememberCallback($fields);
            if ($verdict === AgentOrder::VERDICT_IGNORE) {
                Monei::logWarning('[MONEI] Agent webhook not applied: the payment does not match its checkout attempt [payment_id='
                    . $payment->getId() . ', checkout=' . $checkoutId . ']');

                return;
            }

            $idCart = (int) $store->checkout($checkoutId)['idCart'];
            if ($verdict === AgentOrder::VERDICT_HOLD) {
                $this->holdAgentPayment($payment, $idCart, !$wasHeld);

                return;
            }

            $hadOrder = $shop->findOrder($idCart) !== null;
            $shop->useOrderCart($idCart);
            // The buyer's return holds the payment lock while it refuses an agent payment.
            if (!Monei::getService('service.order')->createOrUpdateOrder($payment->getId(), false, $payment, $verdict)) {
                $isSettled = false;

                return;
            }
            if (!$hadOrder) {
                $this->noteMissingIdNumber($idCart);
            }
        });

        return $isLocked && $isSettled;
    }

    /**
     * A new agent order with an address whose country asks for an ID number the
     * agent did not send (AddressWithoutIdNumber): tell staff.
     */
    private function noteMissingIdNumber(int $idCart): void
    {
        $rows = Db::getInstance()->executeS(
            'SELECT o.`id_order`, IF(a.`id_address` = o.`id_address_delivery`, \'delivery\', \'invoice\') AS `type`, a.`id_country`, a.`dni`'
            . ' FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' JOIN `' . _DB_PREFIX_ . 'address` a ON a.`id_address` IN (o.`id_address_delivery`, o.`id_address_invoice`)'
            . ' WHERE o.`id_order` = (SELECT MIN(`id_order`) FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . $idCart . ')'
            . ' ORDER BY `type` ASC',
            true,
            false
        );
        $missing = [];
        foreach ($rows ?: [] as $row) {
            if (trim((string) $row['dni']) === '' && Address::dniRequired((int) $row['id_country'])) {
                $missing[] = $row['type'];
            }
        }
        if ($missing) {
            $this->module->addOrderNote(new Order((int) $rows[0]['id_order']), '[MONEI] The AI agent sent no ID number (DNI/NIF) for the '
                . implode(' and ', $missing) . (count($missing) > 1 ? ' addresses' : ' address') . '. Ask the buyer for it if you need it.');
        }
    }

    /**
     * An earlier attempt's success that does not match the order: no order is made
     * or paid. Its payment row is kept with no order, and staff are asked to refund it.
     */
    private function holdAgentPayment(Payment $payment, int $idCart, bool $isFirst): void
    {
        if ($isFirst) {
            Monei::logError('[MONEI] Agent payment held: it succeeded for an earlier checkout attempt that does not match the order. Refund it [payment_id='
                . $payment->getId() . ', cart_id=' . $idCart . ']');
            $order = Order::getByCartId($idCart);
            if (Validate::isLoadedObject($order)) {
                $this->module->addOrderNote($order, '[MONEI] Payment ' . $payment->getId()
                    . ' succeeded for an earlier checkout attempt that does not match this order. It does not pay the order. Refund it.');
            }
        }

        Monei::getService('service.monei')->saveMoneiPayment($payment);
    }

    private static function agentCheckoutId(Payment $payment): ?string
    {
        $checkoutId = ((array) $payment->getMetadata())['agentCheckoutId'] ?? null;

        return is_string($checkoutId) && $checkoutId !== '' ? $checkoutId : null;
    }

    private function callbackVerifier(): CallbackVerifier
    {
        return new CallbackVerifier(
            new ConfigurationStore(),
            (int) Shop::getContextShopGroupID(true),
            (int) Shop::getContextShopID(true),
            'time',
            function (string $paymentId): ?array {
                $row = Db::getInstance()->getRow(
                    'SELECT p.`id_cart`, p.`id_order_monei`, p.`status`, c.`id_shop_group`, c.`id_shop`'
                    . ' FROM `' . _DB_PREFIX_ . 'monei2_payment` p'
                    . ' LEFT JOIN `' . _DB_PREFIX_ . 'cart` c ON c.`id_cart` = p.`id_cart`'
                    . ' WHERE p.`id_payment` = \'' . pSQL($paymentId) . '\'',
                    false
                );
                if (!$row) {
                    return null;
                }

                return [
                    'idCart' => (int) $row['id_cart'],
                    'orderId' => (string) $row['id_order_monei'],
                    'status' => (string) $row['status'],
                    'idShopGroup' => (int) $row['id_shop_group'],
                    'idShop' => (int) $row['id_shop'],
                ] + $this->cartOrder((int) $row['id_cart']);
            },
            static function (
                #[SensitiveParameter]
                string $apiKey,
                string $paymentId
            ) {
                return MoneiClientFactory::create($apiKey, MoneiService::getUserAgent())->payments->get($paymentId);
            },
            function (string $checkoutId): ?array {
                $store = $this->module->agentShop()->store();
                $checkout = $store->checkout($checkoutId);
                if ($checkout === null || $checkout['idCart'] === null) {
                    return null;
                }
                $cart = new Cart($checkout['idCart']);
                $attempts = [];
                foreach ($store->attempts($checkoutId) as $attempt) {
                    $attempts[$attempt['attempt']] = [
                        'state' => $attempt['state'],
                        'startedAt' => $attempt['startedAt'],
                        'paymentId' => $attempt['result']['paymentId'] ?? null,
                    ];
                }

                return [
                    'idCart' => $checkout['idCart'],
                    'orderRef' => (string) $checkout['orderRef'],
                    'mode' => $checkout['mode'],
                    'idShopGroup' => (int) $cart->id_shop_group,
                    'idShop' => (int) $cart->id_shop,
                    'attempts' => $attempts,
                ] + $this->cartOrder($checkout['idCart']);
            }
        );
    }

    /**
     * @return array{monei: bool, paid: bool} monei: the cart has no order, or an
     *                                        order of this module; paid: its order was paid
     */
    private function cartOrder(int $idCart): array
    {
        $idOrder = (int) Order::getIdByCartId($idCart);
        $order = $idOrder ? new Order($idOrder) : null;

        return [
            'monei' => $order === null || $order->module === $this->module->name,
            'paid' => $order !== null && $order->hasBeenPaid() > 0,
        ];
    }
}
