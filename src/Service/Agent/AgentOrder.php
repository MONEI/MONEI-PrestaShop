<?php

namespace PsMonei\Service\Agent;

use Monei\ApiException;
use PsMonei\Exception\MoneiException;
use PsMonei\Service\Monei\CreateRefusal;
use PsMonei\Service\Order\PaidOrderGuard;

/**
 * The agent.quote and agent.order state machine of shop contract v1.2, and the
 * check of an agent payment's callback against its attempt.
 *
 * Each checkout has one order cart, bound by its first order, and its orderRef
 * stays the same for every attempt. An attempt is reserved under a unique key
 * before its create, so one attempt sends at most one create. A new attempt starts
 * only when the latest earlier attempt that is neither blocked nor without a
 * payment is closed (v1.2.1 Closed attempt).
 *
 * Every answer is `{status, body}`: the HTTP status and the JSON body. Every 200
 * body has the key order of the v1.2 example answers.
 *
 * Pure: the shop and the attempt store are injected, so the unit suite can load it.
 */
final class AgentOrder
{
    /** rememberCallback() verdicts. */
    public const VERDICT_IGNORE = 'ignore';
    public const VERDICT_APPLY = 'apply';
    public const VERDICT_HOLD = 'hold';
    public const VERDICT_REVIEW = 'review';
    public const VERDICT_CANCELLED = 'cancelled';
    /** Attempt states whose create may still be running or whose outcome was lost. */
    public const OPEN_STATES = ['creating', 'unknown'];
    /** The LockService default wait. */
    public const CALLBACK_LOCK_WAIT = 10;

    private const SUPPORTED_CURRENCIES = ['EUR', 'USD', 'GBP', 'CHF', 'SEK', 'DKK', 'PLN'];
    /** A creating row answers in_flight for this long, then unknown. */
    private const CREATE_WINDOW = 40;
    /** MONEI's final lookup of an attempt with no payment comes this long after its start. */
    private const CLOSE_AFTER = 600;
    private const QUOTE_LOCK_WAIT = 1;
    private const ORDER_LOCK_WAIT = 4;
    private const SETTLED = ['FAILED', 'CANCELED', 'EXPIRED', 'REFUNDED', 'PARTIALLY_REFUNDED'];
    private const PAID = [...PaidOrderGuard::SUCCESS_STATUSES, 'AUTHORIZED'];

    /** @var AgentShopInterface */
    private $shop;
    /** @var AgentAttemptStoreInterface */
    private $store;
    /** @var callable(): int */
    private $clock;

    public function __construct(AgentShopInterface $shop, AgentAttemptStoreInterface $store, callable $clock)
    {
        $this->shop = $shop;
        $this->store = $store;
        $this->clock = $clock;
    }

    public static function isSupportedCurrency(string $iso): bool
    {
        return in_array($iso, self::SUPPORTED_CURRENCIES, true);
    }

    /**
     * The checkout lock, which the quote, the order and the callback of one
     * checkout share. 46 characters, so the `monei_` lock prefix keeps it within
     * MySQL's 64.
     */
    public static function callbackLockName(string $checkoutId): string
    {
        return 'agent_' . substr(hash('sha256', $checkoutId), 0, 40);
    }

    /**
     * MySQL before 5.7.5 and MariaDB before 10.0.2 release a held lock on the next
     * GET_LOCK, and the callback holds the checkout lock while the order code takes
     * its payment lock.
     *
     * @param string $serverVersion as SELECT VERSION() answers, e.g. "8.0.36-0ubuntu0.22.04.1"
     */
    public static function canNestLocks(string $serverVersion): bool
    {
        $isMariaDb = stripos($serverVersion, 'mariadb') !== false;
        // MariaDB's own version is the one before "-MariaDB"; a "5.5.5-" prefix comes first.
        if (!preg_match($isMariaDb ? '/(\d+\.\d+\.\d+)-MariaDB/i' : '/^(\d+\.\d+\.\d+)/', $serverVersion, $match)) {
            return false;
        }

        return version_compare($match[1], $isMariaDb ? '10.0.2' : '5.7.5', '>=');
    }

