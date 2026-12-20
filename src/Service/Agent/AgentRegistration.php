<?php

namespace PsMonei\Service\Agent;

use PsMonei\Repository\ConfigurationStoreInterface;
use PsMonei\Service\Monei\ConnectService;

/**
 * The shop's AgentShop at MONEI, one per mode: the "Sell through AI agents"
 * toggle, the PUT /agent-shops/self that registers or disables it, and the
 * signing secret MONEI signs agent calls with.
 *
 * A registration call can cross another request's toggle, key rotation or
 * Disconnect. Each call stamps a generation under the mode lock and publishes its
 * result only when nothing changed meanwhile; otherwise it restores the wanted
 * state, or disables what a late enable left on at MONEI.
 *
 * Pure: the store, the HTTP call, the install prefix, the lock and the clock are
 * injected, so the unit suite can load it. One instance serves one shop scope.
 */
final class AgentRegistration
{
    private const MODES = ['test', 'live'];
    private const ENABLED = 'MONEI_AGENT_ENABLED';
    private const REGISTRATION = ['test' => 'MONEI_AGENT_REGISTRATION_TEST', 'live' => 'MONEI_AGENT_REGISTRATION_LIVE'];
    private const DISABLE_WARNING = 'MONEI_AGENT_DISABLE_WARNING';
    /** Global: the availability endpoint takes no key, so it answers the same for every shop. */
    private const AVAILABILITY = 'MONEI_AGENT_AVAILABILITY';
    private const ADMIN_RETRY = 'MONEI_AGENT_ADMIN_RETRY';
    private const AVAILABILITY_TTL = 3600;
    private const RETRY_INTERVAL = 60;

    /** @var ConfigurationStoreInterface */
    private $store;
    /** @var int */
    private $idShopGroup;
    /** @var int */
    private $idShop;
    /** @var callable(string, array): array{status: int, body: array} A MONEI API call; status 0 when no answer came */
    private $request;
    /** @var callable(): string The shop's installPrefix() */
    private $installPrefix;
    /** @var callable(string, callable): mixed Runs the work under the named lock and returns its result; throws when the lock is not taken */
    private $lock;
    /** @var callable(): int */
    private $clock;
    /** @var bool|null */
    private $isAvailableCached;

    public function __construct(ConfigurationStoreInterface $store, int $idShopGroup, int $idShop, callable $request, callable $installPrefix, callable $lock, callable $clock)
    {
        $this->store = $store;
        $this->idShopGroup = $idShopGroup;
        $this->idShop = $idShop;
        $this->request = $request;
        $this->installPrefix = $installPrefix;
        $this->lock = $lock;
        $this->clock = $clock;
    }

    /**
     * The path of a shop under its domain, as MONEI joins it to the storefront
     * host: '' for the root, else a leading slash and no trailing one.
     */
    public static function installPrefix(string $physicalUri, string $virtualUri): string
    {
        $parts = array_filter([trim($physicalUri, '/'), trim($virtualUri, '/')], 'strlen');

        return $parts ? '/' . implode('/', $parts) : '';
    }

    /**
     * Whether MONEI sells through agents for this installation. Cached 1 h; a
     * failed call counts as "no".
     */
    public function isAvailable(): bool
    {
        if ($this->isAvailableCached === null) {
            $now = ($this->clock)();
            $cache = json_decode((string) $this->store->getGlobal(self::AVAILABILITY), true);
            if (!is_array($cache) || !is_int($cache['expiresAt'] ?? null) || $cache['expiresAt'] <= $now) {
                $status = ($this->request)('/agent-shops/availability', ['method' => 'GET'])['status'];
                $cache = ['status' => $status === 200 ? 'yes' : 'no', 'expiresAt' => $now + self::AVAILABILITY_TTL];
                $this->store->setGlobal(self::AVAILABILITY, (string) json_encode($cache));
            }
            $this->isAvailableCached = ($cache['status'] ?? null) === 'yes';
        }

        return $this->isAvailableCached;
    }

    /**
     * Make the next isAvailable() ask MONEI, as a settings save does.
     */
    public function clearAvailability(): void
    {
        $this->isAvailableCached = null;
        $this->store->setGlobal(self::AVAILABILITY, '');
    }

    public function isEnabled(): bool
    {
        return $this->getOwn(self::ENABLED) === '1';
    }

    /**
     * @return array The stored registration of the mode, [] when there is none
     */
    public function state(string $mode): array
    {
        $state = json_decode($this->getOwn(self::REGISTRATION[$mode]), true);

        return is_array($state) ? $state : [];
    }

