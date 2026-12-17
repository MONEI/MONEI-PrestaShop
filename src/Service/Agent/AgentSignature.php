<?php

namespace PsMonei\Service\Agent;

use Monei\ApiException;
use PsMonei\Service\Monei\MoneiClientFactory;

/**
 * Accepts a signed agent.quote or agent.order body only when MONEI signed these
 * exact bytes for this route and this AgentShop, less than 300 s from now.
 *
 * Pure: the caller passes the AgentShop id and signing secret registered for the
 * body's mode, and the clock, so the unit suite can load it.
 */
final class AgentSignature
{
    private const MAX_AGE = 300;

    /**
     * @param string $type The route's request type: agent.quote or agent.order
     * @param string $shopId The agentShopId registered for the body's mode
     * @param string $secret The signing secret registered for the body's mode
     *
     * @return array|null The decoded body, or null when the request is refused
     */
    public static function verify(string $body, string $header, string $type, string $shopId, string $secret, int $now): ?array
    {
        $data = json_decode($body, true);
        if (!is_array($data) || ($data['type'] ?? null) !== $type || !in_array($data['mode'] ?? null, ['test', 'live'], true)) {
            return null;
        }

        // An HMAC with an empty secret is one anyone can make; refuse it here, whatever the SDK version does.
        if ($secret === '' || $shopId === '' || ($data['agentShopId'] ?? null) !== $shopId) {
            return null;
        }

        // Exactly one t: the SDK signs over the last one, so two could pass the age check with one and the HMAC with the other.
        if (preg_match_all('/(?:^|,)t=([^,]*)/', $header, $matches) !== 1 || !preg_match('/^[1-9][0-9]{0,10}\z/', $matches[1][0])) {
            return null;
        }

        if (abs($now - (int) $matches[1][0]) > self::MAX_AGE) {
            return null;
        }

        try {
            MoneiClientFactory::create('', '')->verifySignature($body, $header, $secret);
        } catch (ApiException $e) {
            return null;
        }

        return $data;
    }
}
