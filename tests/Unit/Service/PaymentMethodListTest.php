<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Monei\PaymentMethodList;
use PsMonei\Tests\Unit\Service\Fake\InMemoryPaymentMethodStore;

/**
 * When the module asks MONEI for the payment methods, and what the checkout shows in
 * between. Every test names the bug it catches.
 *
 * One page request is one new PaymentMethodList on the same store. The class catches
 * every exception, also a failed assertion inside a fetch: assert after the call.
 */
class PaymentMethodListTest extends TestCase
{
    private const KEY = 'pk_test_first';
    private const KEY_HASH = '1e83f486df5f27847bb59c1f6b339dcdc36bbf32db98c01609a90516d8ed58c7';
    private const OTHER_KEY = 'pk_test_second';
    private const NOW = 1798480000;

    private const CARD_BODY = '{"accountId":"acc_1","paymentMethods":["card"],"metadata":{"card":{"brands":["visa"]}}}';
    private const BIZUM_BODY = '{"accountId":"acc_1","paymentMethods":["bizum"]}';

    private const CARD = ['methods' => ['card'], 'cardBrands' => ['visa']];
    private const BIZUM = ['methods' => ['bizum'], 'cardBrands' => []];
    private const NOTHING = ['methods' => [], 'cardBrands' => []];

    /** @var InMemoryPaymentMethodStore */
    private $store;
    /** @var array Answers of the next MONEI calls, in order: a response, an exception, or a callable that runs during the call and returns one */
    private $responses = [];
    /** @var string[] The key of each MONEI call */
    private $calls = [];
    /** @var string[] */
    private $logs = [];
    /** @var bool */
    private $isLogBroken = false;
    /** @var int */
    private $now = self::NOW;

    protected function setUp(): void
    {
        $this->store = new InMemoryPaymentMethodStore();
    }

    public function offInMonei(): array
    {
        return [
            'a 400' => [self::response(400)],
            'an empty list' => [self::response(200, '{"paymentMethods":[]}')],
        ];
    }