    /**
     * The lines fingerprint of an attempt: the sorted lines and the delivery option,
     * so two carriers at one price give two fingerprints.
     *
     * @param array<int, array{id: string, quantity: int}> $lines
     */
    public static function linesHash(array $lines, string $shippingMethod, string $shippingLabel): string
    {
        $parts = [];
        foreach ($lines as $line) {
            $parts[] = $line['id'] . ':' . $line['quantity'];
        }
        sort($parts, SORT_STRING);
        $shipping = $shippingMethod === '' ? '' : $shippingMethod . ':' . $shippingLabel;

        return hash('sha256', implode(',', $parts) . '|' . $shipping);
    }

    /**
     * @param array $request a verified agent.quote body that passed AgentRequest
     * @param string|null $mode the shop's mode, null when agent sales are off or not registered
     *
     * @return array{status: int, body: array}
     */
    public function quote(array $request, ?string $mode): array
    {
        if ($mode === null || $mode !== $request['mode']) {
            return self::answer(404, ['error' => 'mode']);
        }

        $quote = null;
        $isOtherShop = false;
        $isLocked = $this->shop->withLock(self::callbackLockName($request['agentCheckoutId']), self::QUOTE_LOCK_WAIT, function () use ($request, &$quote, &$isOtherShop) {
            $isOtherShop = $this->isOtherShopCheckout($this->store->checkout($request['agentCheckoutId']));
            if (!$isOtherShop) {
                $quote = $this->shop->priceQuote($request);
            }
        });
        if (!$isLocked) {
            return self::answer(503, ['error' => 'unavailable']);
        }
        if ($isOtherShop) {
            return self::answer(400, ['error' => 'request']);
        }
        if ($quote === null) {
            return self::answer(422, ['error' => 'amount']);
        }

        $isPriceChanged = !self::isSupportedCurrency($request['currency']) || $quote['currency'] !== $request['currency'];
        if ($isPriceChanged && !in_array('price_changed', array_column($quote['messages'], 'code'), true)) {
            $quote['messages'][] = ['code' => 'price_changed'];
        }

        return self::answer(200, $quote);
    }

    /**
     * @param array $request a verified agent.order body that passed AgentRequest
     * @param string|null $mode the shop's mode, null when agent sales are off or not registered
     *
     * @return array{status: int, body: array}
     */
    public function submit(array $request, ?string $mode): array
    {
        $checkoutId = $request['agentCheckoutId'];
        $attempt = $request['attempt'];

        $replay = $this->replay($checkoutId, $attempt, $request['mode']);
        if ($replay !== null) {
            return self::answer(200, $replay);
        }
        if ($mode === null || $mode !== $request['mode']) {
            return self::answer(200, ['error' => 'mode']);
        }
        if (!isset($request['sessionId']) && !isset($request['bizumPhone'])) {
            return self::answer(400, ['error' => 'request']);
        }

        $prepared = null;
        $isLocked = $this->shop->withLock(self::callbackLockName($checkoutId), self::ORDER_LOCK_WAIT, function () use ($request, &$prepared) {
            $prepared = $this->prepare($request);
        });
        if (!$isLocked) {
            return self::answer(503, ['error' => 'unavailable']);
        }
        if (!isset($prepared['built'])) {
            return $prepared;
        }

        return self::answer(200, $this->send($request, $prepared['built'], $prepared['orderRef']));
    }

