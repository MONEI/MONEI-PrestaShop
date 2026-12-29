<?php

namespace PsMonei\Service\Monei;

use Monei\ApiException;
use Monei\Model\Payment;
use Monei\ObjectSerializer;
use PsMonei\Exception\MoneiException;
use PsMonei\Repository\ConfigurationStoreInterface;
use PsMonei\Service\Agent\AgentOrder;

/**
 * Decides which payment a MONEI callback may process.
 *
 * - A v2 signature that verifies with the stored signing secret: the body's payment.
 * - Else, on a mode with a scoped key (mk_): the body gives only the payment id.
 *   The payment is fetched with the shop's key and checked against its
 *   monei2_payment row. So callbacks of orders made before the connect, after a
 *   rotation, or without v2 still settle, and a forged body changes nothing.
 *   An agent payment whose row a crash lost is fetched only when the body names
 *   its agent checkout, the checkout's orderRef and an attempt that may own it;
 *   the fetched payment must then belong to that checkout's cart.
 * - Else (a manual pk_ key): v1 with that key, then the payment is fetched with
 *   it, under the same quota. v1 does not check the timestamp, so a resent body
 *   would settle as it was.
 *
 * An agent payment is checked in the shop and the mode of its checkout, so a
 * payment in flight across a mode switch still settles.
 *
 * Pure: the store, the clock, the row and checkout lookups and the fetch are
 * injected, so the unit suite can load it.
 */
final class CallbackVerifier
{
    public const QUOTA_KEY = 'MONEI_CALLBACK_FETCH_ATTEMPTS';

    private const PAYMENT_QUOTA = 5;
    private const SHOP_QUOTA = 60;
    private const WINDOW = 60;
    /**
     * The statuses an unsigned callback may move a payment to, by the status stored
     * for it. Only statuses MONEI sends callbacks for (payments-service
     * handleCallback.ts), and only forward: a replay of a status already processed
     * changes nothing, such as a SUCCEEDED for an order the merchant cancelled since.
     * PAID_OUT counts as SUCCEEDED: its SUCCEEDED callback, or the payment row, can
     * be lost.
     */
    private const FORWARD = [
        '' => ['AUTHORIZED', 'SUCCEEDED', 'PAID_OUT', 'FAILED', 'CANCELED'],
        'PENDING' => ['AUTHORIZED', 'SUCCEEDED', 'PAID_OUT', 'FAILED', 'CANCELED'],
        'PENDING_PROCESSING' => ['AUTHORIZED', 'SUCCEEDED', 'PAID_OUT', 'FAILED', 'CANCELED'],
        'EXPIRED' => ['AUTHORIZED', 'SUCCEEDED', 'PAID_OUT', 'FAILED', 'CANCELED'],
        'FAILED' => ['AUTHORIZED', 'SUCCEEDED', 'PAID_OUT', 'CANCELED'],
        'CANCELED' => ['AUTHORIZED', 'SUCCEEDED', 'PAID_OUT', 'FAILED'],
        'AUTHORIZED' => ['SUCCEEDED', 'PAID_OUT', 'CANCELED'],
        'SUCCEEDED' => ['PAID_OUT'],
    ];

    private const ID_FORMAT = '/^[0-9a-f]{32,40}\z/i';
    /** An agent payment with no row is fetched only while its attempt may still be creating it. */
    private const AGENT_CLAIM_WINDOW = 7 * 86400;

    /** @var ConfigurationStoreInterface */
    private $store;
    /** @var int */
    private $idShopGroup;
    /** @var int */
    private $idShop;
    /** @var callable(): int */
    private $clock;
    /** @var callable(string): (array{idCart: int, orderId: string, status: string, monei: bool, paid: bool, idShopGroup: int, idShop: int}|null) The monei2_payment row of a payment id, the order and the shop of its cart */
    private $findPayment;
    /** @var callable(string, string): Payment Fetch a payment with an API key */
    private $fetch;
    /**
     * The bound order cart of an agent checkout, its shop, and its attempts by number;
     * paid and monei as findPayment.
     *
     * @var callable(string): (array{idCart: int, orderRef: string, mode: string, idShopGroup: int, idShop: int, paid: bool, monei: bool, attempts: array<int, array{state: string, startedAt: int, paymentId: string|null}>}|null)
     */
    private $findAgentCart;

