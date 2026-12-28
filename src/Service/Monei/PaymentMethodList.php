<?php

namespace PsMonei\Service\Monei;

use PsMonei\Repository\PaymentMethodStoreInterface;

/**
 * The payment methods and card brands that are on in MONEI for an API key.
 *
 * The checkout reads a stored list, one entry per key. One request asks MONEI again
 * every 5 minutes, and the last good list survives an outage for 1 hour. The refresh
 * button, and a settings save that changes a credential or a method switch, always ask.
 *
 * No public method throws: a failure here never reaches the checkout or a settings
 * save. Give a key that is not empty.
 *
 * Pure: the store, the HTTP call, the clock and the log are injected, so the unit
 * suite can load it. One instance serves one page request.
 */
final class PaymentMethodList
{
    public const METHODS = 'methods';
    public const NONE = 'none';
    public const KEY_REJECTED = 'key_rejected';
    public const NO_ANSWER = 'no_answer';

    private const EMPTY_LIST = ['methods' => [], 'cardBrands' => []];

    /** How long the last good list can be shown, in seconds. */
    private const USABLE_FOR = 3600;
    /** A request that died during its call blocks the others for this time only. */
    private const CLAIM_FOR = 30;

    private const WAIT_AFTER_ANSWER = 300;
    /** Shorter than at the checkout: MONEI can repeat an old list just after a change. */
    private const WAIT_AFTER_ASK = 60;
    private const WAIT_AFTER_NO_ANSWER = 30;
    private const WAIT_AFTER_REJECTED_KEY = 300;
    private const WAIT_AFTER_REJECTED_KEY_WITHOUT_LIST = 3600;

    /** @var PaymentMethodStoreInterface */
    private $store;
    /** @var callable(string): array{status: int, body: string} */
    private $fetch;
    /** @var callable(): int */
    private $clock;
    /** @var callable(string): void */
    private $logWarning;
    /** @var array<string, array{methods: string[], cardBrands: string[]}> What forCheckout() returned, by key hash */
    private $checkoutLists = [];

    /**
     * @param callable(string): array{status: int, body: string} $fetch asks MONEI with an API key; throws on a network error
     * @param callable(): int $clock Unix seconds
     * @param callable(string): void $logWarning
     */
    public function __construct(PaymentMethodStoreInterface $store, callable $fetch, callable $clock, callable $logWarning)
    {
        $this->store = $store;
        $this->fetch = $fetch;
        $this->clock = $clock;
        $this->logWarning = $logWarning;
    }

    /**
     * The checkout: the stored list, refreshed when it is due.
     *
     * @return array{methods: string[], cardBrands: string[]}
     */
    public function forCheckout(
        #[\SensitiveParameter]
        string $apiKey
    ): array {
        $keyHash = $this->hashKey($apiKey);
        if (!isset($this->checkoutLists[$keyHash])) {
            $this->checkoutLists[$keyHash] = $this->readOrRefresh($apiKey, $keyHash);
        }

        return $this->checkoutLists[$keyHash];
    }

    /**
     * The refresh button: always calls MONEI and stores a fresh answer. A failure
     * changes nothing in the entry.
     *
     * @return array{result: string, methods: string[], accountId: ?string}
     */
    public function ask(
        #[\SensitiveParameter]
        string $apiKey
    ): array {
        $answer = $this->callMonei($apiKey);
        if (!$this->isFailure($answer['result'])) {
            $this->saveAnswer($this->hashKey($apiKey), $answer, self::WAIT_AFTER_ASK);
        }

        return $this->describeAnswer($answer);
    }

    /**
     * A settings save: as ask(), and a failure makes the entry due now.
     *
     * @return array{result: string, methods: string[], accountId: ?string}
     */
    public function askOnSave(
        #[\SensitiveParameter]
        string $apiKey
    ): array {
        $answer = $this->callMonei($apiKey);
        if ($this->isFailure($answer['result'])) {
            $this->saveFailure($this->hashKey($apiKey), $answer, 0);
        } else {
            $this->saveAnswer($this->hashKey($apiKey), $answer, self::WAIT_AFTER_ASK);
        }

        return $this->describeAnswer($answer);
    }

    /**
     * Whether MONEI rejected the key at the last stored call. Makes no call.
     */
    public function isKeyRejected(
        #[\SensitiveParameter]
        string $apiKey
    ): bool {
        $entry = $this->findEntry($this->hashKey($apiKey));

        return $entry !== null && $entry['result'] === self::KEY_REJECTED;
    }

    /**
     * The result of one answer from MONEI: one of the class constants.
     */
    public static function classify(int $status, string $body): string
    {
        if ($status === 200) {
            $methods = json_decode($body)->paymentMethods ?? null;
            if (!is_array($methods)) {
                return self::NO_ANSWER;
            }

            return $methods ? self::METHODS : self::NONE;
        }
        // MONEI answers 400 when the account has no payment method.
        if ($status === 400) {
            return self::NONE;
        }

        return $status === 401 || $status === 403 ? self::KEY_REJECTED : self::NO_ANSWER;
    }

