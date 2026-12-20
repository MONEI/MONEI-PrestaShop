<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service\Agent;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Agent\AgentRegistration;
use PsMonei\Service\Monei\ConnectService;
use PsMonei\Tests\Unit\Service\Fake\InMemoryConfigurationStore;

/**
 * The port of Woo AgentRegistrationTest: the toggle, the registration of each mode
 * with its own key, the retry of failures that may pass later, and the races of a
 * registration call against key rotation, the toggle and Disconnect. Every test
 * names the bug it catches.
 *
 * The shop is in test mode, connected (mk_) in both modes, and MONEI is available.
 */
class AgentRegistrationTest extends TestCase
{
    private const SECRET = 'mksec_agent_shop_contract_test';
    private const SHOP = '00000000-0000-4000-8000-000000000001';
    private const NOW = 1796040000;
    private const GROUP = 1;
    private const STORE = 2;

    /** @var InMemoryConfigurationStore */
    private $store;
    /** @var AgentRegistration */
    private $registration;
    /** @var array[] Answers of the next MONEI calls, in order; a callable runs during its call */
    private $responses = [];
    /** @var array[] [path, args] of each MONEI call */
    private $requests = [];
    /** @var int */
    private $now = self::NOW;
    /** @var bool */
    private $isLockFailing = false;

    protected function setUp(): void
    {
        $this->store = new InMemoryConfigurationStore();
        $this->store->globals['MONEI_AGENT_AVAILABILITY'] = (string) json_encode(['status' => 'yes', 'expiresAt' => self::NOW + 3600]);
        foreach ([
            'MONEI_PRODUCTION_MODE' => '0',
            'MONEI_TEST_API_KEY' => 'mk_test',
            'MONEI_TEST_SIGNING_SECRET' => self::SECRET,
            'MONEI_API_KEY' => 'mk_live',
            'MONEI_SIGNING_SECRET' => self::SECRET,
        ] as $key => $value) {
            $this->setShopValue($key, $value);
        }
        $this->registration = $this->registration(self::GROUP, self::STORE);
    }

    public function testAvailabilityIsAskedWithoutAKeyAndCachedForAnHourAndASaveAsksAgain(): void
    {
        // Bug caught: every back-office load calls MONEI, or a merchant who saw "no"
        // cannot get a fresh answer by saving the settings.
        $this->store->globals = [];
        $this->responses = [self::response(404), self::response(200), self::response(200)];

        $this->assertFalse($this->registration->isAvailable());
        $this->assertSame([['/agent-shops/availability', ['method' => 'GET']]], $this->requests);

        $this->now = self::NOW + 3599;
        $this->assertFalse($this->registration(self::GROUP, self::STORE)->isAvailable());
        $this->assertCount(1, $this->requests);

        $this->now = self::NOW + 3600;
        $this->assertTrue($this->registration(self::GROUP, self::STORE)->isAvailable());
        $this->assertCount(2, $this->requests);

        $this->registration->clearAvailability();
        $this->assertTrue($this->registration->isAvailable());
        $this->assertCount(3, $this->requests);
    }

    public function testAnAvailabilityOutageRefusesTurningOnAgentSales(): void
    {
        // Bug caught: an outage turns the toggle on with no AgentShop behind it.
        $this->store->globals = [];
        $this->responses = [self::response(503)];

        $this->assertFalse($this->registration->saveToggle(true));
        $this->assertFalse($this->registration->isEnabled());
        $this->assertSame([['/agent-shops/availability', ['method' => 'GET']]], $this->requests);
    }

    public function testAnAvailabilityOutageKeepsAToggleThatIsAlreadyOn(): void
    {
        // Bug caught: every settings save during an outage tells the merchant that
        // agent sales could not be turned on, although they are on.
        $this->responses = [self::response(200, true)];
        $this->registration->saveToggle(true);
        $this->store->globals['MONEI_AGENT_AVAILABILITY'] = (string) json_encode(['status' => 'no', 'expiresAt' => self::NOW + 3600]);

        $this->assertTrue($this->registration(self::GROUP, self::STORE)->saveToggle(true));
        $this->assertTrue($this->registration->isRegistered('test'));
        $this->assertCount(1, $this->requests);
    }