    /**
     * Check a verified payment callback of an agent cart against its attempt, and
     * record the payment on the attempt. Run it under callbackLockName().
     *
     * @param array $payment {id, amount, currency, status, livemode, metadata: {cart_id, agentCheckoutId, attempt}}
     *
     * @return string what the callback does next:
     *                ignore: answer 200 and change nothing;
     *                apply: settle the payment as for any cart;
     *                hold: make no order, keep the payment row with no order, log a refund request and note an existing order;
     *                review: a success that must not pay: make the order in an error state with a note for staff;
     *                cancelled: keep the merchant-cancelled order as it is and add a refund note
     */
    public function rememberCallback(array $payment): string
    {
        $metadata = (array) ($payment['metadata'] ?? []);
        $checkoutId = $metadata['agentCheckoutId'] ?? null;
        $attempt = self::attemptNumber($metadata['attempt'] ?? null);
        $checkout = is_string($checkoutId) ? $this->store->checkout($checkoutId) : null;
        if ($checkout === null || $attempt === null || $checkout['idCart'] === null
            || ($checkout['mode'] === 'live') !== ($payment['livemode'] ?? null)
            || (string) ($metadata['cart_id'] ?? '') !== (string) $checkout['idCart']) {
            return self::VERDICT_IGNORE;
        }

        $row = $this->store->find($checkoutId, $attempt);
        $storedPaymentId = $row['result']['paymentId'] ?? null;
        if ($row === null || $row['amount'] !== ($payment['amount'] ?? null) || $row['currency'] !== ($payment['currency'] ?? null)
            || ($storedPaymentId !== null && $storedPaymentId !== ($payment['id'] ?? null))) {
            return self::VERDICT_IGNORE;
        }

        $verdict = $this->callbackVerdict($checkout, $row, $attempt, (string) ($payment['status'] ?? ''));
        $result = [
            'paymentId' => $payment['id'],
            'amount' => $payment['amount'],
            'currency' => $payment['currency'],
            'orderRef' => $checkout['orderRef'],
        ];
        if ($verdict === self::VERDICT_HOLD) {
            // Its replay then answers this payment with orderPaid false.
            if (empty($row['result']['held'])) {
                $this->store->finish($checkoutId, $attempt, 'finished', $result + ['held' => true], $row['state']);
            }
        } elseif (in_array($row['state'], self::OPEN_STATES, true)) {
            $this->store->finish($checkoutId, $attempt, 'finished', $result, $row['state']);
        }

        return $verdict;
    }

    private function callbackVerdict(array $checkout, array $row, int $attempt, string $status): string
    {
        // A payout (PAID_OUT) of a held payment stays held.
        if (!in_array($status, self::PAID, true)) {
            return self::VERDICT_APPLY;
        }

        $order = $this->shop->findOrder($checkout['idCart']);
        if ($order !== null && $order['isPaid']) {
            // PaidOrderGuard flags a second success for a refund.
            return self::VERDICT_APPLY;
        }
        if ($order !== null && $order['isCancelled']) {
            return self::VERDICT_CANCELLED;
        }

        $attempts = $this->store->attempts($checkout['checkoutId']);
        $isLatest = max(array_column($attempts, 'attempt')) === $attempt;
        // v1.2: an earlier AUTHORIZED payment holds the order. SALE never authorizes.
        if (!$isLatest && $status === 'AUTHORIZED') {
            return self::VERDICT_HOLD;
        }
        $live = $this->shop->liveLines($checkout['idCart']);
        $liveHash = self::linesHash($live['lines'], $live['shippingMethod'], $live['shippingLabel']);
        // linesHash() is never empty, so a row with no stored fingerprint holds. Also
        // the latest attempt: a later order call refused after its cart rebuild
        // leaves the cart with other lines and no newer attempt.
        if ($row['linesHash'] !== $liveHash) {
            return self::VERDICT_HOLD;
        }
        // The latest attempt's amount check is the order's own: a repriced cart
        // gives a held, unpaid order (test 16).
        if (!$isLatest && ($row['amount'] !== $live['amount'] || $row['currency'] !== $live['currency'])) {
            return self::VERDICT_HOLD;
        }

        return $order !== null || self::hasHeldAttempt($attempts) ? self::VERDICT_REVIEW : self::VERDICT_APPLY;
    }

