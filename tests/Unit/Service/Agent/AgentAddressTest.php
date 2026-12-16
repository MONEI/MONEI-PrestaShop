<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service\Agent;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Agent\AgentAddress;
use PsMonei\Service\Express\ExpressAddressNormalizer;

/**
 * UCP sends its own address keys. The express normalizer reads none of them, so an
 * unmapped address comes back with no country or postcode: tax and the carrier
 * zone are then wrong.
 */
class AgentAddressTest extends TestCase
{
    public function testAUcpAddressReachesTheNormalizerAndKeepsItsNames(): void
    {
        $ucp = [
            'street_address' => 'Calle Triana 1',
            'extended_address' => 'Piso 2',
            'address_locality' => 'Las Palmas de Gran Canaria',
            'address_region' => 'Las Palmas',
            'address_country' => 'ES',
            'postal_code' => '35002',
            'first_name' => 'Mary Ann',
            'last_name' => 'Smith',
            'phone_number' => '+34600000000',
        ];

        $address = AgentAddress::fromUcp($ucp);
        $normalized = ExpressAddressNormalizer::normalize($address);

        $this->assertSame('ES', $normalized['countryIso']);
        $this->assertSame('35002', $normalized['postcode']);
        $this->assertSame('Las Palmas', $normalized['state']);
        $this->assertSame('Calle Triana 1', $normalized['address1']);
        $this->assertSame('Piso 2', $normalized['address2']);
        $this->assertSame('Las Palmas de Gran Canaria', $normalized['city']);
        $this->assertSame('+34600000000', $normalized['phone']);
        $this->assertFalse($normalized['incomplete']);
        // The normalizer would split the name as "Mary" + "Ann Smith".
        $this->assertSame('Mary Ann', $address['firstName']);
        $this->assertSame('Smith', $address['lastName']);
    }
}