    public function testOptOutDoesNotDependOnAvailabilityAndRetriesTheDisable(): void
    {
        // Bug caught: a merchant cannot turn agent sales off while MONEI answers "no".
        $this->responses = [self::response(200, true), self::response(503), self::response(200)];
        $this->registration->saveToggle(true);
        $this->store->globals['MONEI_AGENT_AVAILABILITY'] = (string) json_encode(['status' => 'no', 'expiresAt' => self::NOW + 3600]);

        $this->assertTrue($this->registration(self::GROUP, self::STORE)->saveToggle(false));
        $this->assertFalse($this->registration->isEnabled());
        $this->assertPut(1, 'mk_test', false);
        $this->assertFalse($this->registration->state('test')['pending']);

        $this->assertTrue($this->registration->retry());
        $this->assertPut(2, 'mk_test', false);
        $this->assertCount(3, $this->requests);
    }

    public function testAConnectSwitchRegistersOnceWithTheNewKey(): void
    {
        // Contract item 18. Bug caught: MONEI keeps signing with the old key.
        $this->responses = [self::response(200, true), self::response(200, true)];
        $this->registration->saveToggle(true);
        $this->setShopValue('MONEI_TEST_API_KEY', 'mk_test_new');
        $this->setShopValue('MONEI_TEST_SIGNING_SECRET', 'new-test-secret');

        $this->registration->afterSwitch('test');

        $this->assertCount(2, $this->requests);
        $this->assertPut(1, 'mk_test_new', true);
        $this->assertSame('new-test-secret', $this->registration->signingSecret('test'));
    }

    public function testAConnectSwitchWithTheToggleOffSendsNothing(): void
    {
        // Bug caught: a merchant who never opted in is registered by a reconnect.
        $this->registration->afterSwitch('test');
        $this->registration->afterSwitch('live');

        $this->assertSame([], $this->requests);
    }

    public function testAFailedRotationKeepsTheRegisteredSecretAndIsRetriedAtMostOncePerMinute(): void
    {
        // Bug caught: the shop refuses MONEI's signatures during a rotation, or a
        // failure is retried on every back-office load.
        $this->responses = [self::response(200, true)];
        $this->registration->saveToggle(true);

        $this->setShopValue('MONEI_TEST_API_KEY', 'mk_test_new');
        $this->setShopValue('MONEI_TEST_SIGNING_SECRET', 'new-test-secret');
        $this->setShopValue('MONEI_API_KEY', 'mk_live_new');
        $this->responses = [self::response(503), self::response(200, true)];
        $this->registration->afterSwitch('test');
        $this->registration->afterSwitch('live');
        $this->assertSame(self::SECRET, $this->registration->signingSecret('test'));
        $this->assertTrue($this->registration->state('test')['pending']);
        $this->assertTrue($this->registration->isRegistered('live'));

        $this->responses = [self::response(503), self::response(200, true)];
        $this->assertTrue($this->registration->retry());
        $this->now = self::NOW + 59;
        $this->assertFalse($this->registration->retry());
        $this->assertSame(self::SECRET, $this->registration->signingSecret('test'));

        $this->now = self::NOW + 60;
        $this->assertTrue($this->registration->retry());
        $this->assertSame('new-test-secret', $this->registration->signingSecret('test'));
        $this->assertSame(self::SHOP, $this->registration->state('test')['agentShopId']);

        $this->now = self::NOW + 120;
        $this->assertFalse($this->registration->retry());
        $this->assertSame(['mk_test', 'mk_test_new', 'mk_live_new', 'mk_test_new', 'mk_test_new'], $this->authorizations());
        $this->assertPut(0, 'mk_test', true);
    }

    public function testAShopThatKeepsFailingDoesNotStarveTheRetryOfAnother(): void
    {
        // Bug caught: one shop's retry every minute takes the only slot, and another
        // shop of the installation is never registered.
        foreach (['MONEI_TEST_API_KEY' => 'mk_test', 'MONEI_TEST_SIGNING_SECRET' => self::SECRET] as $key => $value) {
            $this->store->set($key, $value, self::GROUP, 3);
        }
        $other = $this->registration(self::GROUP, 3);
        $this->responses = [self::response(503), self::response(503), self::response(503), self::response(200, true)];
        $this->registration->saveToggle(true);
        $other->saveToggle(true);

        $this->assertTrue($this->registration->retry());
        $this->assertTrue($other->retry());
        $this->assertFalse($this->registration->retry());
        $this->assertTrue($other->isRegistered('test'));
    }