    public function isRegistered(string $mode): bool
    {
        $state = $this->state($mode);

        return $this->isEnabled() && !empty($state['enabled']) && !empty($state['agentShopId']);
    }

    /**
     * Save the toggle. Turning it on needs availability; turning it off never does.
     *
     * @return bool False when turning it on was refused; a toggle that is
     *              already on stays on
     */
    public function saveToggle(bool $enabled): bool
    {
        if ($enabled && !$this->isAvailable()) {
            return $this->isEnabled();
        }
        $this->setEnabled($enabled);

        return true;
    }

    /**
     * After Connect stored a new key for the mode: register with it, or disable
     * what the old key may have left registered.
     */
    public function afterSwitch(string $mode): void
    {
        if ($this->isEnabled()) {
            $this->sync($mode, true);
        } elseif ($this->mayBeRegistered($this->state($mode))) {
            $this->sync($mode, false);
        }
    }

    /**
     * After the shop switched to the mode: register it when the toggle is on and
     * the mode was never tried, or was disabled.
     */
    public function modeChanged(string $mode): void
    {
        if ($this->needsRegistration($mode)) {
            $this->sync($mode, true);
        }
    }

    /**
     * A manual key replaced the mode's connected key: disable the AgentShop with the
     * old key and drop its registration. With the toggle on, the shop then needs to
     * reconnect.
     *
     * @return bool False when the disable did not reach MONEI
     */
    public function retireMode(string $mode, string $oldKey): bool
    {
        return $this->retire($mode, $oldKey, ['httpStatus' => 401]);
    }

    /**
     * Before Disconnect or uninstall blanks the keys: turn the toggle off and
     * disable each mode with its own key. Nothing is kept to retry a failed disable.
     *
     * @return bool False when a disable did not reach MONEI
     */
    public function deregisterAll(): bool
    {
        $this->set(self::ENABLED, '0');
        $isDisabled = true;
        foreach (self::MODES as $mode) {
            if (!$this->retire($mode, $this->apiKey($mode), [])) {
                $isDisabled = false;
            }
        }

        return $isDisabled;
    }

    /**
     * On a back-office load: retry the modes whose last call failed in a way that
     * may pass later, and register the current mode when it needs it. At most once
     * per 60 s per shop, so a shop that keeps failing does not starve the others.
     *
     * @return bool False when this shop had nothing to retry or the 60 s wait held,
     *              so the caller may try the next shop
     */
    public function retry(): bool
    {
        $now = ($this->clock)();
        if ((int) $this->get(self::ADMIN_RETRY) > $now) {
            return false;
        }
        $retryable = array_filter(self::MODES, function ($mode) {
            return $this->isRetryable($this->state($mode));
        });
        if (!$retryable && !$this->needsRegistration($this->mode())) {
            return false;
        }

        $this->set(self::ADMIN_RETRY, (string) ($now + self::RETRY_INTERVAL));
        foreach ($retryable as $mode) {
            $this->sync($mode, $this->state($mode)['pending'] && $this->isEnabled());
        }
        $this->modeChanged($this->mode());

        return true;
    }

    /**
     * @return string[] Codes of the final registration errors: rejected (400),
     *                  otherAccount (409), failed (any other final status)
     */
    public function errors(): array
    {
        $codes = [];
        foreach (self::MODES as $mode) {
            $status = $this->state($mode)['httpStatus'] ?? null;
            if ($status === 400) {
                $codes[] = 'rejected';
            } elseif ($status === 409) {
                $codes[] = 'otherAccount';
            } elseif ($status && !self::isRetryableStatus($status) && !in_array($status, [401, 403], true)) {
                $codes[] = 'failed';
            }
        }

        return array_values(array_unique($codes));
    }

