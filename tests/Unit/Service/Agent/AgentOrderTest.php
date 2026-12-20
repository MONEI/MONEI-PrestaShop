<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service\Agent;

use Monei\ApiException;
use Monei\Model\PaymentNextAction;
use PHPUnit\Framework\TestCase;
use PsMonei\Exception\MoneiException;
use PsMonei\Service\Agent\AgentOrder;
use PsMonei\Tests\Unit\Service\Fake\InMemoryAgentShop;

/**
 * The port of the state-machine cases of Woo AgentContractTest, with the
 * expectations of shop contract v1.2. Every test names the bug it catches.
 *
 * The shop is in test mode. The default order buys two "42" (1000 net + 210 tax
 * each) with flat_rate:1 (500 + 105): 3025 EUR. The first checkout's order cart is
 * cart 1, orderRef "1234". A fetched payment with no state set is an unconfirmed
 * card PENDING, which is closed.
 */
class AgentOrderTest extends TestCase
{
    private const NOW = 1796040000;
    private const CHECKOUT = 'ucs_0123456789abcdef0123456789abcdef';
    private const ORDER_URL = 'https://shop.example.com/checkout/order-received/1234/?key=wc_order_abc123';

    /** @var InMemoryAgentShop */
    private $shop;
    /** @var AgentOrder */
    private $orders;

    protected function setUp(): void
    {
        $this->shop = new InMemoryAgentShop();
        $this->shop->now = self::NOW;
        $this->orders = new AgentOrder($this->shop, $this->shop, function () {
            return $this->shop->now;
        });
    }

    public function testTheFirstOrderBindsTheOrderCartAndAnswersTheV12Success(): void
    {
        // Bug caught (test 27): an integer orderRef or amount fails MONEI's schema,
        // or an order with no earlier quote has no order cart to charge.
        $this->shop->outcomes[] = ['id' => 'af6029f80f5fc73a8ad2753eea0b1be0'];

        $answer = $this->orders->submit($this->request(), 'test');

        $this->assertSame(200, $answer['status']);
        $this->assertSame('{"paymentId":"af6029f80f5fc73a8ad2753eea0b1be0","amount":3025,"currency":"EUR","orderRef":"1234"}', self::json($answer['body']));
        $this->assertCount(1, $this->shop->creates);
        $row = $this->shop->attemptRows[self::CHECKOUT][1];
        $this->assertSame(['finished', 3025, 'EUR'], [$row['state'], $row['amount'], $row['currency']]);
    }

    public function testTheSameAttemptReplaysItsPaymentAndTheOrderOnceItIsPaid(): void
    {
        // Bug caught (items 5, 12; test 27): a retry sends a second payment, a replay
        // with no instrument is refused, or a paid checkout never completes.
        $this->shop->outcomes[] = ['id' => 'af6029f80f5fc73a8ad2753eea0b1be0'];
        $first = $this->body();

        $this->assertSame($first, $this->body());
        $this->assertSame($first, $this->body(['sessionId' => null]));

        $this->shop->orders[1] = self::order(['paymentId' => 'af6029f80f5fc73a8ad2753eea0b1be0']);
        $this->assertSame(
            '{"paymentId":"af6029f80f5fc73a8ad2753eea0b1be0","amount":3025,"currency":"EUR","orderRef":"1234","orderPaid":true,"orderUrl":"' . self::ORDER_URL . '"}',
            self::json($this->body())
        );
        $this->assertCount(1, $this->shop->creates);
    }

    public function testANewAttemptWithNoInstrumentIsRefused(): void
    {
        // Bug caught: a request with neither instrument reaches the create.
        $answer = $this->orders->submit($this->request(['sessionId' => null]), 'test');

        $this->assertSame(['status' => 400, 'body' => ['error' => 'request']], $answer);
        $this->assertNotContains('withLock', $this->shop->calls);
    }

    public function testAModeSwitchServesTheStoredPaymentButRefusesANewAttempt(): void
    {
        // Bug caught: a paid reservation disappears after the merchant switches
        // mode, or a new payment starts in the old mode.
        $first = $this->body();
        $this->shop->orders[1] = self::order(['paymentId' => $first['paymentId']]);

        $replay = $this->orders->submit($this->request(), 'live')['body'];
        $this->assertSame($first['paymentId'], $replay['paymentId']);
        $this->assertTrue($replay['orderPaid']);

        $this->assertSame('{"error":"mode"}', self::json($this->orders->submit($this->request(['attempt' => 2]), 'live')['body']));
        $this->assertSame(['status' => 200, 'body' => ['error' => 'mode']], $this->orders->submit($this->request(['attempt' => 2]), null));
        $this->assertCount(1, $this->shop->creates);
    }

    public function testAnotherShopsCheckoutIsRefusedWithNothingReadOrWritten(): void
    {
        // Bug caught: a request signed for shop 2 with a checkout id of shop 1
        // replays shop 1's payment and order page, or reprices or charges its carts.
        $first = $this->body();
        $this->shop->orders[1] = self::order(['paymentId' => $first['paymentId']]);
        $this->shop->idShop = 2;
        $this->shop->calls = [];

        $refused = ['status' => 400, 'body' => ['error' => 'request']];
        $this->assertSame($refused, $this->orders->submit($this->request(), 'test'));
        $this->assertSame($refused, $this->orders->submit($this->request(['attempt' => 2]), 'test'));
        $this->assertSame($refused, $this->orders->quote($this->quoteRequest(), 'test'));
        $this->assertSame([], array_intersect(['priceQuote', 'bindCheckout', 'rebuildOrderCart', 'reserve', 'sendPayment', 'findOrder'], $this->shop->calls));
        $this->assertSame([1], array_keys($this->shop->attemptRows[self::CHECKOUT]));

        $this->shop->idShop = 1;
        $this->assertTrue($this->body()['orderPaid']);
        $this->assertCount(1, $this->shop->creates);
    }

    public function testAWrongTotalCurrencyOrStockRefusesBeforeCreate(): void
    {
        // Bug caught (item 3): a payment starts at a price or in a currency the buyer
        // did not accept, or for stock the shop does not have.
        $this->assertSame('{"error":"total_changed"}', self::json($this->body(['expectedTotal' => 3024])));
        $this->assertSame('{"error":"total_changed"}', self::json($this->body(['currency' => 'USD'])));
        $this->assertSame('{"error":"out_of_stock"}', self::json($this->body(['lines' => [['id' => '42', 'quantity' => 6]]])));
        $this->assertSame('{"error":"out_of_stock"}', self::json($this->body(['lines' => [['id' => '99', 'quantity' => 1]]])));

        $this->assertSame([], $this->shop->creates);
        $this->assertNotContains('reserve', $this->shop->calls);
    }