    public function testAnOldEnableResponseCannotLeaveMoneiSigningWithARetiredKey(): void
    {
        // Bug caught: the old key's enable lands last, and MONEI signs with a retired key.
        $this->responses = [
            function () {
                $this->setShopValue('MONEI_TEST_API_KEY', 'mk_test_new');
                $this->setShopValue('MONEI_TEST_SIGNING_SECRET', 'new-test-secret');
                $this->registration->afterSwitch('test');

                return self::response(200, true);
            },
            self::response(200, true),
            self::response(503),
            self::response(200, true),
        ];

        $this->registration->saveToggle(true);
        $this->assertCount(3, $this->requests);
        $this->assertPut(2, 'mk_test_new', true);
        $this->assertTrue($this->registration->state('test')['pending']);

        $this->registration->retry();
        $this->assertPut(3, 'mk_test_new', true);
        $this->assertSame('new-test-secret', $this->registration->signingSecret('test'));
    }

    /**
     * @dataProvider rejectedStatuses
     */
    public function testARejectedKeyNeedsAReconnectAndIsNotRetried(int $status): void
    {
        // Bug caught: a revoked key is retried forever, or the merchant is not told to reconnect.
        $this->responses = [self::response($status)];
        $this->registration->saveToggle(true);

        $this->assertTrue($this->registration->needsReconnect());
        $this->assertFalse($this->registration->retry());
        $this->assertCount(1, $this->requests);
    }

    public function rejectedStatuses(): array
    {
        return ['401' => [401], '403' => [403]];
    }

    /**
     * @dataProvider finalErrors
     */
    public function testAFinalRegistrationErrorStaysVisibleAndIsNotSentAgain(int $status, string $code): void
    {
        // Bug caught: a retry storm against MONEI, or a silent loss of registration.
        $this->responses = [self::response($status)];
        $this->registration->saveToggle(true);
        $this->now = self::NOW + 60;
        $this->assertFalse($this->registration->retry());
        $this->registration->saveToggle(true);
        $this->registration->modeChanged('test');

        $this->assertCount(1, $this->requests);
        $this->assertSame([$code], $this->registration->errors());
        $this->assertFalse($this->registration->needsReconnect());
    }

    public function finalErrors(): array
    {
        return ['400' => [400, 'rejected'], '409' => [409, 'otherAccount']];
    }

    /**
     * @dataProvider transientStatuses
     */
    public function testATransientFailureIsRetried(int $status): void
    {
        // Bug caught: rate limiting or a lost connection stops registration for good.
        $this->responses = [self::response($status), self::response(200, true)];
        $this->registration->saveToggle(true);
        $this->assertTrue($this->registration->state('test')['pending']);
        $this->assertSame([], $this->registration->errors());

        $this->registration->retry();
        $this->assertTrue($this->registration->isRegistered('test'));
    }

    public function transientStatuses(): array
    {
        return ['no answer' => [0], 'rate limited' => [429]];
    }

    public function testToggleOffAndDeregisterAllDisableEveryModeWithItsOwnKey(): void
    {
        // Bug caught: a mode stays advertised to agents after opt-out or Disconnect.
        $this->responses = [self::response(200, true), self::response(200, true), self::response(200), self::response(200)];
        $this->registration->saveToggle(true);
        $this->registration->afterSwitch('live');
        $this->registration->saveToggle(false);
        $this->assertPut(2, 'mk_test', false);
        $this->assertPut(3, 'mk_live', false);
        $this->assertFalse($this->registration->isEnabled());

        $this->responses = [self::response(200, true), self::response(200, true), self::response(503), self::response(200)];
        $this->registration->saveToggle(true);
        $this->registration->afterSwitch('live');
        $this->assertFalse($this->registration->deregisterAll());
        $this->assertPut(6, 'mk_test', false);
        $this->assertPut(7, 'mk_live', false);
        $this->disconnect();

        $this->assertFalse($this->registration->retry());
        $this->assertCount(8, $this->requests);
        $this->assertFalse($this->registration->isEnabled());
        foreach (['test', 'live'] as $mode) {
            $this->assertSame([], $this->registration->state($mode));
            $this->assertSame('', $this->registration->signingSecret($mode));
        }
    }

