<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Config;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Config\ConfigReader;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\CustomMappedUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The bridge configuration array into a typed value object, with errors that name the key (the Laravel bridge 0.1's
 * BridgeConfigTest, without its Laravel keys).
 */
final class BridgeConfigTest extends TestCase
{
    public function testReadsTheMinimalConfigurationWithTheDefaults(): void
    {
        $config = BridgeConfig::fromArray(self::minimal());

        self::assertSame('keycloak', $config->prefix);
        self::assertSame('http://keycloak.test', $config->baseUrl);
        self::assertSame('users', $config->clientRealm);
        self::assertSame('core-client', $config->clientId);
        self::assertSame('secret', $config->clientSecret);
        self::assertSame('core', $config->callsign);
        self::assertSame(10.0, $config->httpTimeout);
        self::assertSame(5.0, $config->httpConnectTimeout);
        self::assertSame(3600, $config->realmListTtl);
        self::assertSame([
            'ttl' => 600,
            'refresh_interval' => 30,
            'stale_grace' => 3600,
            'discovery_ttl' => 3600,
            'refresh_ahead_ratio' => 0.2,
            'cold_start_wait_ms' => 1000,
        ], $config->signingKeys);
        self::assertSame(['http://keycloak.test/realms/users'], $config->allowedIssuers);
        self::assertSame(['api'], $config->allowedAudiences);
        self::assertTrue($config->exposeInfrastructureFailureStatus);
        self::assertSame([], $config->userEntities);
        self::assertFalse($config->eventsEnabled);
        self::assertSame('/keycloak/events', $config->eventsPath);
        self::assertSame([], $config->eventSecrets);
        self::assertSame(300, $config->eventTolerance);
        self::assertSame(345_600, $config->dedupeTtl);
        self::assertFalse($config->catchUpEnabled);
        self::assertSame('users', $config->catchUpRealm);
        self::assertNull($config->catchUpClientId);
        self::assertNull($config->catchUpClientSecret);
        self::assertSame(60_000, $config->catchUpOverlapMs);
        self::assertSame('users', $config->reconcileRealm);
        self::assertSame(900, $config->jobLockTtl);
    }

    public function testReadsEveryKeyItIsGiven(): void
    {
        $config = BridgeConfig::fromArray([
            ...self::minimal(),
            'realm_list_ttl' => '60',
            'http' => ['timeout' => '2.5', 'connect_timeout' => 1],
            'signing_keys' => [
                'ttl' => 900,
                'refresh_interval' => 45,
                'stale_grace' => 7200,
                'discovery_ttl' => 1800,
                'refresh_ahead_ratio' => 0.5,
                'cold_start_wait_ms' => 250,
            ],
            'security' => [
                'allowed_issuers' => ['i1', 'i2'],
                'allowed_audiences' => ['a'],
                'expose_infrastructure_failure_status' => false,
            ],
            'user_entities' => [LocalUser::class => ['realm' => 'users'], CustomMappedUser::class => []],
            'events' => [
                'enabled' => true,
                'path' => '/hooks/keycloak',
                'secrets' => ['s1', 's2'],
                'tolerance' => 60,
                'dedupe_ttl' => 600,
                'catch_up' => ['overlap_ms' => 5000],
                'lock_ttl' => 120,
            ],
        ]);

        self::assertSame(60, $config->realmListTtl);
        self::assertSame(2.5, $config->httpTimeout);
        self::assertSame(1.0, $config->httpConnectTimeout);
        self::assertSame([
            'ttl' => 900,
            'refresh_interval' => 45,
            'stale_grace' => 7200,
            'discovery_ttl' => 1800,
            'refresh_ahead_ratio' => 0.5,
            'cold_start_wait_ms' => 250,
        ], $config->signingKeys);
        self::assertSame(['i1', 'i2'], $config->allowedIssuers);
        self::assertFalse($config->exposeInfrastructureFailureStatus);
        self::assertSame(
            [LocalUser::class => ['realm' => 'users'], CustomMappedUser::class => []],
            $config->userEntities,
        );
        self::assertTrue($config->eventsEnabled);
        self::assertSame('/hooks/keycloak', $config->eventsPath);
        self::assertSame(['s1', 's2'], $config->eventSecrets);
        self::assertSame(60, $config->eventTolerance);
        self::assertSame(600, $config->dedupeTtl);
        self::assertSame(5000, $config->catchUpOverlapMs);
        self::assertSame(120, $config->jobLockTtl);
    }

