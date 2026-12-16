<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service\Agent;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Agent\AgentRequest;

/**
 * The shape check that runs after the signature: a malformed order must not reach
 * a cart or a payment create, and two checkout ids must not collide.
 */
class AgentRequestTest extends TestCase
{
    /**
     * @dataProvider refused
     */
    public function testAMalformedRequestIsRefused(array $overrides): void
    {
        $this->assertFalse(AgentRequest::isValid(array_replace(self::order(), $overrides)));
    }

    public function refused(): array
    {
        return [
            'both sessionId and bizumPhone' => [['bizumPhone' => '+34600000000']],
            'a sessionId without the ucp_ prefix' => [['sessionId' => 'tok_bound']],
            'an invalid email' => [['buyer' => ['name' => 'Ana García', 'email' => 'ana@']]],
            'a blank buyer name' => [['buyer' => ['name' => '  ', 'email' => 'guest@example.com']]],
            'attempt 0' => [['attempt' => 0]],
            'attempt "1"' => [['attempt' => '1']],
            'quantity 0' => [['lines' => [['id' => '42', 'quantity' => 0]]]],
            'a negative expectedTotal' => [['expectedTotal' => -1]],
            'a non-int expectedTotal' => [['expectedTotal' => 12.1]],
            'no submitBefore' => [['submitBefore' => null]],
            'a non-string shippingAddress value' => [['shippingAddress' => ['address_country' => 'ES', 'postal_code' => 28013]]],
            'a lowercase currency' => [['currency' => 'eur']],
            'a 4-letter currency' => [['currency' => 'EURO']],
            'an uppercase-hex checkout id' => [['agentCheckoutId' => 'ucs_0123456789ABCDEF0123456789ABCDEF']],
            'a 37-char checkout id' => [['agentCheckoutId' => 'ucs_0123456789abcdef0123456789abcdef0']],
            'empty lines' => [['lines' => []]],
            // v1.2 Types: an id the quote echoes as an integer makes MONEI refuse the answer (test 27).
            'an integer line id' => [['lines' => [['id' => 42, 'quantity' => 1]]]],
            'an empty line id' => [['lines' => [['id' => '', 'quantity' => 1]]]],
            'an empty selectedShipping' => [['selectedShipping' => '']],
        ];
    }

    /**
     * @dataProvider accepted
     */
    public function testAWellFormedRequestPasses(array $data): void
    {
        $this->assertTrue(AgentRequest::isValid($data));
    }

    public function accepted(): array
    {
        $quote = [
            'type' => 'agent.quote',
            'mode' => 'test',
            'agentShopId' => '00000000-0000-4000-8000-000000000001',
            'agentCheckoutId' => 'ucs_0123456789abcdef0123456789abcdef',
            'lines' => [['id' => '42-7', 'quantity' => 2]],
            'currency' => 'EUR',
            'shippingAddress' => ['address_country' => 'ES', 'postal_code' => '28013'],
        ];

        return [
            'a card order' => [self::order()],
            'a quote' => [$quote],
            'a Bizum order with sessionId null' => [array_replace(self::order(), ['sessionId' => null, 'bizumPhone' => '+34600000000'])],
            // A replay carries no instrument; AgentOrder refuses one only on a new attempt.
            'an order with no instrument' => [array_replace(self::order(), ['sessionId' => null])],
            'a null address field, read as absent' => [array_replace(self::order(), ['shippingAddress' => ['address_country' => 'ES', 'address_region' => null]])],
        ];
    }

    private static function order(): array
    {
        return [
            'type' => 'agent.order',
            'mode' => 'test',
            'agentShopId' => '00000000-0000-4000-8000-000000000001',
            'agentCheckoutId' => 'ucs_0123456789abcdef0123456789abcdef',
            'attempt' => 1,
            'lines' => [['id' => '42', 'quantity' => 1]],
            'currency' => 'EUR',
            'expectedTotal' => 1210,
            'submitBefore' => 1796040030,
            'sessionId' => 'ucp_bound',
            'buyer' => ['name' => 'Ana García', 'email' => 'guest@example.com'],
            'shippingAddress' => [
                'first_name' => 'Ana',
                'last_name' => 'García',
                'street_address' => 'Avenida del Prado 1',
                'address_locality' => 'Madrid',
                'postal_code' => '28013',
                'address_country' => 'ES',
            ],
            'selectedShipping' => '2',
        ];
    }
}