    public function testADeregisterWithoutTheLockStillDropsTheLocalSecret(): void
    {
        // Bug caught: a lock timeout during Disconnect leaves a retired signing secret
        // that still verifies agent calls.
        $this->responses = [self::response(200, true)];
        $this->registration->saveToggle(true);
        $this->isLockFailing = true;

        $this->assertFalse($this->registration->deregisterAll());
        $this->assertSame([], $this->registration->state('test'));
        $this->assertCount(1, $this->requests);
    }

    public function testReplacingAConnectedKeyDisablesWithTheOldKeyAndAsksForAReconnect(): void
    {
        // Bug caught: the old key's AgentShop stays on at MONEI, or the manual key is
        // sent every minute although MONEI refuses it.
        $this->responses = [self::response(200, true), self::response(503)];
        $this->registration->saveToggle(true);
        $this->setShopValue('MONEI_TEST_API_KEY', 'pk_manual');

        $this->assertFalse($this->registration->retireMode('test', 'mk_test'));
        $this->assertPut(1, 'mk_test', false);
        $this->assertFalse($this->registration->isRegistered('test'));
        $this->assertSame(['httpStatus' => 401], $this->registration->state('test'));
        $this->assertTrue($this->registration->needsReconnect());
        $this->assertFalse($this->registration->retry());
        $this->assertCount(2, $this->requests);
    }

    public function testALateDisableCannotLeaveTheReenabledProfileOff(): void
    {
        // Bug caught: the toggle shows on while MONEI has the AgentShop off.
        $this->responses = [
            self::response(200, true),
            function () {
                $this->registration->saveToggle(true);

                return self::response(200);
            },
            self::response(200, true),
            self::response(200, true),
        ];

        $this->registration->saveToggle(true);
        $this->registration->saveToggle(false);

        $this->assertCount(4, $this->requests);
        $this->assertPut(3, 'mk_test', true);
        $this->assertTrue($this->registration->isRegistered('test'));
    }

    public function testAStaleDisableAnswerCannotHideANewerDisableThatFailed(): void
    {
        // Bug caught: a disable sent before an on/off flip answers last, drops the
        // retry of the newer failed disable, and the AgentShop stays on at MONEI.
        $this->responses = [
            self::response(200, true),
            function () {
                $this->registration->saveToggle(true);
                $this->registration->saveToggle(false);

                return self::response(200);
            },
            self::response(200, true),
            self::response(503),
            self::response(200),
        ];
        $this->registration->saveToggle(true);
        $this->registration->saveToggle(false);
        $this->assertFalse($this->registration->state('test')['pending']);

        $this->registration->retry();
        $this->assertCount(5, $this->requests);
        $this->assertPut(4, 'mk_test', false);
    }

    public function testAShopWithoutASigningSecretIsNotRegistered(): void
    {
        // Bug caught: MONEI advertises a shop that refuses every signed agent call.
        $this->setShopValue('MONEI_TEST_SIGNING_SECRET', '');

        $this->registration->saveToggle(true);

        $this->assertSame([], $this->requests);
        $this->assertTrue($this->registration->needsReconnect());
    }

    public function testReenablingInTestModeRetiresAStaleLiveDisableRetry(): void
    {
        // Bug caught: a queued disable turns live off after the merchant opted in
        // again, or the 503 disable that MONEI may have applied keeps live off after
        // the switch to live.
        $this->responses = [
            self::response(200, true),
            self::response(200, true),
            self::response(200),
            self::response(503),
            self::response(200, true),
            self::response(200, true),
        ];
        $this->registration->saveToggle(true);
        $this->registration->afterSwitch('live');
        $this->registration->saveToggle(false);
        $this->assertFalse($this->registration->state('live')['pending']);

        $this->registration->saveToggle(true);
        $this->registration->retry();

        $this->assertArrayNotHasKey('pending', $this->registration->state('live'));
        $this->assertSame(self::SHOP, $this->registration->state('live')['agentShopId']);
        $this->assertCount(5, $this->requests);

        $this->setShopValue('MONEI_PRODUCTION_MODE', '1');
        $this->registration->modeChanged('live');

        $this->assertCount(6, $this->requests);
        $this->assertPut(5, 'mk_live', true);
        $this->assertTrue($this->registration->isRegistered('live'));
    }