    /**
     * @param int $idShopGroup The shop group the request came in on
     * @param int $idShop The shop the request came in on
     */
    public function __construct(ConfigurationStoreInterface $store, int $idShopGroup, int $idShop, callable $clock, callable $findPayment, callable $fetch, callable $findAgentCart)
    {
        $this->store = $store;
        $this->idShopGroup = $idShopGroup;
        $this->idShop = $idShop;
        $this->clock = $clock;
        $this->findPayment = $findPayment;
        $this->fetch = $fetch;
        $this->findAgentCart = $findAgentCart;
    }

    public function anyModeConnected(): bool
    {
        $scope = [$this->idShopGroup, $this->idShop];

        return self::isScopedKey($this->value(ConnectService::KEYS['live']['apiKey'], $scope))
            || self::isScopedKey($this->value(ConnectService::KEYS['test']['apiKey'], $scope));
    }

    /**
     * The payment to process, or null with the HTTP status to answer: 400 a malformed
     * callback, 401 a bad signature, 503 a failed fetch or a spent fetch quota, 200 a
     * payment that must not change the order.
     *
     * @param string $body Raw request body
     * @param string|null $signature MONEI-Signature header, null when absent
     *
     * @return array{status: int, payment: Payment|null, reason: string, detail?: string}
     */
    public function verify(string $body, ?string $signature): array
    {
        $data = json_decode($body);
        if (!$data instanceof \stdClass) {
            return self::refused(400, 'body');
        }
        $id = $data->id ?? null;
        $row = is_string($id) && preg_match(self::ID_FORMAT, $id) ? ($this->findPayment)($id) : null;
        $agent = $this->agentCart($data, $row);
        // The credentials of the shop that owns the payment: a payment of another shop
        // is never settled with the keys of the shop the request came in on.
        if ($row !== null) {
            $scope = [$row['idShopGroup'], $row['idShop']];
        } elseif ($agent !== null) {
            $scope = [$agent['idShopGroup'], $agent['idShop']];
        } else {
            $scope = [$this->idShopGroup, $this->idShop];
        }
        $isLive = $agent !== null ? $agent['mode'] === 'live' : $this->isLive($scope);
        $mode = self::modeOf($data, $isLive);
        $key = $this->value(ConnectService::KEYS[$mode]['apiKey'], $scope);
        $secret = $this->value(ConnectService::KEYS[$mode]['signingSecret'], $scope);

        if ($secret !== '' && $signature !== null && self::signatureValid($body, $signature, '', $secret)) {
            return self::otherMode($data, $isLive) ?? self::fromBody($data);
        }
        if (self::isScopedKey($key)) {
            return $this->fetched($signature, $data, $row, $agent, $key, $scope, $isLive);
        }
        // An empty key gives an HMAC that anyone can make.
        if ($key === '' || $signature === null || !self::signatureValid($body, $signature, $key, null)) {
            return self::refused(401, 'signature');
        }
        if (($refused = self::otherMode($data, $isLive)) !== null) {
            return $refused;
        }
        if (!is_string($id) || !preg_match(self::ID_FORMAT, $id)) {
            return self::refused(400, 'format');
        }
        if ($row !== null && !$row['monei']) {
            return self::refused(200, 'module');
        }

        // A replayed v1 body would otherwise fetch once per request.
        if (!$this->takeQuota($id, $scope)) {
            return self::refused(503, 'quota');
        }

        return $this->checkedFetch($id, $row, $key, $isLive);
    }

    /**
     * The agent checkout the body names, when its cart is the payment row's cart or
     * the payment has no row.
     *
     * @param array{idCart: int}|null $row
     *
     * @return array|null the findAgentCart row plus its checkoutId
     */
    private function agentCart(\stdClass $data, ?array $row): ?array
    {
        $checkoutId = isset($data->metadata) && $data->metadata instanceof \stdClass ? ($data->metadata->agentCheckoutId ?? null) : null;
        if (!is_string($checkoutId) || $checkoutId === '') {
            return null;
        }
        $cart = ($this->findAgentCart)($checkoutId);
        if ($cart === null || ($row !== null && $row['idCart'] !== $cart['idCart'])) {
            return null;
        }

        return $cart + ['checkoutId' => $checkoutId];
    }

    /**
     * A signed body must still be a callback of the shop's mode, or of its agent
     * checkout's mode: anyone with the test key can sign a test payment made for a
     * live cart.
     */
    private static function otherMode(\stdClass $data, bool $isLive): ?array
    {
        if (isset($data->livemode) && is_bool($data->livemode) && $data->livemode !== $isLive) {
            return self::refused(200, 'livemode');
        }

        return null;
    }

