<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Config;

use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use Apacheborys\KeycloakPhpClient\ValueObject\SigningKeyCachePolicy;
use InvalidArgumentException;
use LogicException;

/**
 * The bridge configuration every framework adapter has, checked once (keycloak-cluster TDD-006 §4.6; the keys and
 * defaults of the Laravel bridge 0.1). Numeric ranges are left to the client's value objects, which check them with
 * their own messages. User entities are checked by UserEntityConfig::fromArray(). Keys one framework has (a cache
 * store name, the user modes) are read by its bridge with ConfigReader.
 */
final readonly class BridgeConfig
{
    public const string DEFAULT_PREFIX = 'keycloak';

    /**
     * @param list<string> $allowedIssuers
     * @param list<string> $allowedAudiences
     * @param array<class-string, array<mixed>> $userEntities
     * @param array{ttl: int, refresh_interval: int, stale_grace: int, discovery_ttl: int,
     *     refresh_ahead_ratio: float, cold_start_wait_ms: int} $signingKeys
     * @param list<string> $eventSecrets
     */
    public function __construct(
        public string $prefix,
        public string $baseUrl,
        public string $clientRealm,
        public string $clientId,
        public string $clientSecret,
        public string $callsign,
        public float $httpTimeout,
        public float $httpConnectTimeout,
        public int $realmListTtl,
        public array $signingKeys,
        public array $allowedIssuers,
        public array $allowedAudiences,
        public bool $exposeInfrastructureFailureStatus,
        public array $userEntities,
        public bool $eventsEnabled,
        public string $eventsPath,
        public array $eventSecrets,
        public int $eventTolerance,
        public int $dedupeTtl,
        public bool $catchUpEnabled,
        public string $catchUpRealm,
        public ?string $catchUpClientId,
        public ?string $catchUpClientSecret,
        public int $catchUpOverlapMs,
        public string $reconcileRealm,
        public int $jobLockTtl = 900,
    ) {}

    /**
     * @param array<mixed> $config the bridge's configuration array
     * @param string $prefix the key the app sets it under, used in the error messages
     *
     * @throws InvalidArgumentException naming the first wrong key
     */
    public static function fromArray(array $config, string $prefix = self::DEFAULT_PREFIX): self
    {
        $reader = new ConfigReader($config, $prefix);
        $clientRealm = $reader->string('client_realm');
        $catchUpEnabled = $reader->bool('events.catch_up.enabled', false);
        $eventsEnabled = $reader->bool('events.enabled', false);

        return new self(
            prefix: $prefix,
            baseUrl: $reader->string('base_url'),
            clientRealm: $clientRealm,
            clientId: $reader->string('client_id'),
            clientSecret: $reader->string('client_secret'),
            callsign: $reader->string('callsign'),
            httpTimeout: $reader->float('http.timeout', 10.0),
            httpConnectTimeout: $reader->float('http.connect_timeout', 5.0),
            realmListTtl: $reader->int('realm_list_ttl', 3600),
            signingKeys: [
                'ttl' => $reader->int('signing_keys.ttl', SigningKeyCachePolicy::DEFAULT_JWKS_TTL),
                'refresh_interval' => $reader->int(
                    'signing_keys.refresh_interval',
                    SigningKeyCachePolicy::DEFAULT_REFRESH_INTERVAL,
                ),
                'stale_grace' => $reader->int('signing_keys.stale_grace', SigningKeyCachePolicy::DEFAULT_STALE_GRACE),
                'discovery_ttl' => $reader->int(
                    'signing_keys.discovery_ttl',
                    SigningKeyCachePolicy::DEFAULT_DISCOVERY_TTL,
                ),
                'refresh_ahead_ratio' => $reader->float(
                    'signing_keys.refresh_ahead_ratio',
                    SigningKeyCachePolicy::DEFAULT_REFRESH_AHEAD_RATIO,
                ),
                'cold_start_wait_ms' => $reader->int(
                    'signing_keys.cold_start_wait_ms',
                    SigningKeyCachePolicy::DEFAULT_COLD_START_WAIT_MS,
                ),
            ],
            allowedIssuers: $reader->stringList('security.allowed_issuers'),
            allowedAudiences: $reader->stringList('security.allowed_audiences'),
            exposeInfrastructureFailureStatus: $reader->bool('security.expose_infrastructure_failure_status', true),
            userEntities: $reader->userEntities('user_entities'),
            eventsEnabled: $eventsEnabled,
            eventsPath: $reader->string('events.path', '/keycloak/events'),
            eventSecrets: $reader->stringList('events.secrets', allowEmpty: !$eventsEnabled),
            eventTolerance: $reader->int('events.tolerance', 300),
            dedupeTtl: $reader->int('events.dedupe_ttl', 345_600),
            catchUpEnabled: $catchUpEnabled,
            catchUpRealm: $reader->optionalString('events.catch_up.realm') ?? $clientRealm,
            catchUpClientId: $catchUpEnabled
                ? $reader->string('events.catch_up.client_id')
                : $reader->optionalString('events.catch_up.client_id'),
            catchUpClientSecret: $catchUpEnabled
                ? $reader->string('events.catch_up.client_secret')
                : $reader->optionalString('events.catch_up.client_secret'),
            catchUpOverlapMs: $reader->int('events.catch_up.overlap_ms', 60_000),
            reconcileRealm: $reader->optionalString('events.reconcile.realm') ?? $clientRealm,
            jobLockTtl: $reader->int('events.lock_ttl', 900),
        );
    }

    /**
     * The client's configuration for the bridge's own client (client credentials in client_realm).
     */
    public function clientConfig(): KeycloakClientConfig
    {
        $keys = $this->signingKeys;

        return new KeycloakClientConfig(
            $this->baseUrl,
            $this->clientRealm,
            $this->clientId,
            $this->clientSecret,
            $this->realmListTtl,
            new SigningKeyCachePolicy(
                $keys['ttl'],
                $keys['refresh_interval'],
                $keys['stale_grace'],
                $keys['discovery_ttl'],
                $keys['refresh_ahead_ratio'],
                $keys['cold_start_wait_ms'],
            ),
        );
    }

    /**
     * The client's configuration for the catch-up's reader client, in the catch-up realm.
     *
     * @throws LogicException when the catch-up is off
     */
    public function catchUpClientConfig(): KeycloakClientConfig
    {
        if (!$this->catchUpEnabled || $this->catchUpClientId === null || $this->catchUpClientSecret === null) {
            throw new LogicException(sprintf(
                '%s.events.catch_up.enabled is false: the catch-up is not configured.',
                $this->prefix,
            ));
        }

        return new KeycloakClientConfig(
            $this->baseUrl,
            $this->catchUpRealm,
            $this->catchUpClientId,
            $this->catchUpClientSecret,
        );
    }
}