    public function testAChangeAtTheFinalBuildRefusesBeforeTheReservation(): void
    {
        // Bug caught: the create charges a recomputed amount the buyer never saw,
        // and a Bizum push goes out for it.
        $this->shop->buildDelta = 1;

        $this->assertSame('{"error":"total_changed"}', self::json($this->body($this->bizum())));
        $this->assertSame([], $this->shop->creates);
        $this->assertSame([], $this->shop->attemptRows);
    }

    public function testAPhysicalOrderNeedsOneOfItsOwnShippingOptions(): void
    {
        // Bug caught: core silently picks another carrier, or a physical order with
        // no shipping method starts a payment.
        $this->assertSame('{"error":"total_changed"}', self::json($this->body(['selectedShipping' => null, 'expectedTotal' => 2420])));
        $this->assertSame('{"error":"total_changed"}', self::json($this->body(['selectedShipping' => 'gone:9'])));
        $this->shop->shippingOptions = [];
        $this->assertSame('{"error":"total_changed"}', self::json($this->body(['selectedShipping' => null, 'expectedTotal' => 2420])));
        $this->assertSame([], $this->shop->creates);

        // A virtual-only cart needs no shipping.
        $this->shop->catalog['44'] = ['title' => 'E-book', 'net' => 800, 'tax' => 32, 'stock' => 5, 'virtual' => true];
        $answer = $this->body(['lines' => [['id' => '44', 'quantity' => 1]], 'selectedShipping' => null, 'expectedTotal' => 832]);
        $this->assertSame(832, $answer['amount']);
    }

    public function testARetryAfterFailureRebuildsTheLinesAndALateFailureLeavesTheWinner(): void
    {
        // Bug caught (item 8): a new attempt reuses the failed payment or charges
        // stale lines, or a late callback of the old payment rewrites the new one.
        $first = $this->body();
        $this->shop->payments['pay_1'] = ['status' => 'FAILED'];

        $next = $this->body(['attempt' => 2, 'lines' => [['id' => '43', 'quantity' => 2]], 'expectedTotal' => 1815]);

        $this->assertSame(['pay_2', 1815, '1234'], [$next['paymentId'], $next['amount'], $next['orderRef']]);
        $this->assertSame([['id' => '43', 'quantity' => 2]], $this->shop->orderCarts[1]['lines']);

        $winner = $this->shop->attemptRows[self::CHECKOUT][2];
        foreach (['FAILED', 'CANCELED'] as $status) {
            $this->assertSame('apply', $this->orders->rememberCallback($this->payment($first, 1, $status)));
        }
        $this->assertSame($winner, $this->shop->attemptRows[self::CHECKOUT][2]);
        $this->assertSame('pay_1', $this->shop->attemptRows[self::CHECKOUT][1]['result']['paymentId']);
    }

    /**
     * @dataProvider duplicates
     */
    public function testAProviderDuplicateKeepsTheOrderRefAndRetriesOnTheSameReservation(string $message, string $code): void
    {
        // Bug caught (item 9): an authorized sale looks unpaid, or the blocked
        // attempt can never create again once the earlier payment fails.
        $this->body();
        $this->shop->outcomes[] = new ApiException('duplicate', 400, [], (string) json_encode(['status' => 'BadRequestError', 'message' => $message]));

        $this->assertSame('{"error":"' . $code . '","orderRef":"1234"}', self::json($this->body(['attempt' => 2])));
        $this->assertSame('blocked', $this->shop->attemptRows[self::CHECKOUT][2]['state']);

        $this->shop->payments['pay_1'] = ['status' => 'FAILED'];
        $this->assertSame('pay_3', $this->body(['attempt' => 2])['paymentId']);
        $this->assertCount(2, $this->shop->attemptRows[self::CHECKOUT]);
    }

    public function duplicates(): array
    {
        return [
            'paid' => ['The order "1234" has already been paid', 'already_paid'],
            'authorized' => ['The order "1234" has already been authorized', 'already_paid'],
            'pending' => ['The order "1234" is pending processing', 'pending_processing'],
        ];
    }

    public function testAnUnconfirmedPendingAttemptDoesNotBlockAndE703ReturnsThePaymentId(): void
    {
        // Bug caught: an unconfirmed card payment blocks every retry, or a pending
        // E703 payment is answered as a failure.
        $this->body();
        $this->shop->outcomes[] = ['status' => 'PENDING', 'status_code' => 'E703'];

        $second = $this->body(['attempt' => 2]);

        $this->assertSame(['pay_2', '1234'], [$second['paymentId'], $second['orderRef']]);
    }

    /**
     * @dataProvider earlierPayments
     *
     * @param array|null $payment the fetched earlier payment, null when the fetch fails
     */
    public function testTheLatestEarlierPaymentDecidesWhetherANewAttemptStarts(?array $payment, string $expected): void
    {
        // Bug caught (v1.2 Closed attempt, test 9): a second payment starts while the
        // first can still charge the buyer, or a settled payment blocks the checkout.
        $this->body();
        if ($payment === null) {
            $this->shop->isFetchFailing = true;
        } else {
            $this->shop->payments['pay_1'] = $payment;
        }

        $answer = $this->body(['attempt' => 2, 'lines' => [['id' => '43', 'quantity' => 2]], 'expectedTotal' => 1815]);

        if ($expected === 'create') {
            $this->assertSame(1815, $answer['amount']);
            $this->assertSame([['id' => '43', 'quantity' => 2]], $this->shop->orderCarts[1]['lines']);

            return;
        }
        $this->assertSame(['error' => $expected, 'orderRef' => '1234'], $answer);
        $this->assertSame([['id' => '42', 'quantity' => 2]], $this->shop->orderCarts[1]['lines']);
        $this->assertCount(1, $this->shop->creates);
    }

    public function earlierPayments(): array
    {
        return [
            'SUCCEEDED' => [['status' => 'SUCCEEDED'], 'already_paid'],
            'AUTHORIZED' => [['status' => 'AUTHORIZED'], 'already_paid'],
            'PAID_OUT' => [['status' => 'PAID_OUT'], 'already_paid'],
            'FAILED' => [['status' => 'FAILED'], 'create'],
            'CANCELED' => [['status' => 'CANCELED'], 'create'],
            'EXPIRED' => [['status' => 'EXPIRED'], 'create'],
            'REFUNDED' => [['status' => 'REFUNDED'], 'create'],
            'PARTIALLY_REFUNDED' => [['status' => 'PARTIALLY_REFUNDED'], 'create'],
            'unconfirmed card PENDING' => [['status' => 'PENDING', 'next_action' => new PaymentNextAction(['type' => 'CONFIRM'])], 'create'],
            'open Bizum push' => [['status' => 'PENDING', 'next_action' => new PaymentNextAction(['type' => 'BIZUM_CHALLENGE'])], 'pending_processing'],
            'fetch error' => [null, 'pending_processing'],
        ];
    }

