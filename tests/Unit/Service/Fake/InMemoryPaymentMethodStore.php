<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service\Fake;

use PsMonei\Repository\PaymentMethodStoreInterface;

/**
 * Behaves like the Db store: one claim per due entry, and an older call loses.
 */
final class InMemoryPaymentMethodStore implements PaymentMethodStoreInterface
{
    private const EMPTY_ROW = ['list' => null, 'answeredAt' => 0, 'result' => null, 'startedAt' => 0, 'nextCallAt' => 0];

    /** @var array<string, array{list: ?array, answeredAt: int, result: ?string, startedAt: int, nextCallAt: int}> */
    public $rows = [];
    /** @var string[] The methods that throw, as with a missing table or a read-only database */
    public $brokenMethods = [];

    public function find(string $keyHash): ?array
    {
        $this->throwWhenBroken(__FUNCTION__);
        if (!isset($this->rows[$keyHash])) {
            return null;
        }

        $entry = $this->rows[$keyHash];
        unset($entry['startedAt']);

        return $entry;
    }

    public function claim(string $keyHash, int $now, int $until): bool
    {
        $this->throwWhenBroken(__FUNCTION__);
        if (!isset($this->rows[$keyHash]) || $this->rows[$keyHash]['nextCallAt'] > $now) {
            return false;
        }

        $this->rows[$keyHash]['nextCallAt'] = $until;

        return true;
    }

    public function saveAnswer(string $keyHash, string $result, ?array $list, int $startedAt, int $nextCallAt): void
    {
        $this->throwWhenBroken(__FUNCTION__);
        $this->rows += [$keyHash => self::EMPTY_ROW];
        if ($this->rows[$keyHash]['answeredAt'] > $startedAt) {
            return;
        }

        $this->rows[$keyHash] = [
            'list' => $list,
            'answeredAt' => $startedAt,
            'result' => $result,
            'startedAt' => $startedAt,
            'nextCallAt' => $nextCallAt,
        ];
    }

    public function saveFailure(string $keyHash, string $result, int $startedAt, int $nextCallAt): void
    {
        $this->throwWhenBroken(__FUNCTION__);
        $this->rows += [$keyHash => self::EMPTY_ROW];
        $row = $this->rows[$keyHash];
        if ($row['startedAt'] > $startedAt || $row['answeredAt'] > $startedAt) {
            return;
        }

        $this->rows[$keyHash] = ['result' => $result, 'startedAt' => $startedAt, 'nextCallAt' => $nextCallAt] + $row;
    }

    private function throwWhenBroken(string $method): void
    {
        if (in_array($method, $this->brokenMethods, true)) {
            throw new \RuntimeException('no table');
        }
    }
}