    public function testTheCatchUpTakesItsOwnRealmAndClient(): void
    {
        $config = BridgeConfig::fromArray([...self::minimal(), 'events' => [
            'catch_up' => ['enabled' => true, 'realm' => 'other', 'client_id' => 'reader', 'client_secret' => 's'],
            'reconcile' => ['realm' => 'third'],
        ]]);

        self::assertTrue($config->catchUpEnabled);
        self::assertSame('other', $config->catchUpRealm);
        self::assertSame('reader', $config->catchUpClientId);
        self::assertSame('s', $config->catchUpClientSecret);
        self::assertSame('third', $config->reconcileRealm);

        $client = $config->catchUpClientConfig();
        self::assertSame('http://keycloak.test', $client->getBaseUrl());
        self::assertSame('other', $client->getClientRealm());
        self::assertSame('reader', $client->getClientId());
        self::assertSame('s', $client->getClientSecret());
    }

    public function testKeepsAnOffCatchUpClientForLater(): void
    {
        $config = BridgeConfig::fromArray([...self::minimal(), 'events' => [
            'catch_up' => ['client_id' => 'reader', 'client_secret' => 's'],
        ]]);

        self::assertFalse($config->catchUpEnabled);
        self::assertSame('reader', $config->catchUpClientId);
        self::assertSame('s', $config->catchUpClientSecret);
    }

    public function testBuildsTheClientConfiguration(): void
    {
        $config = BridgeConfig::fromArray([
            ...self::minimal(),
            'realm_list_ttl' => 120,
            'signing_keys' => [
                'ttl' => 900,
                'refresh_interval' => 45,
                'stale_grace' => 7200,
                'discovery_ttl' => 1800,
                'refresh_ahead_ratio' => 0.5,
                'cold_start_wait_ms' => 250,
            ],
        ]);

        $client = $config->clientConfig();
        self::assertSame('http://keycloak.test', $client->getBaseUrl());
        self::assertSame('users', $client->getClientRealm());
        self::assertSame('core-client', $client->getClientId());
        self::assertSame('secret', $client->getClientSecret());
        self::assertSame(120, $client->getRealmListTtl());
        $policy = $client->getSigningKeyCachePolicy();
        self::assertSame(
            [900, 45, 7200, 1800, 0.5, 250],
            [
                $policy->getJwksTtl(),
                $policy->getRefreshInterval(),
                $policy->getStaleGrace(),
                $policy->getDiscoveryTtl(),
                $policy->getRefreshAheadRatio(),
                $policy->getColdStartWaitMs(),
            ],
        );
    }

    public function testTheCatchUpClientIsRefusedWhenTheCatchUpIsOff(): void
    {
        $config = BridgeConfig::fromArray(self::minimal(), 'apacheborys/yii3-keycloak-bridge');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'apacheborys/yii3-keycloak-bridge.events.catch_up.enabled is false: the catch-up is not configured.',
        );

