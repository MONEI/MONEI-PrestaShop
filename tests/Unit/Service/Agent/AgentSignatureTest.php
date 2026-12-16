<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service\Agent;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Agent\AgentSignature;

/**
 * Shop contract items 1 and 2: a signed agent call is accepted only for the exact
 * bytes MONEI signed, on its own route and AgentShop, within 300 s.
 */
class AgentSignatureTest extends TestCase
{
    private const SECRET = 'mksec_agent_shop_contract_test';
    private const NOW = 1796040000;
    private const SHOP = '00000000-0000-4000-8000-000000000001';
    /** The contract's fixed body: one line, UTF-8, no trailing newline. */
    private const VECTOR_BODY = '{"type":"agent.quote","mode":"test","agentShopId":"00000000-0000-4000-8000-000000000001","agentCheckoutId":"ucs_contract_test","lines":[{"id":"sku-café","quantity":1}],"currency":"EUR"}';
    private const VECTOR_HEADER = 't=1796040000,v2=f65d31cc049dbc2628ef7cba521cd8218f9fbb2c0f68aeb4aba96e985a012106';

    public function testTheContractVectorVerifiesAndATrailingNewlineDoesNot(): void
    {
        // Bug caught: the shop and MONEI sign different bytes.
        $data = AgentSignature::verify(self::VECTOR_BODY, self::VECTOR_HEADER, 'agent.quote', self::SHOP, self::SECRET, self::NOW);

        $this->assertSame('sku-café', $data['lines'][0]['id']);
        $this->assertNull(AgentSignature::verify(self::VECTOR_BODY . "\n", self::VECTOR_HEADER, 'agent.quote', self::SHOP, self::SECRET, self::NOW));
    }

    public function testTheAgeLimitIs300SecondsInEitherDirection(): void
    {
        $this->assertNotNull(self::verifyOrder(self::body(), self::NOW - 300));
        $this->assertNotNull(self::verifyOrder(self::body(), self::NOW + 300));
    }

    /**
     * Bug caught: a request crosses the time, route or shop boundary. Each row
     * differs from a request that verifies in one thing only.
     *
     * @dataProvider refusals
     */
    public function testARequestOutsideItsBoundaryIsRefused(string $body, string $header, string $secret): void
    {
        $this->assertNull(AgentSignature::verify($body, $header, 'agent.order', self::SHOP, $secret, self::NOW));
    }

    public function refusals(): array
    {
        $body = self::body();
        $valid = self::header($body, self::NOW);
        $last = substr($valid, -1);

        return [
            'a flipped v2 digit' => [$body, substr($valid, 0, -1) . ($last === '0' ? '1' : '0'), self::SECRET],
            't older than 300 s' => [$body, self::header($body, self::NOW - 301), self::SECRET],
            't more than 300 s ahead' => [$body, self::header($body, self::NOW + 301), self::SECRET],
            'an empty header' => [$body, '', self::SECRET],
            't=nope' => [$body, 't=nope', self::SECRET],
            'a v1-only header with the right HMAC' => [$body, 't=' . self::NOW . ',v1=' . self::hmac($body, self::NOW, self::SECRET), self::SECRET],
            // The SDK signs over the last t; a fresh first t would pass the age check for a stale signature.
            'a fresh t in front of a stale signed one' => [$body, 't=' . self::NOW . ',' . self::header($body, self::NOW - 3600), self::SECRET],
            'the quote body on the order route' => [$quote = self::body(['type' => 'agent.quote']), self::header($quote, self::NOW), self::SECRET],
            'a mode other than test or live' => [$sandbox = self::body(['mode' => 'sandbox']), self::header($sandbox, self::NOW), self::SECRET],
            'another agentShopId' => [$other = self::body(['agentShopId' => '00000000-0000-4000-8000-000000000002']), self::header($other, self::NOW), self::SECRET],
            'an empty stored secret' => [$body, 't=' . self::NOW . ',v1=' . self::hmac($body, self::NOW, '') . ',v2=' . self::hmac($body, self::NOW, ''), ''],
        ];
    }

    public function testAnUnregisteredShopRefusesABodyWithAnEmptyShopId(): void
    {
        // Bug caught: a shop with no AgentShop id accepts a body that names none.
        $body = self::body(['agentShopId' => '']);

        $this->assertNull(AgentSignature::verify($body, self::header($body, self::NOW), 'agent.order', '', self::SECRET, self::NOW));
    }

    private static function verifyOrder(string $body, int $t): ?array
    {
        return AgentSignature::verify($body, self::header($body, $t), 'agent.order', self::SHOP, self::SECRET, self::NOW);
    }

    private static function body(array $overrides = []): string
    {
        return (string) json_encode($overrides + [
            'type' => 'agent.order',
            'mode' => 'test',
            'agentShopId' => self::SHOP,
            'agentCheckoutId' => 'ucs_0123456789abcdef0123456789abcdef',
            'attempt' => 1,
        ]);
    }

    private static function header(string $body, int $t): string
    {
        return 't=' . $t . ',v2=' . self::hmac($body, $t, self::SECRET);
    }

    private static function hmac(string $body, int $t, string $secret): string
    {
        return hash_hmac('sha256', $t . '.' . $body, $secret);
    }
}