    /**
     * @param array{orderId: string, status: string, monei: bool, paid: bool, idShopGroup: int, idShop: int}|null $row
     * @param array|null $agent the agent checkout the body names
     * @param int[] $scope
     */
    private function fetched(
        ?string $signature,
        \stdClass $data,
        ?array $row,
        ?array $agent,
        #[\SensitiveParameter]
        string $key,
        array $scope,
        bool $isLive
    ): array {
        $id = $data->id ?? null;
        if (($signature !== null && !self::headerParses($signature))
            || !is_string($id) || !preg_match(self::ID_FORMAT, $id)) {
            return self::refused(400, 'format');
        }
        if ($row === null) {
            return $this->fetchedAgentPayment($data, $id, $agent, $key, $scope, $isLive);
        }
        // The cart was paid with another payment module.
        if (!$row['monei']) {
            return self::refused(200, 'module');
        }
        // Temporary: MONEI retries a 503.
        if (!$this->takeQuota($id, $scope)) {
            return self::refused(503, 'quota');
        }

        return $this->checkedFetch($id, $row, $key, $isLive);
    }

    /**
     * An agent payment whose monei2_payment row a crash lost. The body's claim is
     * checked before any quota is spent, so a known checkout id with made-up payment
     * ids cannot spend the shop's quota; the fetched payment must then belong to the
     * same cart and checkout.
     *
     * @param array|null $agent the agent checkout the body names
     * @param int[] $scope
     */
    private function fetchedAgentPayment(
        \stdClass $data,
        string $id,
        ?array $agent,
        #[\SensitiveParameter]
        string $key,
        array $scope,
        bool $isLive
    ): array {
        // Not a payment of this shop: nothing to retry.
        if ($agent === null || ($data->orderId ?? null) !== $agent['orderRef'] || !$this->mayOwn($agent, $data->metadata->attempt ?? null, $id)) {
            return self::refused(200, 'payment');
        }
        if (!$agent['monei']) {
            return self::refused(200, 'module');
        }
        if (!$this->takeQuota($id, $scope)) {
            return self::refused(503, 'quota');
        }

        $decision = $this->checkedFetch($id, ['orderId' => $agent['orderRef'], 'status' => '', 'paid' => $agent['paid']], $key, $isLive);
        if ($decision['payment'] === null) {
            return $decision;
        }
        $metadata = json_decode((string) json_encode($decision['payment']->getMetadata()), true);
        if (!is_array($metadata)
            || (string) ($metadata['cart_id'] ?? '') !== (string) $agent['idCart']
            || ($metadata['agentCheckoutId'] ?? null) !== $agent['checkoutId']) {
            return self::refused(200, 'agentCart');
        }

        return $decision;
    }

    /**
     * Whether the named attempt may have made this payment: it stored this payment
     * id, or its create may still be running or its outcome was lost.
     *
     * @param mixed $attempt the body's metadata attempt: an int, or a numeric string
     */
    private function mayOwn(array $agent, $attempt, string $paymentId): bool
    {
        $attempt = AgentOrder::attemptNumber($attempt);
        $row = $attempt === null ? null : ($agent['attempts'][$attempt] ?? null);
        if ($row === null) {
            return false;
        }

        return $row['paymentId'] === $paymentId
            || (in_array($row['state'], AgentOrder::OPEN_STATES, true) && $row['startedAt'] >= ($this->clock)() - self::AGENT_CLAIM_WINDOW);
    }

    /**
     * Fetch the payment and check it against its row. A v1 callback can come without
     * a row; it then has no order and no stored status yet.
     *
     * @param array{orderId: string, status: string, paid: bool}|null $row
     */
    private function checkedFetch(
        string $id,
        ?array $row,
        #[\SensitiveParameter]
        string $key,
        bool $isLive
    ): array {
        $row = $row ?? ['orderId' => '', 'status' => '', 'paid' => false];

        try {
            $payment = ($this->fetch)($key, $id);
        } catch (\InvalidArgumentException $e) {
            // A retry gets the same answer, so it is not a 503.
            return self::unknownValue($e->getMessage());
        } catch (\Throwable $e) {
            return self::refused(503, 'fetch');
        }

        if ($payment->getId() !== $id) {
            return self::refused(200, 'id');
        }
        if ($row['orderId'] !== '' && (string) $payment->getOrderId() !== $row['orderId']) {
            return self::refused(200, 'orderId');
        }
        if ((bool) $payment->getLivemode() !== $isLive) {
            return self::refused(200, 'livemode');
        }
        $status = $payment->getStatus();
        if (!KnownPaymentStatus::includes($status)) {
            return self::unknownValue(KnownPaymentStatus::describeUnknown($status));
        }
        if (!in_array($status, self::FORWARD[$row['status']] ?? [], true)) {
            return self::refused(200, 'notForward');
        }
        if ($row['paid'] && in_array($status, ['FAILED', 'CANCELED'], true)) {
            return self::refused(200, 'paid');
        }

        return self::accepted($payment);
    }