    public function needsReconnect(): bool
    {
        foreach (self::MODES as $mode) {
            if (in_array($this->state($mode)['httpStatus'] ?? null, [401, 403], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a disable after Disconnect failed, so the merchant must revoke the key
     * in the MONEI Dashboard. Reading it clears it.
     */
    public function takeDisableWarning(): bool
    {
        if ($this->get(self::DISABLE_WARNING) !== '1') {
            return false;
        }
        $this->set(self::DISABLE_WARNING, '');

        return true;
    }

    public function signingSecret(string $mode): string
    {
        // During a rotation MONEI goes on signing with the last registered key.
        return $this->state($mode)['signingSecret'] ?? $this->get(ConnectService::KEYS[$mode]['signingSecret']);
    }

    /**
     * The shop's current mode: 'live' or 'test'.
     */
    public function mode(): string
    {
        return $this->get('MONEI_PRODUCTION_MODE') === '1' ? 'live' : 'test';
    }

    private function apiKey(string $mode): string
    {
        return $this->get(ConnectService::KEYS[$mode]['apiKey']);
    }

    private function setEnabled(bool $enabled): void
    {
        $isChanged = $enabled !== $this->isEnabled();
        $this->set(self::ENABLED, $enabled ? '1' : '0');
        if ($enabled) {
            if ($isChanged || $this->needsRegistration($this->mode())) {
                $this->sync($this->mode(), true);
            }
        } elseif ($isChanged) {
            foreach (self::MODES as $mode) {
                if ($this->mayBeRegistered($this->state($mode))) {
                    $this->sync($mode, false);
                }
            }
        }
    }

    /**
     * A mode never tried, or disabled. A mode with a status waits for its retry or
     * a reconnect, so a final error is not sent again on every load.
     */
    private function needsRegistration(string $mode): bool
    {
        $state = $this->state($mode);

        return $this->isEnabled() && empty($state['enabled']) && !isset($state['httpStatus']);
    }

    /**
     * @param array $replacementState What the mode keeps while the toggle stays on
     */
    private function retire(string $mode, string $key, array $replacementState): bool
    {
        $name = self::REGISTRATION[$mode];
        $clear = function () use ($name, $replacementState) {
            $this->set($name, $replacementState && $this->isEnabled() ? (string) json_encode($replacementState) : '');
        };

        try {
            $state = $this->withModeLock($mode, function () use ($mode, $clear) {
                $state = $this->state($mode);
                $clear();

                return $state;
            });
        } catch (\Throwable $e) {
            // A lock failure cannot leave a local copy of a retired signing secret.
            $clear();

            return false;
        }

        try {
            return !$this->mayBeRegistered($state) || $this->writeRegistration($state, $key, false)['ok'];
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function mayBeRegistered(array $state): bool
    {
        return !empty($state['enabled']) || isset($state['pending']) || !empty($state['mayBeRegistered']);
    }

    private function isRetryable(array $state): bool
    {
        return isset($state['pending'], $state['httpStatus']) && self::isRetryableStatus($state['httpStatus']);
    }

    private static function isRetryableStatus(int $status): bool
    {
        return $status === 0 || $status === 429 || ($status >= 500 && $status <= 599);
    }

    private function sync(string $mode, bool $enabled): void
    {
        $name = self::REGISTRATION[$mode];
        $keyName = ConnectService::KEYS[$mode]['apiKey'];
        $generation = bin2hex(random_bytes(16));
        $operation = $this->withModeLock($mode, function () use ($name, $keyName, $mode, $generation, $enabled) {
            $state = $this->state($mode);
            if ($enabled !== $this->isEnabled()) {
                if (!$enabled && ($state['pending'] ?? null) === false) {
                    // The failed disable may have reached MONEI: register the mode again when the shop uses it.
                    unset($state['pending'], $state['httpStatus']);
                    $this->saveState($name, ['enabled' => false] + $state);
                }

                return null;
            }
            $this->saveState($name, ['generation' => $generation] + $state);

            return [$state, $this->get($keyName), $this->get(ConnectService::KEYS[$mode]['signingSecret'])];
        });
        if ($operation === null) {
            return;
        }
        [$state, $key, $secret] = $operation;
        // MONEI cannot sign with an empty secret, so such an enable is refused locally.
        $result = $this->writeRegistration($state, $enabled && $secret === '' ? '' : $key, $enabled);
        $status = $result['status'];
        $body = $result['body'];
        $isPossiblyApplied = ($status >= 200 && $status <= 299) || self::isRetryableStatus($status);

        if ($result['ok']) {
            $state = [
                'agentShopId' => $body['agentShopId'],
                'profileUrl' => $body['profileUrl'],
                'enabled' => $enabled,
                'installPrefix' => $result['prefix'],
            ];
            if ($enabled) {
                $state['signingSecret'] = $secret;
            }
        } else {
            unset($state['pending'], $state['generation']);
            $state['httpStatus'] = $status;
            if (self::isRetryableStatus($status)) {
                $state['pending'] = $enabled;
            }
            if ($isPossiblyApplied) {
                $state['mayBeRegistered'] = true;
                $state['installPrefix'] = $result['prefix'];
            }
            if (!$enabled) {
                unset($state['signingSecret']);
            }
        }

        $publication = $this->withModeLock($mode, function () use ($mode, $name, $keyName, $generation, $key, $enabled, $state, $isPossiblyApplied) {
            $current = $this->state($mode);
            $isWanted = $this->isEnabled();
            $isKeyChanged = $key !== $this->get($keyName);
            $isOwnGeneration = ($current['generation'] ?? null) === $generation;
            if (!$isOwnGeneration || $enabled !== $isWanted || $isKeyChanged) {
                $needsRestore = $enabled ? $isKeyChanged : $mode === $this->mode();
                if ($isWanted && $needsRestore && self::isRetryableStatus($current['httpStatus'] ?? 0)) {
                    return 'restore';
                }
                if (!$enabled && $isWanted && $isPossiblyApplied) {
                    // A disable of another mode answered after the toggle came back on:
                    // register that mode again when the shop switches to it. The disable
                    // may also have reached MONEI after a newer registration of the mode,
                    // so that one is marked too, and an enable still in flight cannot
                    // publish over the mark.
                    $isOwnState = $isOwnGeneration && !$isKeyChanged;
                    $marked = $isOwnState ? $state : $current;
                    // A newer registration's final error stays, so it is not sent again.
                    if ($isOwnState || !isset($marked['httpStatus']) || self::isRetryableStatus($marked['httpStatus'])) {
                        unset($marked['pending'], $marked['httpStatus'], $marked['generation']);
                        // The newer registration may also have reached MONEI after the disable.
                        $this->saveState($name, ['enabled' => false, 'mayBeRegistered' => true] + $marked);
                    }

                    return 'superseded';
                }

                return $isWanted && !in_array($current['httpStatus'] ?? null, [401, 403], true) ? 'superseded' : 'retired';
            }
            $this->saveState($name, $state);

            return 'saved';
        });
        if ($publication === 'restore' && $isPossiblyApplied) {
            // A stale disable or old-key enable may have reached MONEI after the current registration.
            $this->sync($mode, true);
        }
        if ($publication === 'retired' && $enabled && $isPossiblyApplied) {
            // The enable may have reached MONEI after Disconnect already cleared the local state.
            $this->withModeLock($mode, function () use ($mode, $key, $result) {
                if (!$this->isEnabled() || in_array($this->state($mode)['httpStatus'] ?? null, [401, 403], true)) {
                    if (!$this->writeRegistration(['installPrefix' => $result['prefix']], $key, false)['ok']) {
                        $this->set(self::DISABLE_WARNING, '1');
                    }
                }
            });
        }
    }

    private function withModeLock(string $mode, callable $work)
    {
        return ($this->lock)('agent_registration_' . $this->idShopGroup . '_' . $this->idShop . '_' . $mode, function () use ($work) {
            // Reads on either side of the HTTP call can cross another worker's save.
            $this->store->refresh();

            return $work();
        });
    }

    /**
     * @return array{status: int, body: array, prefix: string, ok: bool}
     */
    private function writeRegistration(array $state, string $key, bool $enabled): array
    {
        $prefix = ($this->installPrefix)();
        $destination = $enabled ? $prefix : ($state['installPrefix'] ?? $prefix);
        $result = $key === '' || ($enabled && strpos($key, 'mk_') !== 0)
            ? ['status' => 401, 'body' => []]
            : ($this->request)('/agent-shops/self', [
                'method' => 'PUT',
                'headers' => ['Authorization' => $key, 'Content-Type' => 'application/json'],
                'body' => (string) json_encode(['installPrefix' => $destination, 'enabled' => $enabled]),
            ]);
        $body = $result['body'];

        return $result + [
            'prefix' => $destination,
            'ok' => $result['status'] === 200 && ($body['enabled'] ?? null) === $enabled
                && is_string($body['agentShopId'] ?? null) && $body['agentShopId'] !== ''
                && is_string($body['profileUrl'] ?? null),
        ];
    }

    private function saveState(string $name, array $state): void
    {
        $this->set($name, $state ? (string) json_encode($state) : '');
    }

    private function get(string $key): string
    {
        return $this->store->get($key, $this->idShopGroup, $this->idShop);
    }

    /**
     * The toggle and the registrations are a shop's own: a shop that inherits them
     * never opted in, and a write with them would act on another shop's AgentShop.
     */
    private function getOwn(string $key): string
    {
        return $this->store->getOwn($key, $this->idShopGroup, $this->idShop);
    }

    private function set(string $key, string $value): void
    {
        $this->store->set($key, $value, $this->idShopGroup, $this->idShop);
    }
}