    /**
     * @param mixed $value an int, or a numeric string from the payment metadata
     *
     * @return int|null null when it is not a positive attempt number
     */
    public static function attemptNumber($value): ?int
    {
        if (is_string($value) && preg_match('/^[0-9]+\z/', $value)) {
            $value = (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * The in-lock steps of v1.2 Order rules 3, 5-7 and Closed attempt, in the order
     * tests 22, 23, 26 and 28 need. Returns an answer, or the built create.
     */
    private function prepare(array $request): array
    {
        $checkoutId = $request['agentCheckoutId'];
        $attempt = $request['attempt'];

        if ($this->isOtherShopCheckout($this->store->checkout($checkoutId))) {
            return self::answer(400, ['error' => 'request']);
        }

        // A concurrent call may have reserved this attempt while this one waited.
        $replay = $this->replay($checkoutId, $attempt, $request['mode']);
        if ($replay !== null) {
            return self::answer(200, $replay);
        }

        $checkout = $this->store->checkout($checkoutId);
        if ($checkout !== null && $checkout['mode'] !== $request['mode']) {
            return self::answer(200, ['error' => 'mode']);
        }
        if ($checkout !== null && $checkout['idCart'] !== null) {
            $refusal = $this->earlierAttemptRefusal($checkout, $attempt);
            if ($refusal !== null) {
                return self::answer(200, $refusal);
            }
        }

        // The buyer accepted a quote in a shop currency that has changed since.
        if (!self::isSupportedCurrency($request['currency']) || !self::isSupportedCurrency($this->shop->shopCurrency())) {
            return self::answer(200, ['error' => 'total_changed']);
        }
        if (!$this->shop->isMethodEnabled(isset($request['sessionId']) ? 'card' : 'bizum')) {
            return self::answer(200, self::createFailed('method_unavailable', 'method_unavailable'));
        }

        $checkout = $this->store->bindCheckout($checkoutId, $request['mode']);
        $idCart = $checkout['idCart'];
        $orderRef = $checkout['orderRef'];
        if ($this->now() >= $request['submitBefore']) {
            return self::answer(200, self::refusal('unknown', $orderRef));
        }

        $this->shop->rebuildOrderCart($idCart, $request);
        $refusal = $this->priceRefusal($this->shop->price($idCart, $request), $request);
        if ($refusal !== null) {
            return self::answer(200, $refusal);
        }

        try {
            $built = $this->shop->buildPayment($idCart, $request);
        } catch (\Throwable $e) {
            return self::answer(503, ['error' => 'unavailable']);
        }
        if ($built['amount'] !== $request['expectedTotal'] || $built['currency'] !== $request['currency']) {
            return self::answer(200, ['error' => 'total_changed']);
        }

        $now = $this->now();
        if ($now >= $request['submitBefore']) {
            return self::answer(200, self::refusal('unknown', $orderRef));
        }

        $live = $this->shop->liveLines($idCart);
        $isReserved = $this->store->reserve($checkoutId, $attempt, [
            'amount' => $built['amount'],
            'currency' => $built['currency'],
            'linesHash' => self::linesHash($live['lines'], $live['shippingMethod'], $live['shippingLabel']),
            'startedAt' => $now,
        ]);
        if (!$isReserved) {
            return self::answer(200, $this->replay($checkoutId, $attempt, $request['mode']) ?? self::refusal('unknown', $orderRef));
        }

        return ['built' => $built, 'orderRef' => $orderRef];
    }

    /**
     * The earlier-attempt checks of a checkout whose order cart is bound.
     */
    private function earlierAttemptRefusal(array $checkout, int $attempt): ?array
    {
        $orderRef = $checkout['orderRef'];
        $order = $this->shop->findOrder($checkout['idCart']);
        if ($order !== null && $order['isPaid']) {
            return self::refusal('already_paid', $orderRef);
        }

        // Every attempt, so a later FAILED attempt cannot hide a held one.
        $attempts = $this->store->attempts($checkout['checkoutId']);
        if (($order !== null && !$order['isCancelled']) || self::hasHeldAttempt($attempts)) {
            return self::refusal('pending_processing', $orderRef);
        }

        if (max(array_column($attempts, 'attempt') ?: [0]) > $attempt) {
            return self::refusal('pending_processing', $orderRef);
        }

        // v1.2.1 Closed attempt: a blocked attempt, or one with no payment, says
        // nothing about the attempts before it.
        $earlier = null;
        $isBlocked = false;
        foreach (array_reverse($attempts) as $row) {
            if ($row['attempt'] >= $attempt) {
                continue;
            }
            if ($row['state'] !== 'blocked' && !$this->hasNoPayment($row)) {
                $earlier = $row;

                break;
            }
            $isBlocked = $isBlocked || $row['state'] === 'blocked';
        }
        if ($earlier === null && $isBlocked) {
            // MONEI saw a payment for this orderRef that the shop has no record of.
            return self::refusal('pending_processing', $orderRef);
        }
        if ($earlier !== null) {
            $code = $this->openAttemptCode($earlier);
            if ($code !== null) {
                return self::refusal($code, $orderRef);
            }
        }

        if ($order !== null && $order['isCancelled']) {
            return self::createFailed('order_cancelled', 'order_cancelled');
        }

        return null;
    }

    /**
     * The attempt sent no create, its create got create_failed, or it has no known
     * payment past the cutoff.
     */
    private function hasNoPayment(array $row): bool
    {
        $result = $row['result'] ?? [];
        if (in_array($row['state'], self::OPEN_STATES, true)) {
            return ($result['sent'] ?? true) === false || $this->now() >= $row['startedAt'] + self::CLOSE_AFTER;
        }

        return !isset($result['paymentId']) && ($result['error'] ?? null) === 'create_failed';
    }

    /**
     * @param array $row an attempt that is neither blocked nor without a payment
     *
     * @return string|null null when the attempt is closed, else already_paid or pending_processing
     */
    private function openAttemptCode(array $row): ?string
    {
        $paymentId = $row['result']['paymentId'] ?? null;
        if ($paymentId === null || in_array($row['state'], self::OPEN_STATES, true)) {
            return 'pending_processing';
        }

        try {
            $payment = $this->shop->fetchPayment($paymentId);
        } catch (\Throwable $e) {
            return 'pending_processing';
        }

        $status = (string) $payment->getStatus();
        if (in_array($status, self::PAID, true)) {
            return 'already_paid';
        }
        if (in_array($status, self::SETTLED, true)) {
            return null;
        }
        // Payments-service lets a new create replace an unconfirmed card payment.
        $nextAction = $payment->getNextAction();
        if ($status === 'PENDING' && $nextAction !== null && $nextAction->getType() === 'CONFIRM') {
            return null;
        }

        return 'pending_processing';
    }

    private function priceRefusal(?array $quote, array $request): ?array
    {
        if ($quote === null) {
            return ['error' => 'total_changed'];
        }

        $codes = array_column($quote['messages'], 'code');
        if (array_intersect($codes, ['out_of_stock', 'not_found'])) {
            return ['error' => 'out_of_stock'];
        }

        // A physical cart needs one of its own options: core silently picks another
        // carrier when the stored one is not valid.
        $options = array_column($quote['shippingOptions'], 'id');
        $selected = $request['selectedShipping'] ?? null;
        if (in_array('no_shipping', $codes, true) || ($options && !in_array($selected, $options, true))) {
            return ['error' => 'total_changed'];
        }

        if ($quote['totals']['total'] !== $request['expectedTotal'] || $quote['currency'] !== $request['currency']) {
            return ['error' => 'total_changed'];
        }

        return null;
    }

    /**
     * Send the reserved create, outside the lock, and store its outcome.
     */
    private function send(array $request, array $built, string $orderRef): array
    {
        $checkoutId = $request['agentCheckoutId'];
        $attempt = $request['attempt'];

        if ($this->now() >= $request['submitBefore']) {
            $result = self::refusal('unknown', $orderRef) + ['sent' => false];
        } else {
            $result = $this->create($built, $orderRef);
        }

        $error = $result['error'] ?? null;
        $state = 'finished';
        if ($error === 'unknown') {
            $state = 'unknown';
        } elseif ($error === 'already_paid' || $error === 'pending_processing') {
            $state = 'blocked';
        }
        $this->store->finish($checkoutId, $attempt, $state, $result, 'creating');

        // A fast callback can settle the attempt before the create answer is stored.
        $row = $this->store->find($checkoutId, $attempt);
        $checkout = $this->store->checkout($checkoutId);
        if ($row !== null && $checkout !== null && $row['state'] === 'finished') {
            return $this->replayRow($row, $checkout);
        }

        return self::withoutInternals($result);
    }

    private function create(array $built, string $orderRef): array
    {
        try {
            $payment = $this->shop->sendPayment($built);
        } catch (ApiException $e) {
            return self::createError($e, $orderRef);
        } catch (MoneiException $e) {
            return self::refusal('unknown', $orderRef) + ['sent' => false];
        } catch (\Throwable $e) {
            return self::refusal('unknown', $orderRef);
        }

        if (!$payment->getId()) {
            return self::refusal('unknown', $orderRef);
        }

        return [
            'paymentId' => $payment->getId(),
            'amount' => $payment->getAmount(),
            'currency' => $payment->getCurrency(),
            'orderRef' => $orderRef,
        ];
    }

    /**
     * The v1.2 Errors map of a create that MONEI refused or did not answer.
     */
    private static function createError(ApiException $e, string $orderRef): array
    {
        $status = (int) $e->getCode();
        if (!CreateRefusal::isRefusedStatus($status)) {
            return self::refusal('unknown', $orderRef);
        }

        $raw = $e->getResponseBody();
        $body = is_string($raw) ? json_decode($raw, true) : json_decode((string) json_encode($raw), true);
        $body = is_array($body) ? $body : [];

        $message = is_string($body['message'] ?? null) ? strtolower($body['message']) : '';
        if (preg_match('/has already been (?:paid|authorized)\b/', $message)) {
            return self::refusal('already_paid', $orderRef);
        }
        if (strpos($message, 'is pending processing') !== false) {
            return self::refusal('pending_processing', $orderRef);
        }

        $code = is_string($body['status'] ?? null) && $body['status'] !== '' ? $body['status'] : (string) $status;

        return self::createFailed($code, (string) $status);
    }

    /**
     * A checkout id and its lock are shared by every shop of an install: another
     * shop's checkout is refused as a bad request, before any of its data is
     * answered or changed.
     */
    private function isOtherShopCheckout(?array $checkout): bool
    {
        return $checkout !== null && $checkout['idShop'] !== $this->shop->shopId();
    }

    /**
     * The stored answer of an attempt, or null when it has none to replay.
     */
    private function replay(string $checkoutId, int $attempt, string $mode): ?array
    {
        $row = $this->store->find($checkoutId, $attempt);
        if ($row === null) {
            return null;
        }

        $checkout = $this->store->checkout($checkoutId);
        // prepare() refuses it under the checkout lock.
        if ($this->isOtherShopCheckout($checkout)) {
            return null;
        }
        if ($checkout === null || $checkout['mode'] !== $mode) {
            return ['error' => 'mode'];
        }
        // A blocked attempt retries its create on the same reservation.
        if ($row['state'] === 'blocked') {
            return null;
        }
        if ($row['state'] === 'creating') {
            return self::refusal($this->now() < $row['startedAt'] + self::CREATE_WINDOW ? 'in_flight' : 'unknown', $checkout['orderRef']);
        }

        return $this->replayRow($row, $checkout);
    }

    /**
     * A stored answer, with orderPaid and orderUrl by the v1.2 replay rule.
     */
    private function replayRow(array $row, array $checkout): array
    {
        $result = $row['result'] ?? self::refusal('unknown', $checkout['orderRef']);
        $answer = self::withoutInternals($result);
        if (!isset($answer['paymentId'])) {
            return $answer;
        }

        $order = $this->shop->findOrder($checkout['idCart']);
        if ($order !== null) {
            $answer['orderPaid'] = $order['isPaid'] && ($order['paymentId'] === null || $order['paymentId'] === $answer['paymentId']);
            $answer['orderUrl'] = $order['url'];
        } elseif (!empty($result['held'])) {
            $answer['orderPaid'] = false;
        }

        return $answer;
    }

    private static function hasHeldAttempt(array $attempts): bool
    {
        foreach ($attempts as $row) {
            if (!empty($row['result']['held'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored result less the fields only the shop reads.
     */
    private static function withoutInternals(array $result): array
    {
        unset($result['sent'], $result['held']);

        return $result;
    }

    private static function refusal(string $code, string $orderRef): array
    {
        return ['error' => $code, 'orderRef' => $orderRef];
    }

    private static function createFailed(string $code, string $statusCode): array
    {
        return ['error' => 'create_failed', 'code' => $code, 'statusCode' => $statusCode];
    }

    private static function answer(int $status, array $body): array
    {
        return ['status' => $status, 'body' => $body];
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