    /**
     * @dataProvider unsettledRows
     */
    public function testAnEarlierAttemptWithNoPaymentClosesAtSixHundredSeconds(string $state, ?array $result): void
    {
        // Bug caught (test 26): one lost create blocks every later attempt until
        // expiry, a second payment starts while the first create may still charge,
        // or an earlier open attempt answers in_flight, which is for the same attempt.
        $this->body();
        $this->shop->attemptRows[self::CHECKOUT][1]['state'] = $state;
        $this->shop->attemptRows[self::CHECKOUT][1]['result'] = $result;

        $next = ['attempt' => 2, 'submitBefore' => self::NOW + 900];
        $this->shop->now = self::NOW + 599;
        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::json($this->body($next)));

        $this->shop->now = self::NOW + 600;
        $this->assertSame('pay_2', $this->body($next)['paymentId']);
    }

    public function unsettledRows(): array
    {
        return [
            'creating' => ['creating', null],
            'unknown' => ['unknown', ['error' => 'unknown', 'orderRef' => '1234']],
        ];
    }

    /**
     * @dataProvider closedAtOnce
     */
    public function testAnAttemptThatSentNoCreateOrGotAFinalRefusalIsClosedAtOnce(string $state, array $result): void
    {
        // Bug caught (test 26, Errors): a create that never ran stalls the checkout
        // for ten minutes.
        $this->body();
        $this->shop->attemptRows[self::CHECKOUT][1]['state'] = $state;
        $this->shop->attemptRows[self::CHECKOUT][1]['result'] = $result;

        $this->assertSame('pay_2', $this->body(['attempt' => 2])['paymentId']);
    }

    public function closedAtOnce(): array
    {
        return [
            'no create sent' => ['unknown', ['error' => 'unknown', 'orderRef' => '1234', 'sent' => false]],
            'create_failed' => ['finished', ['error' => 'create_failed', 'code' => 'BadRequestError', 'statusCode' => '400']],
        ];
    }

    public function testBlockedEarlierAttemptsAreSkippedAndNeverCloseByTime(): void
    {
        // Bug caught (test 26): a payment MONEI holds for this orderRef is replaced,
        // or a blocked attempt hides a closed one after it.
        $this->shop->bindCheckout(self::CHECKOUT, 'test');
        $this->shop->seedAttempt(self::CHECKOUT, 1, 'blocked', ['error' => 'already_paid', 'orderRef' => '1234']);

        $this->shop->now = self::NOW + 100000;
        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::json($this->body(['attempt' => 2, 'submitBefore' => self::NOW + 100300])));

        $this->shop->seedAttempt(self::CHECKOUT, 2, 'finished', ['paymentId' => 'pay_old', 'amount' => 3025, 'currency' => 'EUR', 'orderRef' => '1234']);
        $this->shop->payments['pay_old'] = ['status' => 'FAILED'];
        $this->assertSame('pay_1', $this->body(['attempt' => 3, 'submitBefore' => self::NOW + 100300])['paymentId']);
    }

    /**
     * @dataProvider attemptsWithNoPayment
     */
    public function testAnAttemptWithNoPaymentCannotHideThePaymentBeforeIt(\Exception $outcome, int $wait): void
    {
        // Bug caught (v1.2.1 Closed attempt, test 26): attempt 2 hides attempt 1's
        // open payment and a second charge is created.
        $this->body();
        $this->shop->outcomes[] = $outcome;
        $this->body(['attempt' => 2]);
        $this->shop->now += $wait;
        $this->shop->payments['pay_1'] = ['status' => 'PENDING', 'next_action' => new PaymentNextAction(['type' => 'CHALLENGE'])];
        $next = ['attempt' => 3, 'submitBefore' => $this->shop->now + 300];

        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::json($this->body($next)));

        $this->shop->payments['pay_1'] = ['status' => 'FAILED'];
        $this->assertSame('pay_3', $this->body($next)['paymentId']);
    }

    public function attemptsWithNoPayment(): array
    {
        return [
            'it sent no create' => [new MoneiException('The payment request is not valid', MoneiException::PAYMENT_REQUEST_NOT_VALID), 0],
            'its create got create_failed' => [new ApiException('Bad Request', 400, [], '{"status":"BadRequestError","statusCode":400,"message":"Bad request"}'), 0],
            'no known payment past the cutoff' => [new ApiException('timeout', 0), 600],
        ];
    }

    /**
     * @dataProvider blockedWithNoPayment
     */
    public function testABlockedAttemptBesideOneWithNoPaymentKeepsNewAttemptsWaiting(array $first, array $second): void
    {
        // Bug caught (v1.2.1 Closed attempt, test 26): the attempt with no payment is
        // taken as closed, and a payment starts beside the one MONEI holds for this
        // orderRef.
        $this->shop->bindCheckout(self::CHECKOUT, 'test');
        $this->shop->seedAttempt(self::CHECKOUT, 1, $first[0], $first[1]);
        $this->shop->seedAttempt(self::CHECKOUT, 2, $second[0], $second[1]);

        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::json($this->body(['attempt' => 3])));
        $this->assertSame([], $this->shop->creates);
    }

    public function blockedWithNoPayment(): array
    {
        $blocked = ['blocked', ['error' => 'pending_processing', 'orderRef' => '1234']];

        return [
            'no create, then a duplicate refusal' => [['unknown', ['error' => 'unknown', 'orderRef' => '1234', 'sent' => false]], $blocked],
            'a duplicate refusal, then create_failed' => [$blocked, ['finished', ['error' => 'create_failed', 'code' => 'BadRequestError', 'statusCode' => '400']]],
        ];
    }

    /**
     * @dataProvider cancelledOrders
     */
    public function testACancelledOrderRefusesANewAttemptOnlyWhenNoEarlierPaymentCanCharge(array $payment, string $expected): void
    {
        // Bug caught (test 22): a final refusal while the old payment can still
        // charge the buyer, or payment_failed while the buyer's money is taken.
        $this->body();
        $this->shop->payments['pay_1'] = $payment;
        $this->shop->orders[1] = self::order(['isPaid' => false, 'isCancelled' => true]);

        $this->assertSame($expected, self::json($this->body(['attempt' => 2])));
        $this->assertCount(1, $this->shop->creates);
    }

    public function cancelledOrders(): array
    {
        return [
            'earlier payment failed' => [['status' => 'FAILED'], '{"error":"create_failed","code":"order_cancelled","statusCode":"order_cancelled"}'],
            'earlier payment open' => [['status' => 'PENDING', 'next_action' => new PaymentNextAction(['type' => 'BIZUM_CHALLENGE'])], '{"error":"pending_processing","orderRef":"1234"}'],
            'earlier payment succeeded' => [['status' => 'SUCCEEDED'], '{"error":"already_paid","orderRef":"1234"}'],
        ];
    }

    public function testAPaidOrderAnswersAlreadyPaidAlsoWhenTheMerchantCancelledIt(): void
    {
        // Bug caught: a new payment starts on an order the buyer already paid.
        $this->body();
        $this->shop->orders[1] = self::order(['isCancelled' => true]);

        $this->assertSame('{"error":"already_paid","orderRef":"1234"}', self::json($this->body(['attempt' => 2])));
        $this->assertCount(1, $this->shop->creates);
    }

    public function testAHeldOrderAnswersPendingProcessingAlsoWhenItsPaymentSucceeded(): void
    {
        // Bug caught (test 16): a repriced order's payment is answered already_paid,
        // which MONEI completes, or a new payment starts beside the held one.
        $this->body();
        $this->shop->payments['pay_1'] = ['status' => 'SUCCEEDED'];
        $this->shop->orders[1] = self::order(['isPaid' => false]);

        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::json($this->body(['attempt' => 2])));
        $this->assertCount(1, $this->shop->creates);
    }

    public function testAHeldEarlierSuccessBlocksLaterAttemptsAndLaterSuccesses(): void
    {
        // Bug caught: a new payment starts while a held payment holds the buyer's
        // money, or a later success pays an order whose earlier payment is held.
        $first = $this->body();
        $second = $this->body(['attempt' => 2, 'lines' => [['id' => '43', 'quantity' => 2]], 'expectedTotal' => 1815]);

        $this->assertSame('hold', $this->orders->rememberCallback($this->payment($first, 1, 'SUCCEEDED')));

        $this->shop->payments[$second['paymentId']] = ['status' => 'FAILED'];
        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::json($this->body(['attempt' => 3, 'lines' => [['id' => '43', 'quantity' => 2]], 'expectedTotal' => 1815])));
        $this->assertSame('review', $this->orders->rememberCallback($this->payment($second, 2, 'SUCCEEDED')));
        $this->assertCount(2, $this->shop->creates);
    }

    /**
     * @dataProvider gateways
     */
    public function testAGatewayTheMerchantTurnedOffRefusesOnlyItsOwnInstrument(string $off, array $instrument, bool $isRefused): void
    {
        // Bug caught (test 23): a gateway the merchant turned off takes agent
        // payments, or a swapped check refuses every sale.
        $this->shop->methods[$off] = false;

        $answer = $this->body($instrument);

        if (!$isRefused) {
            $this->assertSame('pay_1', $answer['paymentId']);

            return;
        }
        $this->assertSame('{"error":"create_failed","code":"method_unavailable","statusCode":"method_unavailable"}', self::json($answer));
        $this->assertSame([], array_intersect(['bindCheckout', 'rebuildOrderCart', 'reserve'], $this->shop->calls));
    }

    public function gateways(): array
    {
        return [
            'card off, card order' => ['card', [], true],
            'Bizum off, Bizum order' => ['bizum', ['sessionId' => null, 'bizumPhone' => '+34600000000'], true],
            'Bizum off, card order' => ['bizum', [], false],
        ];
    }

    public function testAStoredAttemptReplaysWhileItsGatewayIsOff(): void
    {
        // Bug caught (test 23): a paid checkout never completes after the merchant
        // turns its gateway off.
        $first = $this->body();
        $this->shop->methods['card'] = false;

        $this->assertSame($first, $this->body());
    }

    /**
     * @dataProvider zeroDecimalCurrencies
     */
    public function testAJpyOrJodOrderAnswersTotalChangedWithNoReservation(string $currency): void
    {
        // Bug caught (test 28): a JPY or JOD payment charges an amount the buyer did
        // not accept. The check runs before the gateway check.
        $this->shop->currency = $currency;
        $this->shop->methods['card'] = false;

        $this->assertSame('{"error":"total_changed"}', self::json($this->body(['currency' => $currency])));
        $this->assertSame([], array_intersect(['bindCheckout', 'reserve', 'sendPayment'], $this->shop->calls));
    }

    public function zeroDecimalCurrencies(): array
    {
        return ['JPY' => ['JPY'], 'JOD' => ['JOD']];
    }

    public function testTheJpyCheckRunsAfterTheEarlierAttemptChecksAndAStoredJpyAttemptReplays(): void
    {
        // Bug caught (test 28): an open earlier payment is answered total_changed
        // and MONEI gives up on it, or a stored JPY payment never completes.
        $this->body();
        $this->shop->payments['pay_1'] = ['status' => 'PENDING', 'next_action' => new PaymentNextAction(['type' => 'BIZUM_CHALLENGE'])];
        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::json($this->body(['attempt' => 2, 'currency' => 'JPY'])));

        $stored = ['paymentId' => 'pay_jpy', 'amount' => 1000, 'currency' => 'JPY', 'orderRef' => '1234'];
        $this->shop->seedAttempt(self::CHECKOUT, 3, 'finished', $stored);
        $this->assertSame($stored, $this->body(['attempt' => 3, 'currency' => 'JPY']));
    }

    public function testAnOrderInAShopWhoseCurrencyIsNotSupportedAnswersTotalChanged(): void
    {
        // Bug caught (v1.2.1, test 28): a shop that changed to JPY saves an order on
        // the deadline path, or answers method_unavailable for an order the buyer
        // can never pay. A stored attempt still replays.
        $this->body();
        $this->shop->currency = 'JPY';
        $this->shop->calls = [];

        $this->assertSame('pay_1', $this->body()['paymentId']);

        $this->shop->methods['card'] = false;
        $this->assertSame('{"error":"total_changed"}', self::json($this->body(['agentCheckoutId' => 'ucs_gateway_off'])));
        $this->shop->methods['card'] = true;
        $this->shop->now = self::NOW + 300;
        $this->assertSame('{"error":"total_changed"}', self::json($this->body(['agentCheckoutId' => 'ucs_deadline_passed'])));

        $this->assertSame([], array_intersect(['bindCheckout', 'rebuildOrderCart', 'reserve', 'sendPayment'], $this->shop->calls));
        $this->assertCount(1, $this->shop->creates);
    }

    public function testOnlyTheSevenV12CurrenciesAreSupported(): void
    {
        // Bug caught (test 28): a decimals check lets JOD through, or a v1.2
        // currency is refused.
        foreach (['EUR', 'USD', 'GBP', 'CHF', 'SEK', 'DKK', 'PLN'] as $iso) {
            $this->assertTrue(AgentOrder::isSupportedCurrency($iso), $iso);
        }
        foreach (['JPY', 'JOD', 'NOK', 'eur'] as $iso) {
            $this->assertFalse(AgentOrder::isSupportedCurrency($iso), $iso);
        }
    }

    public function testThePayoutOfAHeldPaymentStaysHeld(): void
    {
        // Bug caught (v1.2.1: PAID_OUT follows SUCCEEDED): the payout callback of a
        // held payment makes an order in the error state on the checkout's cart.
        $first = $this->body();
        $this->body(['attempt' => 2, 'lines' => [['id' => '43', 'quantity' => 2]], 'expectedTotal' => 1815]);

        $this->assertSame('hold', $this->orders->rememberCallback($this->payment($first, 1, 'SUCCEEDED')));
        $this->assertSame('hold', $this->orders->rememberCallback($this->payment($first, 1, 'PAID_OUT')));
    }

    public function testASecondCallForAnAttemptReservedDuringTheLockWaitAnswersInFlightThenUnknown(): void
    {
        // Bug caught (items 6, 11): the second of two concurrent calls rebuilds the
        // cart under a running create, or a create that never answered stays
        // in_flight forever.
        $this->shop->hooks['find'] = [null, function () {
            $this->shop->bindCheckout(self::CHECKOUT, 'test');
            $this->shop->seedAttempt(self::CHECKOUT, 1, 'creating', null);
        }];

        $this->assertSame('{"error":"in_flight","orderRef":"1234"}', self::json($this->body()));
        $this->assertNotContains('rebuildOrderCart', $this->shop->calls);

        $this->shop->now = self::NOW + 40;
        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::json($this->body()));
        $this->assertSame([], $this->shop->creates);
    }

    /**
     * @dataProvider ambiguousCreates
     */
    public function testAnAmbiguousCreateAnswersUnknownAndNeverSendsASecondPush(\Exception $outcome): void
    {
        // Bug caught (test 10): a Bizum push that may be live looks failed, and the
        // replay sends a second one.
        $this->shop->outcomes[] = $outcome;

        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::json($this->body($this->bizum())));
        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::json($this->body($this->bizum())));
        $this->assertCount(1, $this->shop->creates);
        $this->assertSame('unknown', $this->shop->attemptRows[self::CHECKOUT][1]['state']);
    }

    public function ambiguousCreates(): array
    {
        return [
            'no response' => [new ApiException('timeout', 0)],
            '408' => [new ApiException('timeout', 408, [], '{"message":"Request timeout"}')],
            '503' => [new ApiException('unavailable', 503, [], '{"message":"Service unavailable"}')],
            'another SDK failure' => [new \RuntimeException('socket closed')],
        ];
    }

    public function testACreateAnswerWithNoPaymentIdIsUnknown(): void
    {
        // Bug caught (test 10): a 2xx with no payment id is answered as a payment.
        $this->shop->outcomes[] = ['id' => ''];

        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::json($this->body()));
    }

    /**
     * @dataProvider finalRefusals
     */
    public function testAFinalCreateRefusalAnswersCreateFailedAndClosesTheAttempt(int $status, ?string $body, string $expected): void
    {
        // Bug caught (test 10): a create that never ran stalls the checkout, or the
        // answer fails MONEI's schema (an integer statusCode, a paymentId).
        $this->shop->outcomes[] = new ApiException('refused', $status, [], $body);

        $this->assertSame($expected, self::json($this->body()));
        $this->assertSame($expected, self::json($this->body()));
        $this->assertSame('pay_2', $this->body(['attempt' => 2])['paymentId']);
    }

    public function finalRefusals(): array
    {
        $realBody = '{"status":"BadRequestError","statusCode":400,"message":"Invalid option: expected one of \"EUR\"|\"USD\"|\"GBP\"|\"JPY\"|\"CHF\"|\"SEK\"|\"DKK\"|\"PLN\"|\"JOD\" at \"body.currency\"","requestId":"03cc62dd-afdc-492b-a390-3dd0fe6d9ef5","requestTime":"2026-12-16T15:57:51Z","details":{"errors":[],"properties":{"body":{"errors":[],"properties":{"currency":{"errors":["Invalid option: expected one of \"EUR\"|\"USD\"|\"GBP\"|\"JPY\"|\"CHF\"|\"SEK\"|\"DKK\"|\"PLN\"|\"JOD\""]}}}}}}';

        return [
            'the real MONEI 400 body' => [400, $realBody, '{"error":"create_failed","code":"BadRequestError","statusCode":"400"}'],
            '429 with no body status' => [429, '{"message":"Too many requests"}', '{"error":"create_failed","code":"429","statusCode":"429"}'],
            '403 with an HTML body' => [403, '<html><body>Forbidden</body></html>', '{"error":"create_failed","code":"403","statusCode":"403"}'],
            '422 with an empty body' => [422, '', '{"error":"create_failed","code":"422","statusCode":"422"}'],
        ];
    }

    public function testADeclineAfterCreateAnswersTheSuccessShape(): void
    {
        // Bug caught (v1.2 Errors): a FAILED payment is answered create_failed, and
        // MONEI never learns its id.
        $this->shop->outcomes[] = ['status' => 'FAILED'];

        $this->assertSame('{"paymentId":"pay_1","amount":3025,"currency":"EUR","orderRef":"1234"}', self::json($this->body()));
    }

    public function testABuildFailureAnswers503AndWritesNoRow(): void
    {
        // Bug caught (Decision 12): a temporary failure is answered as a refusal,
        // or leaves a reservation that blocks the retry.
        $this->shop->buildError = new MoneiException('The cart summary is empty', MoneiException::CART_AMOUNT_EMPTY);

        $this->assertSame(['status' => 503, 'body' => ['error' => 'unavailable']], $this->orders->submit($this->request(), 'test'));
        $this->assertSame([], $this->shop->attemptRows);
        $this->assertSame([], $this->shop->creates);
    }

    public function testASendFailureBeforeTheSdkCallClosesTheAttemptAtOnce(): void
    {
        // Bug caught (Decision 12): a create that never left the shop blocks the
        // checkout for ten minutes, or `sent` leaks into MONEI's answer.
        $this->shop->outcomes[] = new MoneiException('The payment request is not valid', MoneiException::PAYMENT_REQUEST_NOT_VALID);

        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::json($this->body()));
        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::json($this->body()));
        $this->assertSame('pay_2', $this->body(['attempt' => 2])['paymentId']);
    }

    public function testTheDeadlinePassingInTheLockWaitOrTheBuildReservesNothing(): void
    {
        // Bug caught (v1.2 Order rules 6): a create goes out after submitBefore.
        $this->shop->hooks['withLock'] = [function () {
            $this->shop->now = self::NOW + 300;
        }];
        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::json($this->body()));

        $this->shop->now = self::NOW;
        $this->shop->hooks['buildPayment'] = [function () {
            $this->shop->now = self::NOW + 300;
        }];
        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::json($this->body()));

        $this->assertSame([], $this->shop->attemptRows);
        $this->assertSame([], $this->shop->creates);
    }

    public function testTheDeadlinePassingAfterTheReservationSendsNothingAndClosesTheAttempt(): void
    {
        // Bug caught (v1.2 Order rules 6): a create goes out after submitBefore, or
        // its unsent attempt blocks the next one.
        $this->shop->hooks['reserve'] = [function () {
            $this->shop->now = self::NOW + 300;
        }];

        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::json($this->body()));
        $this->assertSame([], $this->shop->creates);
        $this->assertSame('unknown', $this->shop->attemptRows[self::CHECKOUT][1]['state']);

        $this->assertSame('pay_1', $this->body(['attempt' => 2, 'submitBefore' => self::NOW + 600])['paymentId']);
    }

    public function testTheDeadlineBlocksANewCreateButServesAStoredPayment(): void
    {
        // Bug caught (item 11): a replay after the deadline loses the payment, or a
        // late call starts one.
        $first = $this->body(['submitBefore' => self::NOW + 1]);
        $this->shop->now = self::NOW + 2;

        $this->assertSame($first, $this->body(['submitBefore' => self::NOW + 1]));
        $this->assertSame('{"error":"unknown","orderRef":"1234"}', self::json($this->body(['attempt' => 2, 'submitBefore' => self::NOW + 1])));
        $this->assertCount(1, $this->shop->creates);
    }

    public function testALowerNumberedAttemptCannotStartAfterANewerReservation(): void
    {
        // Bug caught: an old retry repriced the cart under a newer payment.
        $this->body(['attempt' => 2]);

        $this->assertSame('{"error":"pending_processing","orderRef":"1234"}', self::json($this->body()));
        $this->assertCount(1, $this->shop->creates);
    }

    public function testAProviderCancelledPaymentWithNoOrderDoesNotRetireTheCheckout(): void
    {
        // Bug caught: a CANCELED payment ends the checkout, so the buyer cannot pay.
        $first = $this->body();
        $this->shop->payments['pay_1'] = ['status' => 'CANCELED'];
        $this->assertSame('apply', $this->orders->rememberCallback($this->payment($first, 1, 'CANCELED')));

        $next = $this->body(['attempt' => 2]);
        $this->assertSame(['pay_2', '1234'], [$next['paymentId'], $next['orderRef']]);
    }

    public function testACallbackDuringTheCreateWinsOverTheCreateAnswer(): void
    {
        // Bug caught: the create answer overwrites what a fast callback stored, and
        // the replay loses the paid order.
        $this->shop->hooks['sendPayment'] = [function () {
            $payment = ['paymentId' => 'pay_1', 'amount' => 3025, 'currency' => 'EUR', 'orderRef' => '1234'];
            $this->assertSame('apply', $this->orders->rememberCallback($this->payment($payment, 1, 'SUCCEEDED')));
            $this->shop->orders[1] = self::order(['paymentId' => 'pay_1']);
        }];

        $answer = $this->body();

        $this->assertSame(['pay_1', true, self::ORDER_URL], [$answer['paymentId'], $answer['orderPaid'], $answer['orderUrl']]);
    }

    public function testAMatchingEarlierSuccessPaysTheOrder(): void
    {
        // Bug caught (test 24): the buyer is charged and the checkout never completes.
        $first = $this->body();
        $this->body(['attempt' => 2]);

        $this->assertSame('apply', $this->orders->rememberCallback($this->payment($first, 1, 'SUCCEEDED')));
        $this->shop->orders[1] = self::order(['paymentId' => 'pay_1']);
        $this->assertTrue($this->body()['orderPaid']);
    }

    /**
     * @dataProvider laterAttempts
     */
    public function testAnEarlierSuccessForOtherLinesIsHeld(array $later, callable $change): void
    {
        // Bug caught (test 24): the shop ships goods the buyer did not pay for, or
        // the replay reports a held payment as a paid order.
        $first = $this->body();
        $change($this->shop);
        $this->body(['attempt' => 2] + $later);

        $this->assertSame('hold', $this->orders->rememberCallback($this->payment($first, 1, 'SUCCEEDED')));
        $this->assertTrue($this->shop->attemptRows[self::CHECKOUT][1]['result']['held']);
        $this->assertSame('{"paymentId":"pay_1","amount":3025,"currency":"EUR","orderRef":"1234","orderPaid":false}', self::json($this->body()));
    }

    public function laterAttempts(): array
    {
        $none = static function (): void {
        };

        return [
            'other amount' => [['lines' => [['id' => '43', 'quantity' => 2]], 'expectedTotal' => 1815], $none],
            'other carrier at the same price' => [['selectedShipping' => 'express:3'], static function (InMemoryAgentShop $shop): void {
                $shop->shippingOptions[] = ['id' => 'express:3', 'title' => 'Express', 'amount' => 500, 'tax' => 105];
            }],
            'other currency' => [['currency' => 'USD'], static function (InMemoryAgentShop $shop): void {
                $shop->currency = 'USD';
            }],
            'no stored fingerprint' => [[], function (InMemoryAgentShop $shop): void {
                $shop->attemptRows[self::CHECKOUT][1]['linesHash'] = '';
            }],
        ];
    }

    /**
     * @dataProvider refusedRebuilds
     */
    public function testTheLatestSuccessIsHeldWhenARefusedOrderCallRebuiltItsCartWithOtherLines(array $refused, string $expected): void
    {
        // Bug caught: attempt 1's unconfirmed card payment succeeds after attempt 2
        // rebuilt the order cart and was refused, so the buyer pays for attempt 2's
        // lines at attempt 1's equal total.
        $first = $this->body();
        $this->assertSame(['error' => 'total_changed'], $this->body(['attempt' => 2] + $refused));
        $this->assertSame([1], array_keys($this->shop->attemptRows[self::CHECKOUT]));

        $this->assertSame($expected, $this->orders->rememberCallback($this->payment($first, 1, 'SUCCEEDED')));
    }

    public function refusedRebuilds(): array
    {
        return [
            'other lines' => [['lines' => [['id' => '43', 'quantity' => 2]]], 'hold'],
            'the same lines' => [['expectedTotal' => 3024], 'apply'],
        ];
    }

    public function testAnEarlierAuthorizationHoldsTheOrderEvenForTheSameLines(): void
    {
        // Bug caught (v1.2 Earlier attempt success): an earlier authorization pays
        // the order, and the shop ships goods whose money was never captured.
        $first = $this->body();
        $this->body(['attempt' => 2]);

        $this->assertSame('hold', $this->orders->rememberCallback($this->payment($first, 1, 'AUTHORIZED')));
    }

    public function testAReplayAnswersOrderPaidByThePaymentTheOrderRecords(): void
    {
        // Bug caught (test 25): MONEI completes a second, unpaid payment, or a manual
        // payment raises false unpaid_order alarms.
        $this->body();
        $this->body(['attempt' => 2]);

        $this->shop->orders[1] = self::order(['paymentId' => 'pay_1']);
        $this->assertSame(
            '{"paymentId":"pay_2","amount":3025,"currency":"EUR","orderRef":"1234","orderPaid":false,"orderUrl":"' . self::ORDER_URL . '"}',
            self::json($this->body(['attempt' => 2]))
        );

        $this->shop->orders[1] = self::order(['paymentId' => null]);
        $this->assertTrue($this->body(['attempt' => 2])['orderPaid']);
    }

    public function testASignedSuccessRecoversThePaymentIdAfterALostCreateAnswer(): void
    {
        // Bug caught: a payment whose create answer was lost never completes, or a
        // numeric-string attempt in the metadata is refused.
        $this->shop->outcomes[] = new ApiException('timeout', 0);
        $this->body();
        $payment = $this->payment(['paymentId' => 'pay_recovered', 'amount' => 3025, 'currency' => 'EUR'], 1, 'SUCCEEDED');
        $payment['metadata']['attempt'] = '1';
        $payment['metadata']['cart_id'] = '1';

        $this->assertSame('apply', $this->orders->rememberCallback($payment));
        $this->assertSame('pay_recovered', $this->body()['paymentId']);
        $this->assertCount(1, $this->shop->creates);
    }

    /**
     * @dataProvider foreignCallbacks
     */
    public function testACallbackThatDoesNotMatchItsAttemptChangesNothing(callable $change): void
    {
        // Bug caught: a forged or stray callback pays the agent cart or rewrites its
        // attempt.
        $first = $this->body();
        $payment = $change($this->payment($first, 1, 'SUCCEEDED'));
        $rows = $this->shop->attemptRows;

        $this->assertSame('ignore', $this->orders->rememberCallback($payment));
        $this->assertSame($rows, $this->shop->attemptRows);
    }

    public function foreignCallbacks(): array
    {
        $with = static function (string $path, $value): callable {
            return static function (array $payment) use ($path, $value): array {
                $keys = explode('.', $path);
                if (count($keys) === 2) {
                    $payment[$keys[0]][$keys[1]] = $value;
                } else {
                    $payment[$path] = $value;
                }

                return $payment;
            };
        };

        return [
            'other amount' => [$with('amount', 3024)],
            'other currency' => [$with('currency', 'USD')],
            'unknown attempt' => [$with('metadata.attempt', 9)],
            'other cart' => [$with('metadata.cart_id', 2)],
            'other mode' => [$with('livemode', true)],
            'other payment id' => [$with('id', 'pay_other')],
            'unknown checkout' => [$with('metadata.agentCheckoutId', 'ucs_ffffffffffffffffffffffffffffffff')],
        ];
    }

    /**
     * @dataProvider ordersAtCallback
     */
    public function testASuccessOnAnExistingOrderFollowsItsState(array $order, string $expected): void
    {
        // Bug caught: a late payment reopens an order the merchant cancelled, or a
        // success pays a held order with a second payment.
        $first = $this->body();
        $this->shop->orders[1] = self::order($order);

        $this->assertSame($expected, $this->orders->rememberCallback($this->payment($first, 1, 'SUCCEEDED')));
    }

    public function ordersAtCallback(): array
    {
        return [
            'paid order: the paid-order guard decides' => [['paymentId' => 'pay_other'], 'apply'],
            'cancelled unpaid order' => [['isPaid' => false, 'isCancelled' => true], 'cancelled'],
            'held order' => [['isPaid' => false], 'review'],
        ];
    }

    public function testALockFailureAnswers503WithNoCreate(): void
    {
        // Bug caught: a held lock gives an HTML 500, and MONEI retries forever.
        $this->shop->isLockFailing = true;

        $this->assertSame(['status' => 503, 'body' => ['error' => 'unavailable']], $this->orders->submit($this->request(), 'test'));
        $this->assertSame(['status' => 503, 'body' => ['error' => 'unavailable']], $this->orders->quote($this->quoteRequest(), 'test'));
        $this->assertSame([], $this->shop->creates);
    }

    public function testTheQuoteAndTheOrderWaitOnTheCallbacksCheckoutLock(): void
    {
        // Bug caught: a quote or an order rewrites the cart while a callback of the
        // same checkout settles it, or waits so long that MONEI's call times out.
        $this->orders->quote($this->quoteRequest(), 'test');
        $this->body();

        $lock = AgentOrder::callbackLockName(self::CHECKOUT);
        $this->assertSame([[$lock, 1], [$lock, 4]], $this->shop->locks);
    }

    public function testTheLockNameFitsMysql(): void
    {
        // Bug caught: GET_LOCK refuses a name over 64 characters with the monei_
        // prefix, and every order answers 503.
        $this->assertSame(46, strlen(AgentOrder::callbackLockName(self::CHECKOUT)));
        $this->assertNotSame(AgentOrder::callbackLockName(self::CHECKOUT), AgentOrder::callbackLockName(strtoupper(self::CHECKOUT)));
    }

    /**
     * @dataProvider serverVersions
     */
    public function testOnlyAServerThatKeepsAHeldLockCanSellThroughAgents(string $version, bool $expected): void
    {
        // Bug caught: a distribution suffix is read as the version, so a supported
        // Ubuntu MySQL refuses agent sales, or an old server loses the checkout lock.
        $this->assertSame($expected, AgentOrder::canNestLocks($version));
    }

    public function serverVersions(): array
    {
        return [
            'Ubuntu MySQL 8' => ['8.0.36-0ubuntu0.22.04.1', true],
            'MySQL 5.7.4' => ['5.7.4-log', false],
            'MariaDB behind the 5.5.5 prefix' => ['5.5.5-10.6.12-MariaDB', true],
            'MariaDB 10.0.1' => ['10.0.1-MariaDB-1~trusty', false],
        ];
    }

    public function testTheFingerprintHoldsTheCarrierAndIgnoresLineOrder(): void
    {
        // Bug caught (test 24): two carriers at one price pass the lines check, or a
        // reordered cart is held.
        $lines = [['id' => '42-0', 'quantity' => 2], ['id' => '43-7', 'quantity' => 1]];

        $this->assertSame(
            AgentOrder::linesHash($lines, '1', 'Flat rate'),
            AgentOrder::linesHash(array_reverse($lines), '1', 'Flat rate')
        );
        $this->assertNotSame(AgentOrder::linesHash($lines, '1', 'Flat rate'), AgentOrder::linesHash($lines, '3', 'Express'));
        $this->assertNotSame(AgentOrder::linesHash($lines, '1', 'Flat rate'), AgentOrder::linesHash([['id' => '42-0', 'quantity' => 3]], '1', 'Flat rate'));
    }

    public function testAQuoteAnswers404UnlessItsModeIsTheShopsRegisteredMode(): void
    {
        // Bug caught: a quote is priced while agent sales are off or in the wrong mode.
        $this->assertSame(404, $this->orders->quote($this->quoteRequest(), null)['status']);
        $this->assertSame(404, $this->orders->quote($this->quoteRequest(), 'live')['status']);
        $this->assertNotContains('priceQuote', $this->shop->calls);
    }

    public function testAQuoteWithANegativeAmountAnswers422(): void
    {
        // Bug caught: a negative amount reaches MONEI in a 200 body.
        $this->shop->catalog['42']['net'] = -1;

        $this->assertSame(422, $this->orders->quote($this->quoteRequest(), 'test')['status']);
    }

    /**
     * @dataProvider quoteCurrencies
     */
    public function testAQuoteInACurrencyTheShopCannotChargeSaysPriceChanged(string $shopCurrency, string $requested, array $messages): void
    {
        // Bug caught (test 28, v1.2 Quote): the agent shows a total in a currency
        // the order will refuse, or every EUR quote says the price changed.
        $this->shop->currency = $shopCurrency;

        $answer = $this->orders->quote($this->quoteRequest(['currency' => $requested]), 'test');

        $this->assertSame(200, $answer['status']);
        $this->assertSame($shopCurrency, $answer['body']['currency']);
        $this->assertSame($messages, $answer['body']['messages']);
    }

    public function quoteCurrencies(): array
    {
        return [
            'the shop currency' => ['EUR', 'EUR', []],
            'another v1.2 currency' => ['EUR', 'USD', [['code' => 'price_changed']]],
            'JPY into a EUR shop' => ['EUR', 'JPY', [['code' => 'price_changed']]],
            'JPY in a JPY shop' => ['JPY', 'JPY', [['code' => 'price_changed']]],
        ];
    }

    public function testAQuoteSaysPriceChangedOnceWhenTheShopAlreadySaysIt(): void
    {
        // Bug caught: the agent shows the buyer the same message twice.
        $this->shop->quoteMessages = [['code' => 'price_changed']];

        $answer = $this->orders->quote($this->quoteRequest(['currency' => 'USD']), 'test');

        $this->assertSame([['code' => 'price_changed']], $answer['body']['messages']);
    }

    public function testAQuoteNeverTouchesTheOrderCart(): void
    {
        // Bug caught: a quote reprices the cart whose payment may still pay.
        $this->body();
        $this->shop->calls = [];

        $this->orders->quote($this->quoteRequest(['lines' => [['id' => '43', 'quantity' => 1]]]), 'test');

        $this->assertSame([], array_intersect(['bindCheckout', 'rebuildOrderCart', 'price', 'reserve'], $this->shop->calls));
    }

    /**
     * Overrides with a null value remove the key.
     */
    private function request(array $overrides = []): array
    {
        $request = array_merge([
            'type' => 'agent.order',
            'mode' => 'test',
            'agentShopId' => '00000000-0000-4000-8000-000000000001',
            'agentCheckoutId' => self::CHECKOUT,
            'attempt' => 1,
            'lines' => [['id' => '42', 'quantity' => 2]],
            'currency' => 'EUR',
            'shippingAddress' => ['address_country' => 'ES', 'postal_code' => '28014'],
            'selectedShipping' => 'flat_rate:1',
            'buyer' => ['email' => 'guest@example.com', 'name' => 'Ana García'],
            'expectedTotal' => 3025,
            'sessionId' => 'ucp_bound',
            'submitBefore' => self::NOW + 300,
        ], $overrides);

        return array_filter($request, static function ($value): bool {
            return $value !== null;
        });
    }

    private function quoteRequest(array $overrides = []): array
    {
        $request = $this->request($overrides + ['type' => 'agent.quote']);
        unset($request['attempt'], $request['buyer'], $request['expectedTotal'], $request['sessionId'], $request['submitBefore']);

        return $request;
    }

    private function body(array $overrides = []): array
    {
        return $this->orders->submit($this->request($overrides), 'test')['body'];
    }

    private function bizum(): array
    {
        return ['sessionId' => null, 'bizumPhone' => '+34600000000'];
    }

    /**
     * The verified callback payment of an answer.
     */
    private function payment(array $answer, int $attempt, string $status): array
    {
        return [
            'id' => $answer['paymentId'],
            'amount' => $answer['amount'],
            'currency' => $answer['currency'],
            'status' => $status,
            'livemode' => false,
            'metadata' => ['cart_id' => 1, 'agentCheckoutId' => self::CHECKOUT, 'attempt' => $attempt],
        ];
    }

    private static function order(array $overrides = []): array
    {
        return $overrides + ['isPaid' => true, 'isCancelled' => false, 'paymentId' => null, 'url' => self::ORDER_URL];
    }

    /**
     * As the controllers send it.
     */
    private static function json(array $body): string
    {
        return (string) json_encode($body, JSON_UNESCAPED_SLASHES);
    }
}
