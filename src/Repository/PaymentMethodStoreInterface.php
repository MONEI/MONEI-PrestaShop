<?php

namespace PsMonei\Repository;

/**
 * The stored payment methods of each API key: one entry per key hash.
 *
 * A list is array{methods: string[], cardBrands: string[]}. Times are Unix
 * seconds. $startedAt is the time when the call to MONEI started: a result of an
 * older call never replaces a result of a newer one.
 *
 * Every method throws when the database fails.
 */
interface PaymentMethodStoreInterface
{
    /**
     * The entry, or null when there is none. An entry whose list cannot be read is
     * deleted and counts as none.
     *
     * @return array{list: ?array, answeredAt: int, result: ?string, nextCallAt: int}|null
     */
    public function find(string $keyHash): ?array;

    /**
     * Take the next call of a due entry: move its next call to $until.
     *
     * @return bool false when the entry is not due at $now, or does not exist
     */
    public function claim(string $keyHash, int $now, int $until): bool;

    /**
     * Store an answer and its list, unless the stored answer is of a newer call. A
     * newer failure does not count: it never blocks an answer.
     *
     * @param array|null $list null deletes the stored list
     */
    public function saveAnswer(string $keyHash, string $result, ?array $list, int $startedAt, int $nextCallAt): void;

    /**
     * Store a failure and keep the list, unless any stored result is of a newer call.
     */
    public function saveFailure(string $keyHash, string $result, int $startedAt, int $nextCallAt): void;
}
