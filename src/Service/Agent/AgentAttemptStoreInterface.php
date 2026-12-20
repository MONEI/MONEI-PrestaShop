<?php

namespace PsMonei\Service\Agent;

/**
 * The agent checkouts and their attempts: monei2_agent_checkout and
 * monei2_agent_attempt.
 *
 * A checkout is array{checkoutId: string, mode: string, idCart: int|null,
 * orderRef: string|null, idShop: int}: idCart is the order cart, null until the
 * first agent.order binds it, and orderRef is its MONEI orderId. mode is the
 * request mode at the bind. idShop is the shop whose quote or order made it.
 *
 * An attempt is array{attempt: int, amount: int, currency: string, linesHash:
 * string, state: string, startedAt: int, result: array|null}. state is creating,
 * blocked, unknown or finished, and result is the decoded stored answer (null
 * while creating). result may hold `sent: false` (no create went out) and
 * `held: true` (its earlier success did not pay).
 *
 * ⚠️ Cast the Db strings: AgentOrder compares these values strictly.
 */
interface AgentAttemptStoreInterface
{
    public function checkout(string $checkoutId): ?array;

    /**
     * Bind the order cart on the first call, made under the checkout lock; later
     * calls return the bound checkout unchanged.
     *
     * @return array the checkout, with idCart and orderRef set
     */
    public function bindCheckout(string $checkoutId, string $mode): array;

    public function find(string $checkoutId, int $attempt): ?array;

    /**
     * @return array[] every attempt of the checkout, lowest attempt first
     */
    public function attempts(string $checkoutId): array;

    /**
     * Reserve the attempt as creating: a new row, or this attempt's blocked row.
     *
     * @param array{amount: int, currency: string, linesHash: string, startedAt: int} $values
     *
     * @return bool false when the installed schema refuses the row (another request
     *              holds the attempt)
     */
    public function reserve(string $checkoutId, int $attempt, array $values): bool;

    /**
     * Store the state and result only while the row is still in state $from: a
     * callback may have settled it first.
     */
    public function finish(string $checkoutId, int $attempt, string $state, array $result, string $from): void;
}
