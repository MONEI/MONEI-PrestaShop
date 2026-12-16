<?php

namespace PsMonei\Service\Monei;

use Monei\MoneiClient;

/**
 * The only place that builds a MONEI client.
 *
 * ⚠️ `new MoneiClient($key)` without a configuration writes the key into the
 * SDK's shared default Configuration, so every client built earlier in the same
 * request then sends that key too. A request that holds test and live clients at
 * once (a customer delete) would send calls with the wrong key. Each client here
 * gets its own Configuration.
 *
 * Pure on purpose: no PrestaShop classes, so the unit suite can load it. The
 * caller passes the user agent, because MoneiService::getUserAgent() reads
 * PrestaShop constants.
 */
final class MoneiClientFactory
{
    public static function create(string $apiKey, string $userAgent): MoneiClient
    {
        $config = new \Monei\Configuration();
        $config->setHost(self::apiBaseUrl());
        $client = new MoneiClient($apiKey, $config);
        $client->setUserAgent($userAgent);

        return $client;
    }

    /**
     * MONEI_API_ENVIRONMENT=dev (a constant, else an environment variable) opts
     * into the MONEI dev stack, where the dev Connect keys live.
     */
    public static function apiBaseUrl(): string
    {
        $environment = defined('MONEI_API_ENVIRONMENT') ? constant('MONEI_API_ENVIRONMENT') : getenv('MONEI_API_ENVIRONMENT');

        return $environment === 'dev' ? 'https://api.monei-dev.com/v1' : 'https://api.monei.com/v1';
    }
}
