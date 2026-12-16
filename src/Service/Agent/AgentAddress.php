<?php

namespace PsMonei\Service\Agent;

/**
 * Map a UCP postal address (shop contract v1.2) to the input of
 * ExpressAddressNormalizer::normalize.
 *
 * It also returns the UCP first and last name as given: the normalizer splits one
 * name field at the first space, which would turn "Mary Ann" + "Smith" into
 * "Mary" + "Ann Smith".
 *
 * Pure, so the unit suite can load it.
 */
final class AgentAddress
{
    private const FIELDS = [
        'street_address' => 'address1',
        'extended_address' => 'address2',
        'address_locality' => 'city',
        'address_region' => 'state',
        'address_country' => 'country',
        'postal_code' => 'postcode',
        'phone_number' => 'phone',
    ];

    /**
     * @param array $ucp a UCP postal address; every field is optional
     *
     * @return array the normalizer keys, plus firstName and lastName ('' when absent)
     */
    public static function fromUcp(array $ucp): array
    {
        $address = [];
        foreach (self::FIELDS as $ucpKey => $key) {
            $address[$key] = trim((string) ($ucp[$ucpKey] ?? ''));
        }

        $firstName = trim((string) ($ucp['first_name'] ?? ''));
        $lastName = trim((string) ($ucp['last_name'] ?? ''));
        $address['name'] = trim($firstName . ' ' . $lastName);
        $address['firstName'] = $firstName;
        $address['lastName'] = $lastName;

        return $address;
    }
}
