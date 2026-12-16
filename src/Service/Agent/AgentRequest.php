<?php

namespace PsMonei\Service\Agent;

/**
 * The shape of a verified agent.quote or agent.order body, checked before it
 * reaches a cart or a payment create. `null` counts as absent.
 *
 * An order with no instrument passes: a replay needs none. AgentOrder asks for
 * one on a new attempt.
 *
 * Pure, so the unit suite can load it.
 */
final class AgentRequest
{
    public static function isValid(array $data): bool
    {
        if (!self::isCheckoutId($data['agentCheckoutId'] ?? null)
            || !is_string($data['currency'] ?? null) || !preg_match('/^[A-Z]{3}\z/', $data['currency'])
            || !is_array($data['lines'] ?? null) || !$data['lines']
            || (isset($data['selectedShipping']) && !self::isNonEmptyString($data['selectedShipping']))) {
            return false;
        }

        foreach ($data['lines'] as $line) {
            $id = is_array($line) ? ($line['id'] ?? null) : null;
            if (!self::isNonEmptyString($id) || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1) {
                return false;
            }
        }

        foreach (['shippingAddress', 'billingAddress'] as $field) {
            if (isset($data[$field]) && !self::isAddress($data[$field])) {
                return false;
            }
        }

        $type = $data['type'] ?? null;
        if ($type === 'agent.quote') {
            return true;
        }

        if ($type !== 'agent.order') {
            return false;
        }

        $buyer = is_array($data['buyer'] ?? null) ? $data['buyer'] : [];
        $hasCard = isset($data['sessionId']);
        $hasBizum = isset($data['bizumPhone']);

        return is_int($data['attempt'] ?? null) && $data['attempt'] > 0
            && is_int($data['submitBefore'] ?? null)
            && is_int($data['expectedTotal'] ?? null) && $data['expectedTotal'] >= 0
            && !($hasCard && $hasBizum)
            && (!$hasCard || (is_string($data['sessionId']) && strpos($data['sessionId'], 'ucp_') === 0))
            && (!$hasBizum || (is_string($data['bizumPhone']) && $data['bizumPhone'] !== ''))
            && is_string($buyer['name'] ?? null) && trim($buyer['name']) !== ''
            && is_string($buyer['email'] ?? null) && filter_var($buyer['email'], FILTER_VALIDATE_EMAIL) !== false
            && (!isset($buyer['phone']) || is_string($buyer['phone']));
    }

    /**
     * @param mixed $value
     */
    private static function isNonEmptyString($value): bool
    {
        return is_string($value) && $value !== '';
    }

    /**
     * @param mixed $value
     */
    private static function isCheckoutId($value): bool
    {
        return is_string($value) && (bool) preg_match('/^ucs_[0-9a-f]{32}\z/', $value);
    }

    /**
     * @param mixed $address
     */
    private static function isAddress($address): bool
    {
        if (!is_array($address)) {
            return false;
        }

        foreach ($address as $value) {
            if ($value !== null && !is_string($value)) {
                return false;
            }
        }

        return true;
    }
}