    /**
     * The mode the callback names, so each mode verifies with its own key or secret.
     */
    private static function modeOf(\stdClass $data, bool $isLive): string
    {
        if (isset($data->livemode) && is_bool($data->livemode)) {
            return $data->livemode ? 'live' : 'test';
        }

        return $isLive ? 'live' : 'test';
    }

    /**
     * @param int[] $scope
     */
    private function isLive(array $scope): bool
    {
        return (bool) $this->value('MONEI_PRODUCTION_MODE', $scope);
    }

    /**
     * Count a fetch attempt: at most 5 a minute per payment and 60 a minute per shop.
     */
    private function takeQuota(string $paymentId, array $scope): bool
    {
        $now = ($this->clock)();
        $recent = static function ($times) use ($now): array {
            return array_values(array_filter((array) $times, static function ($time) use ($now) {
                return is_int($time) && $now - $time < self::WINDOW;
            }));
        };

        $attempts = json_decode($this->value(self::QUOTA_KEY, $scope), true);
        $attempts = is_array($attempts) ? $attempts : [];
        $shop = $recent($attempts['shop'] ?? []);
        $payments = [];
        foreach ((array) ($attempts['payments'] ?? []) as $id => $times) {
            $times = $recent($times);
            if ($times) {
                $payments[$id] = $times;
            }
        }

        $payment = $payments[$paymentId] ?? [];
        if (count($payment) >= self::PAYMENT_QUOTA || count($shop) >= self::SHOP_QUOTA) {
            return false;
        }

        $shop[] = $now;
        $payment[] = $now;
        $payments[$paymentId] = $payment;
        $this->store->set(self::QUOTA_KEY, (string) json_encode(['shop' => $shop, 'payments' => $payments]), ...$scope);

        return true;
    }

    /**
     * @param int[] $scope Shop group and shop
     */
    private function value(string $key, array $scope): string
    {
        return $this->store->get($key, ...$scope);
    }

    private static function signatureValid(
        string $body,
        string $signature,
        #[\SensitiveParameter]
        string $key,
        #[\SensitiveParameter]
        ?string $secret
    ): bool {
        try {
            MoneiClientFactory::create($key, '')->verifySignature($body, $signature, $secret);

            return true;
        } catch (ApiException $e) {
            return false;
        } catch (MoneiException $e) {
            return false;
        }
    }

    /**
     * The SDK's reading of the header: comma-separated key=value elements, with a t.
     */
    private static function headerParses(string $signature): bool
    {
        $hasTimestamp = false;
        foreach (explode(',', $signature) as $element) {
            $pair = explode('=', $element, 2);
            if (count($pair) !== 2) {
                return false;
            }
            $hasTimestamp = $hasTimestamp || ($pair[0] === 't' && $pair[1] !== '');
        }

        return $hasTimestamp;
    }

    private static function isScopedKey(string $key): bool
    {
        return strpos($key, 'mk_') === 0;
    }

    private static function fromBody(\stdClass $data): array
    {
        try {
            $payment = ObjectSerializer::deserialize($data, '\Monei\Model\Payment');
        } catch (\InvalidArgumentException $e) {
            return self::unknownValue($e->getMessage());
        }
        if (!KnownPaymentStatus::includes($payment->getStatus())) {
            return self::unknownValue(KnownPaymentStatus::describeUnknown($payment->getStatus()));
        }

        return self::accepted($payment);
    }

    /**
     * A payment that this version cannot process: a status it does not know, or an
     * answer that the SDK cannot read.
     */
    private static function unknownValue(string $detail): array
    {
        return self::refused(200, 'unknownValue') + ['detail' => $detail];
    }

    private static function accepted(Payment $payment): array
    {
        return ['status' => 200, 'payment' => $payment, 'reason' => 'ok'];
    }

    private static function refused(int $status, string $reason): array
    {
        return ['status' => $status, 'payment' => null, 'reason' => $reason];
    }
}