    private function readOrRefresh(
        #[\SensitiveParameter]
        string $apiKey,
        string $keyHash
    ): array {
        $now = ($this->clock)();
        $entry = $this->findEntry($keyHash);
        $list = $this->getUsableList($entry, $now);

        // "methods" without a usable list is a claim that outlived the hour: ask MONEI.
        if ($entry !== null && $entry['nextCallAt'] > $now && ($list !== null || $entry['result'] !== self::METHODS)) {
            return $list ?? self::EMPTY_LIST;
        }
        if ($list !== null && !$this->claimCall($keyHash, $now)) {
            return $list;
        }

        $answer = $this->callMonei($apiKey);
        if (!$this->isFailure($answer['result'])) {
            $this->saveAnswer($keyHash, $answer, self::WAIT_AFTER_ANSWER);

            return $answer['list'];
        }

        // Another request may have stored a newer answer during the call.
        $list = $this->getUsableList($this->findEntry($keyHash) ?? $entry, $answer['endedAt']);
        if ($answer['result'] === self::NO_ANSWER) {
            $wait = self::WAIT_AFTER_NO_ANSWER;
        } else {
            $wait = $list !== null ? self::WAIT_AFTER_REJECTED_KEY : self::WAIT_AFTER_REJECTED_KEY_WITHOUT_LIST;
        }
        $this->saveFailure($keyHash, $answer, $answer['endedAt'] + $wait);

        return $list ?? self::EMPTY_LIST;
    }

    /**
     * @return array{result: string, list: array, accountId: ?string, startedAt: int, endedAt: int}
     */
    private function callMonei(
        #[\SensitiveParameter]
        string $apiKey
    ): array {
        $result = self::NO_ANSWER;
        $data = null;
        $startedAt = ($this->clock)();

        try {
            $response = ($this->fetch)($apiKey);
            $result = self::classify($response['status'], $response['body']);
            $data = json_decode($response['body']);
            if ($this->isFailure($result)) {
                $this->warn('Get payment methods failed [status=' . $response['status'] . ']');
            }
        } catch (\Throwable $e) {
            $this->warnOfException('Get payment methods', $e);
        }

        return [
            'result' => $result,
            'list' => $result !== self::METHODS ? self::EMPTY_LIST : [
                'methods' => $this->keepStrings($data->paymentMethods ?? null),
                'cardBrands' => $this->keepStrings($data->metadata->card->brands ?? null),
            ],
            'accountId' => is_string($data->accountId ?? null) ? $data->accountId : null,
            'startedAt' => $startedAt,
            'endedAt' => ($this->clock)(),
        ];
    }

    private function isFailure(string $result): bool
    {
        return $result === self::KEY_REJECTED || $result === self::NO_ANSWER;
    }

    private function describeAnswer(array $answer): array
    {
        return [
            'result' => $answer['result'],
            'methods' => $answer['list']['methods'],
            'accountId' => $answer['accountId'],
        ];
    }

    /**
     * @param mixed $values
     *
     * @return string[]
     */
    private function keepStrings($values): array
    {
        return is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }

    private function getUsableList(?array $entry, int $now): ?array
    {
        return $entry !== null && $now - $entry['answeredAt'] < self::USABLE_FOR ? $entry['list'] : null;
    }

    private function hashKey(
        #[\SensitiveParameter]
        string $apiKey
    ): string {
        return hash('sha256', $apiKey);
    }

    private function findEntry(string $keyHash): ?array
    {
        try {
            return $this->store->find($keyHash);
        } catch (\Throwable $e) {
            $this->warnOfException('Read the stored payment methods', $e);

            return null;
        }
    }

    private function claimCall(string $keyHash, int $now): bool
    {
        try {
            return $this->store->claim($keyHash, $now, $now + self::CLAIM_FOR);
        } catch (\Throwable $e) {
            $this->warnOfException('Claim the payment methods call', $e);

            return false;
        }
    }

    private function saveAnswer(string $keyHash, array $answer, int $wait): void
    {
        $list = $answer['result'] === self::METHODS ? $answer['list'] : null;

        try {
            $this->store->saveAnswer($keyHash, $answer['result'], $list, $answer['startedAt'], $answer['endedAt'] + $wait);
        } catch (\Throwable $e) {
            $this->warnOfException('Store the payment methods', $e);
        }
    }

    private function saveFailure(string $keyHash, array $answer, int $nextCallAt): void
    {
        try {
            $this->store->saveFailure($keyHash, $answer['result'], $answer['startedAt'], $nextCallAt);
        } catch (\Throwable $e) {
            $this->warnOfException('Store the failed payment methods call', $e);
        }
    }

    /**
     * ⚠️ Log only the class and the code of the exception.
     */
    private function warnOfException(string $action, \Throwable $e): void
    {
        $this->warn($action . ' failed [error=' . get_class($e) . ', code=' . $e->getCode() . ']');
    }

    private function warn(string $message): void
    {
        try {
            ($this->logWarning)('[MONEI] ' . $message);
        } catch (\Throwable $e) {
            // The log is in the database too: without it, there is no place to report this.
        }
    }
}
