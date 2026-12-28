<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use PsMonei\Exception\MoneiException;
use PsMonei\Service\Monei\MoneiClientFactory;

class MoneiClientFactoryTest extends TestCase
{
    private const INVALID_FORMAT_KEY = "pk_test_invalid\x7f";

    // Contract 9
    public function testAClientForAnotherKeyDoesNotChangeTheMainClientsKey(): void
    {
        // Without its own Configuration, the second client would write its key into
        // the shared default one and the main client would send it too.
        $main = MoneiClientFactory::create('pk_test_main', 'agent');
        $other = MoneiClientFactory::create('pk_live_other', 'agent');

        $this->assertSame('pk_test_main', $main->getConfig()->getApiKey('Authorization'));
        $this->assertSame('pk_live_other', $other->getConfig()->getApiKey('Authorization'));
        $this->assertSame('pk_test_main', $main->customers->getConfig()->getApiKey('Authorization'));
    }

    // Bug: the format of the API key is not checked.
    public function testAKeyWithAWrongFormatIsRefused(): void
    {
        try {
            MoneiClientFactory::create(self::INVALID_FORMAT_KEY, 'agent');
            $this->fail('the key is accepted');
        } catch (MoneiException $e) {
            $this->assertSame('The format of the MONEI API key is not valid.', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    // Bug: the check is stricter than the SDK, and a shop that works today stops.
    public function testAKeyThatTheSdkSendsIsAccepted(): void
    {
        foreach (['', 'pk_test_main '] as $key) {
            $this->assertSame($key, MoneiClientFactory::create($key, 'agent')->getConfig()->getApiKey('Authorization'));
        }
    }

    // Contract 21: a dev Connect key sent to the prod API is refused, so the dev
    // stack can never register or pay.
    public function testTheDevEnvironmentSendsEveryCallToTheDevApi(): void
    {
        $original = getenv('MONEI_API_ENVIRONMENT');

        try {
            putenv('MONEI_API_ENVIRONMENT=dev');
            $this->assertSame('https://api.monei-dev.com/v1', MoneiClientFactory::create('mk_test', 'agent')->getConfig()->getHost());
            $this->assertSame('https://api.monei-dev.com/v1', MoneiClientFactory::apiBaseUrl());

            putenv('MONEI_API_ENVIRONMENT');
            $this->assertSame('https://api.monei.com/v1', MoneiClientFactory::create('mk_test', 'agent')->getConfig()->getHost());
            $this->assertSame('https://api.monei.com/v1', MoneiClientFactory::apiBaseUrl());
        } finally {
            putenv($original === false ? 'MONEI_API_ENVIRONMENT' : 'MONEI_API_ENVIRONMENT=' . $original);
        }
    }
}