    /**
     * @dataProvider offInMonei
     */
    public function testAllMethodsOffHidesThemAtOnceAndAnOutageDoesNotBringThemBack(array $off): void
    {
        // Bug caught: "all off" is read as an outage, or an outage brings the deleted list back.
        $this->responses = [self::response(200, self::CARD_BODY), $off, self::response(503)];
        $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY));

        $this->now = self::NOW + 300;
        $this->assertSame(self::NOTHING, $this->newRequest()->forCheckout(self::KEY));

        $this->now = self::NOW + 599;
        $this->assertSame(self::NOTHING, $this->newRequest()->forCheckout(self::KEY));
        $this->assertCount(2, $this->calls);

        $this->now = self::NOW + 600;
        $this->assertSame(self::NOTHING, $this->newRequest()->forCheckout(self::KEY));
        $this->assertCount(3, $this->calls);
    }

    public function failures(): array
    {
        return [
            'network error' => [new \RuntimeException('timeout')],
            'a 503' => [self::response(503)],
            'a 401' => [self::response(401)],
            'a 200 with an HTML body' => [self::response(200, '<html>Maintenance</html>')],
        ];
    }

    /**
     * @dataProvider failures
     *
     * @param array|\Throwable $failure
     */
    public function testFailuresKeepTheLastGoodListForOneHourAndNotLonger($failure): void
    {
        // Bug caught: a failure hides the methods at once, or extends the hour.
        $this->responses = [self::response(200, self::CARD_BODY), $failure, $failure, $failure];
        $this->newRequest()->forCheckout(self::KEY);

        foreach ([300, 1800, 3599] as $age) {
            $this->now = self::NOW + $age;
            $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY), $age . ' s');
        }
        $this->assertCount(4, $this->calls);

        $this->now = self::NOW + 3600;
        $this->assertSame(self::NOTHING, $this->newRequest()->forCheckout(self::KEY));
    }

    public function rejections(): array
    {
        return ['a 401' => [401], 'a 403' => [403]];
    }

    /**
     * @dataProvider rejections
     */
    public function testARejectedKeyWithAUsableListIsAskedAgainAfterFiveMinutes(int $status): void
    {
        // Bug caught: one false 401 empties the checkout, or slows the next refreshes down.
        $this->responses = [
            self::response(200, self::CARD_BODY),
            self::response($status),
            self::response(200, self::CARD_BODY),
            self::response(200, self::BIZUM_BODY),
        ];
        $this->newRequest()->forCheckout(self::KEY);

        foreach ([[300, 2], [599, 2], [600, 3], [899, 3]] as [$age, $calls]) {
            $this->now = self::NOW + $age;
            $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY), $age . ' s');
            $this->assertCount($calls, $this->calls, $age . ' s');
        }

        $this->now = self::NOW + 900;
        $this->assertSame(self::BIZUM, $this->newRequest()->forCheckout(self::KEY));
    }

    public function testARejectedKeyWithoutAListIsAskedAgainAfterOneHour(): void
    {
        // Bug caught: a shop with a wrong key calls MONEI at each checkout, or the
        // merchant sees no rejected-key notice, or sees it after the key works again.
        $this->responses = [self::response(401), self::response(200, self::CARD_BODY)];
        $this->assertFalse($this->newRequest()->isKeyRejected(self::KEY));
        $this->assertSame(self::NOTHING, $this->newRequest()->forCheckout(self::KEY));
        $this->assertTrue($this->newRequest()->isKeyRejected(self::KEY));

        $this->now = self::NOW + 3599;
        $this->assertSame(self::NOTHING, $this->newRequest()->forCheckout(self::KEY));
        $this->assertCount(1, $this->calls);

        $this->now = self::NOW + 3600;
        $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY));
        $this->assertFalse($this->newRequest()->isKeyRejected(self::KEY));
    }

    public function testAListWhoseHourEndsDuringTheCallIsNotShown(): void
    {
        // Bug caught: the age of the list is taken before a slow call, so the checkout shows
        // a list that is too old, and calls MONEI every 5 minutes for a rejected key.
        $this->responses = [self::response(200, self::CARD_BODY), $this->answerAfter(5, self::response(401)), self::response(200, self::BIZUM_BODY)];
        $this->newRequest()->forCheckout(self::KEY);

        $this->now = self::NOW + 3598;
        $this->assertSame(self::NOTHING, $this->newRequest()->forCheckout(self::KEY));

        $this->now = self::NOW + 3603 + 3599;
        $this->assertSame(self::NOTHING, $this->newRequest()->forCheckout(self::KEY));
        $this->assertCount(2, $this->calls);

        $this->now = self::NOW + 3603 + 3600;
        $this->assertSame(self::BIZUM, $this->newRequest()->forCheckout(self::KEY));
    }

    public function testASecondKeyNeverSeesTheListOrThePauseOfTheFirst(): void
    {
        // Bug caught: the list of the old key, or the live list in test mode.
        $this->responses = [self::response(200, self::CARD_BODY), self::response(401), self::response(503)];
        $this->newRequest()->forCheckout(self::KEY);
        $this->now = self::NOW + 300;
        $request = $this->newRequest();
        $this->assertSame(self::CARD, $request->forCheckout(self::KEY));

        $this->assertSame(self::NOTHING, $request->forCheckout(self::OTHER_KEY));
        $this->assertFalse($request->isKeyRejected(self::OTHER_KEY));
        $this->assertSame([self::KEY, self::KEY, self::OTHER_KEY], $this->calls);
        // The store gets the hash and never the key.
        $this->assertSame(self::KEY_HASH, array_keys($this->store->rows)[0]);
    }

    public function testAnOutageWithoutAListCostsOneCallInARequestAndOneCallInThirtySeconds(): void
    {
        // Bug caught: four slow calls in a row on one page, or a short outage hides the
        // methods for 1 h. The 30 s count from the end of the call.
        $this->responses = [$this->answerAfter(5, self::response(503)), self::response(200, self::CARD_BODY)];
        $request = $this->newRequest();
        $this->assertSame(self::NOTHING, $request->forCheckout(self::KEY));
        $this->assertSame(self::NOTHING, $request->forCheckout(self::KEY));

        $this->now = self::NOW + 5 + 29;
        $this->assertSame(self::NOTHING, $this->newRequest()->forCheckout(self::KEY));
        $this->assertCount(1, $this->calls);

        $this->now = self::NOW + 5 + 30;
        $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY));
    }

    public function testOneRequestRefreshesAndTheOthersGetTheStoredList(): void
    {
        // Bug caught: each waiting buyer calls MONEI.
        $this->responses = [self::response(200, self::CARD_BODY)];
        $this->newRequest()->forCheckout(self::KEY);
        $this->now = self::NOW + 300;

        $duringTheCall = null;
        $this->responses = [function () use (&$duringTheCall): array {
            $duringTheCall = $this->newRequest()->forCheckout(self::KEY);

            return self::response(200, self::BIZUM_BODY);
        }];

        $this->assertSame(self::BIZUM, $this->newRequest()->forCheckout(self::KEY));
        $this->assertSame(self::CARD, $duringTheCall);
        $this->assertCount(2, $this->calls);
    }

    public function testARequestThatDiedStopsTheRefreshForThirtySecondsOnly(): void
    {
        // Bug caught: a dead request stops the refresh.
        $this->responses = [self::response(200, self::CARD_BODY)];
        $this->newRequest()->forCheckout(self::KEY);
        $this->now = self::NOW + 300;
        $this->dieDuringTheCall();

        $this->responses = [self::response(200, self::BIZUM_BODY)];
        $this->now = self::NOW + 329;
        $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY));
        $this->now = self::NOW + 330;
        $this->assertSame(self::BIZUM, $this->newRequest()->forCheckout(self::KEY));
    }

    public function testAClaimDoesNotHideTheMethodsWhenTheHourEnds(): void
    {
        // Bug caught: the list expires during a claim, and buyers see no methods until
        // the claim ends.
        $this->responses = [self::response(200, self::CARD_BODY)];
        $this->newRequest()->forCheckout(self::KEY);
        $this->now = self::NOW + 3590;
        $this->dieDuringTheCall();

        $this->responses = [self::response(200, self::BIZUM_BODY)];
        $this->now = self::NOW + 3605;
        $this->assertSame(self::BIZUM, $this->newRequest()->forCheckout(self::KEY));
    }

    public function storedAnswers(): array
    {
        return [
            'a list that is not due' => [self::response(200, self::CARD_BODY)],
            'the pause of a rejected key' => [self::response(401)],
        ];
    }

    /**
     * @dataProvider storedAnswers
     */
    public function testTheRefreshButtonAsksAtOnceAndTheCheckoutAsksAgainAfterOneMinute(array $stored): void
    {
        // Bug caught: the refresh shows the old list, or an old list that MONEI repeats
        // just after a change stays at the checkout for 5 minutes.
        $this->responses = [$stored, $this->answerAfter(5, self::response(200, self::BIZUM_BODY)), self::response(200, self::CARD_BODY)];
        $this->newRequest()->forCheckout(self::KEY);

        $this->now = self::NOW + 10;
        $request = $this->newRequest();
        $this->assertSame(['result' => 'methods', 'methods' => ['bizum'], 'accountId' => 'acc_1'], $request->ask(self::KEY));
        $this->assertSame(self::BIZUM, $request->forCheckout(self::KEY));

        $this->now = self::NOW + 15 + 59;
        $this->assertSame(self::BIZUM, $this->newRequest()->forCheckout(self::KEY));
        $this->assertCount(2, $this->calls);

        $this->now = self::NOW + 15 + 60;
        $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY));
    }

    public function testAFailedRefreshLeavesTheEntryAsItWas(): void
    {
        // Bug caught: a failed click hides the methods or extends a pause.
        $this->responses = [self::response(200, self::CARD_BODY), self::response(401)];
        $this->newRequest()->forCheckout(self::KEY);
        $before = $this->store->rows;

        $this->now = self::NOW + 10;
        $this->assertSame(['result' => 'key_rejected', 'methods' => [], 'accountId' => null], $this->newRequest()->ask(self::KEY));
        $this->assertSame($before, $this->store->rows);
    }

    public function testAFailedSaveKeepsTheListAndLetsTheNextCheckoutAsk(): void
    {
        // Bug caught: a save in an outage hides the methods, or the shop waits 5 minutes
        // for the list of the saved settings.
        $this->responses = [self::response(200, self::CARD_BODY), self::response(503), self::response(503)];
        $this->newRequest()->forCheckout(self::KEY);

        $this->now = self::NOW + 10;
        $this->assertSame(['result' => 'no_answer', 'methods' => [], 'accountId' => null], $this->newRequest()->askOnSave(self::KEY));
        $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY));
        $this->assertCount(3, $this->calls);
    }

    public function testAFreshAnswerOfASaveIsStoredAndTheCheckoutAsksAgainAfterOneMinute(): void
    {
        // Bug caught: the checkout shows the old list after a save, or keeps an old list
        // that MONEI repeated for 5 minutes.
        $this->responses = [self::response(200, self::CARD_BODY), self::response(400), self::response(200, self::BIZUM_BODY)];
        $this->newRequest()->forCheckout(self::KEY);

        $this->assertSame(['result' => 'none', 'methods' => [], 'accountId' => null], $this->newRequest()->askOnSave(self::KEY));
        $this->now = self::NOW + 59;
        $this->assertSame(self::NOTHING, $this->newRequest()->forCheckout(self::KEY));
        $this->assertCount(2, $this->calls);

        $this->now = self::NOW + 60;
        $this->assertSame(self::BIZUM, $this->newRequest()->forCheckout(self::KEY));
    }

    public function testASlowOldAnswerDoesNotReplaceANewerOne(): void
    {
        // Bug caught: the start time is read after the call, or a slow old answer wins
        // and brings back a method that is off, also after a later failure.
        $this->responses = [
            function (): array {
                $this->now += 2;
                $this->newRequest()->ask(self::KEY);
                ++$this->now;
                $this->newRequest()->askOnSave(self::KEY);

                return self::response(200, self::CARD_BODY);
            },
            self::response(200, self::BIZUM_BODY),
            self::response(503),
            self::response(503),
        ];
        $this->newRequest()->forCheckout(self::KEY);

        $this->assertSame(self::BIZUM, $this->newRequest()->forCheckout(self::KEY));
    }

    public function testASlowOldFailureReturnsTheNewerListAndDoesNotChangeTheEntry(): void
    {
        // Bug caught: the buyer of the slow request sees no methods, or the old failure
        // replaces the newer result.
        $this->responses = [
            function (): array {
                $this->now += 2;
                $this->newRequest()->ask(self::KEY);

                return self::response(401);
            },
            self::response(200, self::BIZUM_BODY),
        ];

        $this->assertSame(self::BIZUM, $this->newRequest()->forCheckout(self::KEY));
        $this->assertFalse($this->newRequest()->isKeyRejected(self::KEY));
    }

    public function testALaterRejectionDoesNotBlockAGoodAnswer(): void
    {
        // Bug caught: one false 401 hides the methods for 1 h.
        $this->responses = [
            function (): array {
                $this->now += 2;
                $this->newRequest()->forCheckout(self::KEY);

                return self::response(200, self::CARD_BODY);
            },
            self::response(401),
        ];
        $this->newRequest()->forCheckout(self::KEY);

        $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY));
        $this->assertCount(2, $this->calls);
    }

    public function testAnUnknownMethodDoesNotHideTheKnownOnes(): void
    {
        // Bug caught: a new MONEI method hides all methods, as with the model of the SDK.
        $this->responses = [self::response(200, '{"paymentMethods":["card",7,"brandNew","bizum"],"metadata":{"card":{"brands":["visa",null,"mastercard"]}}}')];

        $this->assertSame(
            ['methods' => ['card', 'brandNew', 'bizum'], 'cardBrands' => ['visa', 'mastercard']],
            $this->newRequest()->forCheckout(self::KEY)
        );
    }

    public function testABrokenStoreCostsOneCallInARequestAndBreaksNothing(): void
    {
        // Bug caught: files deployed before the upgrade script break the checkout or the
        // settings page, or a log in the same broken database does.
        $this->store->brokenMethods = ['find', 'claim', 'saveAnswer', 'saveFailure'];
        $this->isLogBroken = true;
        $this->responses = [
            self::response(200, self::CARD_BODY),
            self::response(200, self::BIZUM_BODY),
            self::response(503),
            new \RuntimeException('timeout'),
        ];

        $request = $this->newRequest();
        $this->assertSame(self::CARD, $request->forCheckout(self::KEY));
        $this->assertSame(self::CARD, $request->forCheckout(self::KEY));
        $this->assertCount(1, $this->calls);

        $this->assertSame(['result' => 'methods', 'methods' => ['bizum'], 'accountId' => 'acc_1'], $request->ask(self::KEY));
        $this->assertSame(['result' => 'no_answer', 'methods' => [], 'accountId' => null], $request->askOnSave(self::KEY));
        $this->assertFalse($request->isKeyRejected(self::KEY));

        $requestInAnOutage = $this->newRequest();
        $this->assertSame(self::NOTHING, $requestInAnOutage->forCheckout(self::KEY));
        $this->assertSame(self::NOTHING, $requestInAnOutage->forCheckout(self::KEY));
        $this->assertCount(4, $this->calls);
    }

    public function testAStoreThatCannotBeWrittenStillGivesTheStoredList(): void
    {
        // Bug caught: a read-only database breaks the checkout, or each buyer calls MONEI.
        $this->responses = [self::response(200, self::CARD_BODY)];
        $this->newRequest()->forCheckout(self::KEY);
        $this->store->brokenMethods = ['claim', 'saveAnswer', 'saveFailure'];

        $this->now = self::NOW + 300;
        $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY));
        $this->assertCount(1, $this->calls);
    }

    public function testAStoreThatBreaksDuringAnOutageStillGivesTheStoredList(): void
    {
        // Bug caught: the read after a failed call throws, and a usable list that was
        // already read is lost.
        $this->responses = [self::response(200, self::CARD_BODY), function (): array {
            $this->store->brokenMethods = ['find'];

            return self::response(503);
        }];
        $this->newRequest()->forCheckout(self::KEY);

        $this->now = self::NOW + 300;
        $this->assertSame(self::CARD, $this->newRequest()->forCheckout(self::KEY));
    }

    public function testAFailedCallIsLoggedWithItsClassAndCodeOrItsStatus(): void
    {
        // Bug caught: the methods go from the checkout and the log does not say why.
        $this->responses = [new \InvalidArgumentException('any message', 12), self::response(503)];
        $this->newRequest()->forCheckout(self::KEY);
        $this->now = self::NOW + 30;
        $this->newRequest()->forCheckout(self::KEY);

        $this->assertSame([
            '[MONEI] Get payment methods failed [error=InvalidArgumentException, code=12]',
            '[MONEI] Get payment methods failed [status=503]',
        ], $this->logs);
    }

    private function newRequest(): PaymentMethodList
    {
        return new PaymentMethodList(
            $this->store,
            function (string $apiKey): array {
                $this->calls[] = $apiKey;
                $response = array_shift($this->responses);
                if (is_callable($response)) {
                    $response = $response();
                }
                if ($response instanceof \Throwable) {
                    throw $response;
                }

                return $response;
            },
            function (): int {
                return $this->now;
            },
            function (string $message): void {
                if ($this->isLogBroken) {
                    throw new \RuntimeException('no table');
                }
                $this->logs[] = $message;
            }
        );
    }

    /**
     * A checkout whose PHP process ends during the call: what it stored before the
     * call stays, and it stores nothing after it.
     */
    private function dieDuringTheCall(): void
    {
        $rows = [];
        $this->responses = [function () use (&$rows): array {
            $rows = $this->store->rows;

            return self::response(503);
        }];
        $this->newRequest()->forCheckout(self::KEY);
        $this->store->rows = $rows;
    }

    private function answerAfter(int $seconds, array $response): callable
    {
        return function () use ($seconds, $response): array {
            $this->now += $seconds;

            return $response;
        };
    }

    private static function response(int $status, string $body = ''): array
    {
        return ['status' => $status, 'body' => $body];
    }
}
