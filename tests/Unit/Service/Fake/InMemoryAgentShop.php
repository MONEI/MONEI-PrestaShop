<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service\Fake;

use Monei\ApiException;
use Monei\Model\Payment;
use Monei\Model\PaymentNextAction;
use PsMonei\Service\Agent\AgentAttemptStoreInterface;
use PsMonei\Service\Agent\AgentQuoteMath;
use PsMonei\Service\Agent\AgentShopInterface;

/**
 * A shop and an attempt store in memory, with the I/O edges a test steers: the
 * catalog, the MONEI create and fetch, the shop order of a cart, the lock and the
 * clock.
 *
 * Every port call is logged in $calls. A callable queued in $hooks[<port>] runs at
 * the start of that port's next call, so a test can change the state between two
 * steps (a concurrent reservation, a fast callback, the clock).
 */
final class InMemoryAgentShop implements AgentShopInterface, AgentAttemptStoreInterface
{
    /** @var int */
    public $now = 1796040000;
    /** @var int The shop that serves the request */
    public $idShop = 1;
    /** @var string The shop's default currency */
    public $currency = 'EUR';
    /** @var array<string, array{title: string, net: int, tax: int, stock: int, virtual?: bool}> Unit amounts */
    public $catalog = [
        '42' => ['title' => 'Organic cotton T-shirt', 'net' => 1000, 'tax' => 210, 'stock' => 5],
        '43' => ['title' => 'Linen shirt', 'net' => 500, 'tax' => 105, 'stock' => 5],
    ];
    /** @var array<int, array{id: string, title: string, amount: int, tax: int}> */
    public $shippingOptions = [
        ['id' => 'flat_rate:1', 'title' => 'Flat rate', 'amount' => 500, 'tax' => 105],
        ['id' => 'local_pickup:2', 'title' => 'Local pickup', 'amount' => 0, 'tax' => 0],
    ];
    /** @var array<string, bool> */
    public $methods = ['card' => true, 'bizum' => true];
    /** @var array[] Messages the shop's own pricing adds to every quote */
    public $quoteMessages = [];
    /** @var int Added to the create amount, as a final recompute can change it */
    public $buildDelta = 0;
    /** @var \Exception|null Thrown by the next buildPayment */
    public $buildError;
    /** @var array Outcomes of the next creates, in order: an exception, or Payment fields */
    public $outcomes = [];
    /** @var array[] The built payload of each create sent */
    public $creates = [];
    /** @var array<string, array> Payment fields a fetch returns, by payment id */
    public $payments = [];
    /** @var bool */
    public $isFetchFailing = false;
    /** @var array<int, array> The shop order of a cart, by cart id */
    public $orders = [];
    /** @var bool */
    public $isLockFailing = false;
    /** @var array<int, array{0: string, 1: int}> */
    public $locks = [];
    /** @var array<int, array> The request each order cart was rebuilt from */
    public $orderCarts = [];
    /** @var array<string, array> */
    public $checkouts = [];
    /** @var array<string, array<int, array>> */
    public $attemptRows = [];
    /** @var string[] */
    public $calls = [];
    /** @var array<string, array<int, callable|null>> */
    public $hooks = [];

    public function withLock(string $name, int $timeout, callable $work): bool
    {
        $this->call('withLock');
        if ($this->isLockFailing) {
            return false;
        }
        $this->locks[] = [$name, $timeout];
        $work();

        return true;
    }

    public function priceQuote(array $request): ?array
    {
        $this->call('priceQuote');

        return $this->quoteOf($request);
    }

    public function shopId(): int
    {
        $this->call('shopId');

        return $this->idShop;
    }

    public function shopCurrency(): string
    {
        $this->call('shopCurrency');

        return $this->currency;
    }

    public function isMethodEnabled(string $instrument): bool
    {
        $this->call('isMethodEnabled');

        return $this->methods[$instrument];
    }

    public function rebuildOrderCart(int $idCart, array $request): void
    {
        $this->call('rebuildOrderCart');
        $this->orderCarts[$idCart] = $request;
    }

    public function price(int $idCart, array $request): ?array
    {
        $this->call('price');

        return $this->quoteOf($this->orderCarts[$idCart]);
    }

    public function buildPayment(int $idCart, array $request): array
    {
        $this->call('buildPayment');
        if ($this->buildError !== null) {
            throw $this->buildError;
        }
        $quote = $this->quoteOf($this->orderCarts[$idCart]);

        return ['amount' => $quote['totals']['total'] + $this->buildDelta, 'currency' => $quote['currency'], 'request' => $request];
    }

    public function sendPayment(array $built): Payment
    {
        $this->call('sendPayment');
        $this->creates[] = $built;
        $outcome = array_shift($this->outcomes) ?? [];
        if ($outcome instanceof \Exception) {
            throw $outcome;
        }
        $fields = $outcome + [
            'id' => 'pay_' . count($this->creates),
            'amount' => $built['amount'],
            'currency' => $built['currency'],
            'status' => 'PENDING',
        ];

        return new Payment($fields);
    }

    public function fetchPayment(string $paymentId): Payment
    {
        $this->call('fetchPayment');
        if ($this->isFetchFailing) {
            throw new ApiException('timeout', 0);
        }
        $fields = $this->payments[$paymentId] ?? [
            'status' => 'PENDING',
            'next_action' => new PaymentNextAction(['type' => 'CONFIRM']),
        ];

        return new Payment(['id' => $paymentId] + $fields);
    }