    /**
     * @dataProvider lateDisableAnswers
     */
    public function testALateDisableOfTheOtherModeIsRegisteredAgainOnTheSwitch(array $answer): void
    {
        // Bug caught: the live disable answers after the toggle came back on in test
        // mode, so live reads registered while MONEI has it off, and the switch to
        // live sends nothing.
        $this->responses = [
            self::response(200, true),
            self::response(200, true),
            self::response(200),
            function () use ($answer) {
                $this->registration->saveToggle(true);

                return $answer;
            },
            self::response(200, true),
            self::response(200, true),
        ];
        $this->registration->saveToggle(true);
        $this->registration->afterSwitch('live');
        $this->registration->saveToggle(false);
        $this->assertCount(5, $this->requests);

        $this->setShopValue('MONEI_PRODUCTION_MODE', '1');
        $this->registration->modeChanged('live');

        $this->assertCount(6, $this->requests);
        $this->assertPut(5, 'mk_live', true);
        $this->assertTrue($this->registration->isRegistered('live'));
    }

    public function lateDisableAnswers(): array
    {
        return [
            'applied' => [self::response(200)],
            'a 2xx with a malformed body' => [['status' => 200, 'body' => []]],
        ];
    }

    public function testALateDisableOfTheOtherModeAlsoMarksItsNewerRegistration(): void
    {
        // Bug caught: the live disable answers after a reconnect registered live with a
        // new key, so MONEI has live off while the shop reads it registered, and the
        // switch to live sends nothing.
        $this->responses = [
            self::response(200, true),
            self::response(200, true),
            self::response(200),
            function () {
                $this->registration->saveToggle(true);
                $this->setShopValue('MONEI_API_KEY', 'mk_live_new');
                $this->registration->afterSwitch('live');

                return self::response(200);
            },
            self::response(200, true),
            self::response(200, true),
            self::response(200, true),
        ];
        $this->registration->saveToggle(true);
        $this->registration->afterSwitch('live');
        $this->registration->saveToggle(false);
        $this->assertCount(6, $this->requests);
        $this->assertPut(5, 'mk_live_new', true);

        $this->setShopValue('MONEI_PRODUCTION_MODE', '1');
        $this->registration->modeChanged('live');

        $this->assertCount(7, $this->requests);
        $this->assertPut(6, 'mk_live_new', true);
        $this->assertTrue($this->registration->isRegistered('live'));
    }

    public function testTurningSalesOffStillDisablesAModeMarkedByALateDisable(): void
    {
        // Bug caught: the newer live registration may have reached MONEI after the
        // late disable, yet the mark reads it unregistered, so turning sales off
        // sends no disable for live and its AgentShop stays on.
        $this->responses = [
            self::response(200, true),
            self::response(200, true),
            self::response(200),
            function () {
                $this->registration->saveToggle(true);
                $this->setShopValue('MONEI_API_KEY', 'mk_live_new');
                $this->registration->afterSwitch('live');

                return self::response(200);
            },
            self::response(200, true),
            self::response(200, true),
            self::response(200),
            self::response(200),
        ];
        $this->registration->saveToggle(true);
        $this->registration->afterSwitch('live');
        $this->registration->saveToggle(false);
        $this->assertCount(6, $this->requests);

        $this->registration->saveToggle(false);

        $this->assertCount(8, $this->requests);
        $this->assertPut(6, 'mk_test', false);
        $this->assertPut(7, 'mk_live_new', false);
    }

    public function testDisconnectCannotRestoreASecretFromALateEnableResponse(): void
    {
        // Bug caught: a disconnected shop keeps verifying agent calls.
        $this->enableLateAfterDisconnect(self::response(200, true), self::response(200));

        $this->assertSame([], $this->registration->state('test'));
        $this->assertSame('', $this->registration->signingSecret('test'));
        $this->assertFalse($this->registration->isEnabled());
        $this->assertPut(1, 'mk_test', false);
        $this->assertFalse($this->registration->takeDisableWarning());
    }