        $config->catchUpClientConfig();
    }

    public function testErrorsNameTheKeyUnderThePrefix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('apacheborys/yii3-keycloak-bridge.base_url must be a non-blank string.');

        BridgeConfig::fromArray([...self::minimal(), 'base_url' => ''], 'apacheborys/yii3-keycloak-bridge');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): iterable
    {
        $security = ['allowed_issuers' => ['i'], 'allowed_audiences' => ['a']];
        $whole = 'keycloak.realm_list_ttl must be a whole number.';

        yield 'no base URL' => [['base_url' => null], 'keycloak.base_url must be a non-blank string.'];
        yield 'no realm' => [['client_realm' => ''], 'keycloak.client_realm must be a non-blank string.'];
        yield 'a blank secret' => [['client_secret' => '  '], 'keycloak.client_secret must be a non-blank string.'];
        yield 'a callsign that is not a string' => [
            ['callsign' => 5],
            'keycloak.callsign must be a non-blank string.',
        ];
        yield 'a TTL with a line break' => [['realm_list_ttl' => "60\n"], $whole];
        yield 'a TTL that is not whole' => [['realm_list_ttl' => '1.5'], $whole];
        yield 'a TTL that is a float' => [['realm_list_ttl' => 1.0], $whole];
        yield 'a timeout that is not a number' => [
            ['http' => ['timeout' => 'soon']],
            'keycloak.http.timeout must be a number.',
        ];
        yield 'a timeout that is a boolean' => [
            ['http' => ['timeout' => true]],
            'keycloak.http.timeout must be a number.',
        ];
        yield 'an issuer list that is not a list' => [
            ['security' => ['allowed_issuers' => 'x'] + $security],
            'keycloak.security.allowed_issuers must be a list of non-blank strings.',
        ];
        yield 'an issuer map' => [
            ['security' => ['allowed_issuers' => ['a' => 'x']] + $security],
            'keycloak.security.allowed_issuers must be a list of non-blank strings.',
        ];
        yield 'an unset issuer' => [
            ['security' => ['allowed_issuers' => [null]] + $security],
            'keycloak.security.allowed_issuers must be a list of non-blank strings.',
        ];
        yield 'a blank issuer' => [
            ['security' => ['allowed_issuers' => ['  ']] + $security],
            'keycloak.security.allowed_issuers must be a list of non-blank strings.',
        ];
        yield 'no audience' => [
            ['security' => ['allowed_audiences' => []] + $security],
            'keycloak.security.allowed_audiences must list at least one value.',
        ];
        yield 'a flag that is not a boolean' => [
            ['security' => ['expose_infrastructure_failure_status' => 'yes'] + $security],
            'keycloak.security.expose_infrastructure_failure_status must be true or false.',
        ];
        yield 'user entities that are not a map' => [
            ['user_entities' => 'App\User'],
            'keycloak.user_entities must map model classes to their configuration.',
        ];
        yield 'a model that does not exist' => [
            ['user_entities' => ['App\Missing' => []]],
            'keycloak.user_entities names a class that does not exist: "App\Missing".',
        ];
        yield 'a model listed without a key' => [
            ['user_entities' => [[]]],
            'keycloak.user_entities names a class that does not exist: "0".',
        ];
        yield 'a model configuration that is not an array' => [
            ['user_entities' => [LocalUser::class => 'users']],
            'keycloak.user_entities.' . LocalUser::class . ' must be an array.',
        ];
        yield 'events without a secret' => [
            ['events' => ['enabled' => true, 'secrets' => []]],
            'keycloak.events.secrets must list at least one value.',
        ];
        yield 'a blank events path' => [
            ['events' => ['path' => ' ']],
            'keycloak.events.path must be a non-blank string.',
        ];
        yield 'a catch-up without a client' => [
            ['events' => ['catch_up' => ['enabled' => true]]],
            'keycloak.events.catch_up.client_id must be a non-blank string.',
        ];
        yield 'a catch-up without a secret' => [
            ['events' => ['catch_up' => ['enabled' => true, 'client_id' => 'reader']]],
            'keycloak.events.catch_up.client_secret must be a non-blank string.',
        ];
        yield 'an off catch-up with a blank client' => [
            ['events' => ['catch_up' => ['client_id' => ' ']]],
            'keycloak.events.catch_up.client_id must be a non-blank string or null.',
        ];
        yield 'an off catch-up with a secret that is not a string' => [
            ['events' => ['catch_up' => ['client_secret' => 5]]],
            'keycloak.events.catch_up.client_secret must be a non-blank string or null.',
        ];
        yield 'a blank reconcile realm' => [
            ['events' => ['reconcile' => ['realm' => ' ']]],
            'keycloak.events.reconcile.realm must be a non-blank string or null.',
        ];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('invalid')]
    public function testNamesTheKeyOfAnInvalidValue(array $override, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);

        BridgeConfig::fromArray([...self::minimal(), ...$override]);
    }

    public function testTheReaderTakesOneOfTheAllowedValues(): void
    {
        $reader = new ConfigReader(['security' => ['user' => 'provider']], 'keycloak');

        self::assertSame('provider', $reader->oneOf('security.user', ['token', 'provider'], 'token'));
        self::assertSame('token', $reader->oneOf('security.mode', ['token', 'provider'], 'token'));
    }

    /**
     * @return iterable<string, array{mixed, non-empty-list<string>, string}>
     */
    public static function notOneOf(): iterable
    {
        yield 'two allowed' => ['session', ['token', 'provider'], '"token" or "provider", "session" given'];
        yield 'three allowed' => ['x', ['a', 'b', 'c'], '"a", "b" or "c", "x" given'];
        yield 'one allowed' => ['x', ['a'], '"a", "x" given'];
        yield 'not a string' => [5, ['a', 'b'], '"a" or "b", int given'];
    }

    /**
     * @param non-empty-list<string> $allowed
     */
    #[DataProvider('notOneOf')]
    public function testTheReaderNamesTheAllowedValues(mixed $value, array $allowed, string $message): void
    {
        $reader = new ConfigReader(['security' => ['user' => $value]], 'keycloak');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('keycloak.security.user must be ' . $message . '.');

        $reader->oneOf('security.user', $allowed, $allowed[0]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function minimal(): array
    {
        return [
            'base_url' => 'http://keycloak.test',
            'client_realm' => 'users',
            'client_id' => 'core-client',
            'client_secret' => 'secret',
            'callsign' => 'core',
            'security' => ['allowed_issuers' => ['http://keycloak.test/realms/users'], 'allowed_audiences' => ['api']],
        ];
    }
}