    public function findOrder(int $idCart): ?array
    {
        $this->call('findOrder');

        return $this->orders[$idCart] ?? null;
    }

    public function liveLines(int $idCart): array
    {
        $this->call('liveLines');
        $request = $this->orderCarts[$idCart];
        $quote = $this->quoteOf($request);
        $lines = [];
        foreach ($quote['lines'] as $line) {
            $lines[] = ['id' => $line['id'] . '-0', 'quantity' => $line['quantity']];
        }
        $method = '';
        $label = '';
        foreach ($quote['shippingOptions'] as $option) {
            if ($option['id'] === ($request['selectedShipping'] ?? null)) {
                $method = $option['id'];
                $label = $option['title'];
            }
        }

        return ['lines' => $lines, 'shippingMethod' => $method, 'shippingLabel' => $label, 'amount' => $quote['totals']['total'], 'currency' => $quote['currency']];
    }

    public function checkout(string $checkoutId): ?array
    {
        $this->call('checkout');

        return $this->checkouts[$checkoutId] ?? null;
    }

    public function bindCheckout(string $checkoutId, string $mode): array
    {
        $this->call('bindCheckout');
        $checkout = $this->checkouts[$checkoutId] ?? ['checkoutId' => $checkoutId, 'mode' => $mode, 'idCart' => null, 'orderRef' => null, 'idShop' => $this->idShop];
        if ($checkout['idCart'] === null) {
            $checkout['idCart'] = count($this->checkouts) + 1;
            // All digits, so an orderRef cast to an integer shows in the JSON.
            $checkout['orderRef'] = (string) (1233 + $checkout['idCart']);
        }

        return $this->checkouts[$checkoutId] = $checkout;
    }

    public function find(string $checkoutId, int $attempt): ?array
    {
        $this->call('find');

        return $this->attemptRows[$checkoutId][$attempt] ?? null;
    }

    public function attempts(string $checkoutId): array
    {
        $this->call('attempts');
        $rows = $this->attemptRows[$checkoutId] ?? [];
        ksort($rows);

        return array_values($rows);
    }

    public function reserve(string $checkoutId, int $attempt, array $values): bool
    {
        $this->call('reserve');
        $row = $this->attemptRows[$checkoutId][$attempt] ?? null;
        // As INSERT IGNORE on the primary key, or UPDATE … WHERE state = 'blocked'.
        if ($row !== null && $row['state'] !== 'blocked') {
            return false;
        }
        $this->attemptRows[$checkoutId][$attempt] = ['attempt' => $attempt, 'state' => 'creating', 'result' => null] + $values;

        return true;
    }

    public function finish(string $checkoutId, int $attempt, string $state, array $result, string $from): void
    {
        $this->call('finish');
        if (($this->attemptRows[$checkoutId][$attempt]['state'] ?? null) === $from) {
            $this->attemptRows[$checkoutId][$attempt]['state'] = $state;
            $this->attemptRows[$checkoutId][$attempt]['result'] = $result;
        }
    }

    /**
     * Seed an attempt row, as an earlier request or a migrated shop left it.
     */
    public function seedAttempt(string $checkoutId, int $attempt, string $state, ?array $result, array $values = []): void
    {
        $this->attemptRows[$checkoutId][$attempt] = $values + [
            'attempt' => $attempt,
            'amount' => 3025,
            'currency' => 'EUR',
            'linesHash' => '',
            'state' => $state,
            'startedAt' => $this->now,
            'result' => $result,
        ];
    }

    private function call(string $port): void
    {
        $this->calls[] = $port;
        $hook = empty($this->hooks[$port]) ? null : array_shift($this->hooks[$port]);
        if (is_callable($hook)) {
            $hook();
        }
    }

    /**
     * Price a request in the shop currency, as the real adapter does with core
     * pricing and AgentQuoteMath.
     */
    private function quoteOf(array $request): ?array
    {
        $lines = [];
        $messages = $this->quoteMessages;
        $isPhysical = false;
        $total = 0;
        foreach ($request['lines'] as $line) {
            $product = $this->catalog[$line['id']] ?? null;
            if ($product === null) {
                $messages[] = ['code' => 'not_found', 'lineId' => $line['id']];

                continue;
            }
            if ($line['quantity'] > $product['stock']) {
                $messages[] = ['code' => 'out_of_stock', 'lineId' => $line['id']];

                continue;
            }
            $isPhysical = $isPhysical || empty($product['virtual']);
            $net = $product['net'] * $line['quantity'];
            $tax = $product['tax'] * $line['quantity'];
            $total += $net + $tax;
            $lines[] = ['id' => $line['id'], 'title' => $product['title'], 'quantity' => $line['quantity'], 'net' => $net, 'tax' => $tax];
        }

        $options = $isPhysical ? $this->shippingOptions : [];
        if ($isPhysical && !$options) {
            $messages[] = ['code' => 'no_shipping'];
        }
        $selected = $request['selectedShipping'] ?? null;
        foreach ($options as $option) {
            if ($option['id'] === $selected) {
                $total += $option['amount'] + $option['tax'];
            }
        }

        return AgentQuoteMath::build($lines, $options, $selected, ['discount' => 0, 'discountTax' => 0, 'total' => $total], $this->currency, $messages);
    }
}