    public function testAMalformedLateEnableResponseStillGetsARemoteDisable(): void
    {
        // Bug caught: an enable MONEI applied but answered oddly stays on after Disconnect.
        $this->enableLateAfterDisconnect(['status' => 200, 'body' => []], self::response(200));

        $this->assertPut(1, 'mk_test', false);
        $this->assertFalse($this->registration->takeDisableWarning());
    }

    public function testAFailedLateDisableWarnsOnceAndKeepsNoCredentials(): void
    {
        // Bug caught: the merchant is not told to revoke the key, or the shop keeps it to retry.
        $this->enableLateAfterDisconnect(self::response(200, true), self::response(503));

        $this->assertPut(1, 'mk_test', false);
        $this->assertSame([], $this->registration->state('test'));
        $this->assertSame('', $this->registration->signingSecret('test'));
        $this->assertSame('', $this->store->get('MONEI_TEST_API_KEY', self::GROUP, self::STORE));
        $this->assertTrue($this->registration->takeDisableWarning());
        $this->assertFalse($this->registration->takeDisableWarning());
        $this->assertFalse($this->registration->retry());
        $this->assertCount(2, $this->requests);
    }

    public function testSwitchingToAPreviouslyDisabledModeRegistersIt(): void
    {
        // Bug caught: the shop answers 404 mode after a switch back to a mode it opted out in.
        $this->responses = [self::response(200, true), self::response(200), self::response(200, true), self::response(200, true)];
        $this->registration->saveToggle(true);
        $this->registration->saveToggle(false);
        $this->setShopValue('MONEI_PRODUCTION_MODE', '1');
        $this->registration->saveToggle(true);
        $this->setShopValue('MONEI_PRODUCTION_MODE', '0');

        $this->registration->modeChanged('test');

        $this->assertCount(4, $this->requests);
        $this->assertPut(3, 'mk_test', true);
        $this->assertTrue($this->registration->isRegistered('test'));
    }

    public function testRetryRegistersACurrentModeThatTheShopInheritedUnregistered(): void
    {
        // Bug caught: a mode change saved at group level, or written by Connect, never
        // calls modeChanged for this shop, and it answers 404 mode forever.
        $this->responses = [self::response(200, true), self::response(200, true)];
        $this->registration->saveToggle(true);
        unset($this->store->values['0:' . self::STORE . ':MONEI_PRODUCTION_MODE']);
        $this->store->set('MONEI_PRODUCTION_MODE', '1', self::GROUP, 0);

        $this->assertTrue($this->registration->retry());

        $this->assertPut(1, 'mk_live', true);
        $this->assertTrue($this->registration->isRegistered('live'));
    }

    public function testTogglingOffNeverCopiesTheSigningSecret(): void
    {
        // Bug caught: a disabled AgentShop's secret stays usable for agent calls.
        $this->responses = [self::response(200, true), self::response(503), self::response(200)];
        $this->registration->saveToggle(true);
        $this->assertArrayHasKey('signingSecret', $this->registration->state('test'));

        $this->registration->saveToggle(false);
        $this->assertArrayNotHasKey('signingSecret', $this->registration->state('test'));
        $this->registration->retry();
        $this->assertArrayNotHasKey('signingSecret', $this->registration->state('test'));
        $this->assertPut(2, 'mk_test', false);
    }

    public function testTheToggleOfOneShopLeavesItsSiblingOff(): void
    {
        // Bug caught: a registration written at group scope enables every shop of the group.
        $this->responses = [self::response(200, true)];
        $this->registration->saveToggle(true);

        $sibling = $this->registration(self::GROUP, 3);
        $this->assertFalse($sibling->isEnabled());
        $this->assertSame([], $sibling->state('test'));
    }

