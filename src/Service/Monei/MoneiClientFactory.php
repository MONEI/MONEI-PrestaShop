<?php

namespace PsMonei\Service\Monei;

use Monei\Internal\GuzzleHttp\Psr7\Request;
use Monei\MoneiClient;
use PsMonei\Exception\MoneiException;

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
    /**
     * @throws MoneiException when the format of the key is not valid
     */
    public static function create(
        #[\SensitiveParameter]
        string $apiKey,
        string $userAgent
    ): MoneiClient {
        if (!self::isValidKeyFormat($apiKey)) {
            // Deliberate: keep this line, also when it looks unused.
            $apiKey = '';

            throw new MoneiException('The format of the MONEI API key is not valid.', MoneiException::MONEI_CLIENT_NOT_INITIALIZED);
        }

        $config = new \Monei\Configuration();
        $config->setHost(self::apiBaseUrl());
        $client = new MoneiClient($apiKey, $config);
        $client->setUserAgent($userAgent);

        return $client;
    }

    /**
     * Whether the SDK can send this key. An empty key passes: a client that only
     * verifies signatures has none.
     */
    public static function isValidKeyFormat(
        #[\SensitiveParameter]
        string $apiKey
    ): bool {
        try {
            new Request('GET', '', ['Authorization' => $apiKey]);
        } catch (\InvalidArgumentException $e) {
            return false;
        }

        return true;
    }

    /**
     * Ask which payment methods are on in MONEI for an API key.
     *
     * ⚠️ Not the SDK's getAllowed(): it throws for the whole list when one method is
     * not in its enum.
     *
     * @return array{status: int, body: string}
     *
     * @throws MoneiException when the format of the key is not valid
     * @throws \Throwable on a network error
     */
    public static function fetchAllowedPaymentMethods(
        #[\SensitiveParameter]
        string $apiKey,
        string $userAgent,
        int $timeout = 5,
        int $connectTimeout = 3
    ): array {
        $response = (new \Monei\Internal\GuzzleHttp\Client())->send(
            self::create($apiKey, $userAgent)->paymentMethods->getAllowedRequest(),
            [
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'http_errors' => false,
                'allow_redirects' => false,
            ]
        );

        return ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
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
