<?php

namespace PsMonei\Service\Agent;

use Monei\Model\Payment;

/**
 * What AgentOrder needs from the shop: carts, prices, the MONEI calls, the shop
 * order of a cart and the lock. Amounts are integers in minor units.
 *
 * A quote body is the AgentQuoteMath::build answer.
 */
interface AgentShopInterface
{
    /**
     * Run the work under the named MySQL lock, waiting at most $timeout seconds.
     *
     * @return bool false when the lock was not taken; the work did not run
     */
    public function withLock(string $name, int $timeout, callable $work): bool;

    /**
     * Price the request on the checkout's quote cart, made on the first quote. The
     * order cart is never touched.
     *
     * @return array|null the quote body in the shop currency, null when an amount is negative
     */
    public function priceQuote(array $request): ?array;

    /**
     * The shop that serves the request: a checkout of another shop is refused.
     */
    public function shopId(): int;

    /**
     * The ISO code of the currency a new cart is made in, read with no write.
     */
    public function shopCurrency(): string;

    /**
     * @param string $instrument card or bizum
     */
    public function isMethodEnabled(string $instrument): bool;

    /**
     * Replace the order cart's lines, address and buyer with the request's.
     */
    public function rebuildOrderCart(int $idCart, array $request): void;

    /**
     * Price the order cart as the create will charge it.
     *
     * @return array|null the quote body in the shop currency, null when an amount is negative
     */
    public function price(int $idCart, array $request): ?array;

    /**
     * Build the MONEI create of the order cart, with nothing sent.
     *
     * @return array{amount: int, currency: string} plus what sendPayment needs
     *
     * @throws \Exception when the cart cannot be built into a request
     */
    public function buildPayment(int $idCart, array $request): array;

    /**
     * @param array $built from buildPayment
     *
     * @throws \Monei\ApiException when MONEI answers with an error or not at all
     * @throws \PsMonei\Exception\MoneiException when the request was not sent
     */
    public function sendPayment(array $built): Payment;

    /**
     * @throws \Exception when MONEI cannot be asked
     */
    public function fetchPayment(string $paymentId): Payment;

    /**
     * The shop order of a cart, null when the cart has none. isPaid is read with a
     * direct query, not a cached history. paymentId is the MONEI payment the order
     * records as paid, null when it records none.
     *
     * @return array{isPaid: bool, isCancelled: bool, paymentId: string|null, url: string}|null
     */
    public function findOrder(int $idCart): ?array;

    /**
     * The lines, the delivery option and the total of the cart's order, else of
     * the cart itself. A line id is `{id_product}-{id_product_attribute}`, and the
     * shipping method and label are empty for a virtual cart.
     *
     * @return array{lines: array<int, array{id: string, quantity: int}>, shippingMethod: string, shippingLabel: string, amount: int, currency: string}
     */
    public function liveLines(int $idCart): array;
}