    public function testOnlyTheDefaultShopOwnsTheRegistrationOfASingleStoreInstallation(): void
    {
        // Bug caught: after multistore is turned on, a shop that inherits the
        // single-store registration disables the default shop's AgentShop when it turns
        // agent sales off, or registers itself on a back-office load without opting in.
        $this->store->set('MONEI_AGENT_ENABLED', '1', 0, 0);
        $this->store->set('MONEI_AGENT_REGISTRATION_TEST', (string) json_encode([
            'agentShopId' => self::SHOP,
            'profileUrl' => 'https://api.monei.com/v1/agent-shops/' . self::SHOP . '/profile',
            'enabled' => true,
            'installPrefix' => '/shop/path',
            'signingSecret' => self::SECRET,
        ]), 0, 0);
        $this->store->set('MONEI_TEST_API_KEY', 'mk_test_default', 0, 0);

        $this->assertFalse($this->registration->isEnabled());
        $this->assertFalse($this->registration->isRegistered('test'));
        $this->registration->saveToggle(false);
        $this->assertFalse($this->registration->retry());
        $this->assertSame([], $this->requests);

        $default = $this->registration(self::GROUP, $this->store->idDefaultShop);
        $this->assertTrue($default->isRegistered('test'));
        $this->responses = [self::response(200)];
        $default->saveToggle(false);
        $this->assertCount(1, $this->requests);
        $this->assertPut(0, 'mk_test_default', false);
    }

    /**
     * @dataProvider prefixes
     */
    public function testTheInstallPrefixIsTheShopPathWithoutATrailingSlash(string $physicalUri, string $virtualUri, string $prefix): void
    {
        // Bug caught: MONEI calls the main shop, or //index.php, for a virtual-URI shop.
        $this->assertSame($prefix, AgentRegistration::installPrefix($physicalUri, $virtualUri));
    }

    public function prefixes(): array
    {
        return [
            'the root' => ['/', '', ''],
            'a folder' => ['/shop/', '', '/shop'],
            'a folder and a virtual URI' => ['/shop/', 'fr/', '/shop/fr'],
        ];
    }

    private function registration(int $idShopGroup, int $idShop): AgentRegistration
    {
        return new AgentRegistration(
            $this->store,
            $idShopGroup,
            $idShop,
            function (string $path, array $args) {
                $this->requests[] = [$path, $args];
                $response = array_shift($this->responses);

                return is_callable($response) ? $response() : $response;
            },
            static function () {
                return '/shop/path';
            },
            function (string $name, callable $work) {
                if ($this->isLockFailing) {
                    throw new \RuntimeException('lock not taken: ' . $name);
                }

                return $work();
            },
            function () {
                return $this->now;
            }
        );
    }

    /**
     * The enable PUT answers only after Disconnect ran: deregisterAll, then the key
     * blanking of ConnectService.
     */
    private function enableLateAfterDisconnect(array $enable, array $disable): void
    {
        $this->responses = [
            function () use ($enable) {
                $this->assertTrue($this->registration->deregisterAll());
                $this->disconnect();

                return $enable;
            },
            $disable,
        ];
        $this->registration->saveToggle(true);
    }

    private function disconnect(): void
    {
        $none = static function () {
            return 0;
        };
        (new ConnectService($this->store, $none, $none, $none))->disconnect(self::GROUP, self::STORE);
    }

    private function setShopValue(string $key, string $value): void
    {
        $this->store->set($key, $value, self::GROUP, self::STORE);
    }

    private static function response(int $status, bool $enabled = false): array
    {
        return [
            'status' => $status,
            'body' => $status === 200 ? [
                'agentShopId' => self::SHOP,
                'profileUrl' => 'https://api.monei.com/v1/agent-shops/' . self::SHOP . '/profile',
                'enabled' => $enabled,
            ] : [],
        ];
    }

    /**
     * @return string[] The Authorization header of each call
     */
    private function authorizations(): array
    {
        return array_map(static function (array $request) {
            return $request[1]['headers']['Authorization'];
        }, $this->requests);
    }

    private function assertPut(int $index, string $key, bool $enabled): void
    {
        list($path, $args) = $this->requests[$index];
        $this->assertSame('/agent-shops/self', $path);
        $this->assertSame('PUT', $args['method']);
        $this->assertSame($key, $args['headers']['Authorization']);
        $this->assertSame(['installPrefix' => '/shop/path', 'enabled' => $enabled], json_decode($args['body'], true));
    }
}
