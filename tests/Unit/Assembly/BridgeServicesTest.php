<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Assembly;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Config\PropertyReaderInterface;
use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\EventHandling;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\JobStatus;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakBridgeCore\Events\WebhookOutcome;
use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOptions;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\AttributeBagReader;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\CustomMappedUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\Envelopes;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\InMemoryCursorStore;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\RecordingDispatcher;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryCachePool;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryLogger;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Job\FixedClock;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Job\InMemoryJobLock;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Mapper\CustomMappedUserMapper;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration\InMemoryForwardStore;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration\InMemoryMigrationSource;
use Apacheborys\KeycloakBridgeCore\Tests\Support\ArraySimpleCache;
use Apacheborys\KeycloakBridgeCore\Tests\Support\FakeKeycloak;
use Apacheborys\KeycloakPhpClient\Cache\SimpleCachePool;
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Mapper\LocalKeycloakUserBridgeMapperInterface;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;
use stdClass;

/**
 * The services a bridge exposes, built from the configuration and PSR objects (keycloak-cluster TDD-006 §4.6). The
 * client talks to a fake Keycloak that signs real tokens, so the JWT path is the client's own.
 */
final class BridgeServicesTest extends TestCase
{
    private FakeKeycloak $keycloak;
    private RecordingDispatcher $dispatcher;
    private InMemoryLogger $logger;

    protected function setUp(): void
    {
        $this->keycloak = new FakeKeycloak();
        $this->dispatcher = new RecordingDispatcher();
        $this->logger = new InMemoryLogger();
    }

    public function testBuildsEachServiceOnceAndSharesIt(): void
    {
        $services = $this->services();

        self::assertSame($services->keycloakHttpClient(), $services->keycloakHttpClient());
        self::assertSame($services->keycloakService(), $services->keycloakService());
        self::assertSame($services->userEntities(), $services->userEntities());
        self::assertSame($services->callsignPrefixer(), $services->callsignPrefixer());
        self::assertSame($services->jwtRequestAuthenticator(), $services->jwtRequestAuthenticator());
        self::assertSame($services->bootstrapper(), $services->bootstrapper());
        self::assertSame($services->signingKeyRefresher(), $services->signingKeyRefresher());
        self::assertSame($services->eventHandler(), $services->eventHandler());
        self::assertSame($services->webhookRequestHandler(), $services->webhookRequestHandler());
        self::assertSame([], $this->keycloak->requests, 'Building the services calls nothing.');
    }

    public function testAcceptsATokenOfTheRealmWithTheConfiguredCallsign(): void
    {
        $services = $this->services();

        $accepted = $services->jwtRequestAuthenticator()->authenticate(
            'Bearer ' . FakeKeycloak::token(['external_user_id' => 'core.42']),
        );

        self::assertSame('42', $accepted->getIdentifier());
        self::assertSame(['core.ROLE_USER', 'offline_access', 'view-profile'], $accepted->getRoles());
        self::assertSame('core.42', $services->callsignPrefixer()->prefix('42'));
    }

    public function testPassesTheConfigurationThrough(): void
    {
        $services = $this->services();

        self::assertSame('core-client', $services->config()->clientId);
        self::assertSame(['users'], $services->signingKeyRefresher()->realms());
        self::assertCount(1, $services->userEntities());
        self::assertSame(LocalUser::class, $services->userEntities()[0]->getClassName());
        self::assertSame('users', $services->userEntities()[0]->getRealm());
    }

    public function testUsesAPsr6PoolAsItIs(): void
    {
        $pool = new InMemoryCachePool();

        self::assertSame($pool, $this->services(cache: $pool)->cachePool());
    }

    public function testWrapsAPsr16CacheOnceForEveryService(): void
    {
        $cache = new ArraySimpleCache();
        $services = $this->services(cache: $cache);

        self::assertInstanceOf(SimpleCachePool::class, $services->cachePool());
        self::assertSame($services->cachePool(), $services->cachePool());

        $outcome = $this->deliver($services, Envelopes::body('e-1'));
        self::assertSame(200, $outcome->getStatusCode());
        self::assertSame(['status' => EventHandling::Dispatched->value], $outcome->getBody());
        self::assertNotSame([], $cache->values, 'The event id is kept in the PSR-16 cache.');
        self::assertSame(
            ['status' => EventHandling::Duplicate->value],
            $this->deliver($services, Envelopes::body('e-1'))->getBody(),
        );
    }

    public function testTheWebhookDispatchesToTheSinkWithTheConfiguredSecrets(): void
    {
        $services = $this->services();

        self::assertSame(
            ['status' => EventHandling::Dispatched->value],
            $this->deliver($services, Envelopes::body('e-2'))->getBody(),
        );
        self::assertCount(1, $this->dispatcher->events);
        self::assertSame(
            401,
            $this->deliver($services, Envelopes::body('e-3'), 'another-secret-0123456789')->getStatusCode(),
        );
        self::assertCount(1, $this->dispatcher->events);
    }

    public function testTheDeduplicationKeepsEventsForTheConfiguredTtl(): void
    {
        $pool = new InMemoryCachePool();
        $services = $this->services(cache: $pool, events: ['dedupe_ttl' => 120]);

        $this->deliver($services, Envelopes::body('e-4'));

        $expiries = array_values($pool->expiries);
        self::assertCount(1, $expiries);
        self::assertEqualsWithDelta(time() + 120, $expiries[0], 2);
    }

    public function testTheWebhookIsRefusedWithoutASecret(): void
    {
        $services = $this->services(events: ['enabled' => false, 'secrets' => []]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('At least one webhook secret is required.');

        $services->webhookRequestHandler();
    }

    public function testTheDefaultMapperIsTheCoresAndAnotherComesFromTheResolver(): void
    {
        $asked = [];
        $services = $this->services(
            userEntities: [
                LocalUser::class => self::localUserEntity(),
                CustomMappedUser::class => ['realm' => 'custom-realm', 'mapper' => CustomMappedUserMapper::class],
            ],
            mapper: static function (string $class) use (&$asked): object {
                $asked[] = $class;

                return new CustomMappedUserMapper();
            },
        );

        $services->keycloakService();

        self::assertSame([CustomMappedUserMapper::class], $asked);
        self::assertSame(LocalEntityMapper::class, $services->userEntities()[0]->getMapper());
    }

    public function testAsksForAMapperSharedByTwoUserClassesOnce(): void
    {
        $asked = [];
        $mapped = ['realm' => 'custom-realm', 'mapper' => CustomMappedUserMapper::class];
        $services = $this->services(
            userEntities: [CustomMappedUser::class => $mapped, LocalUser::class => $mapped],
            mapper: static function (string $class) use (&$asked): object {
                $asked[] = $class;

                return new CustomMappedUserMapper();
            },
        );

        $services->keycloakService();

        self::assertSame([CustomMappedUserMapper::class], $asked);
    }

    public function testRefusesAMapperThatIsNotAMapper(): void
    {
        $services = $this->services(
            userEntities: [CustomMappedUser::class => ['realm' => 'r', 'mapper' => CustomMappedUserMapper::class]],
            mapper: static fn(string $class): object => new stdClass(),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(sprintf(
            'The mapper "%s" does not implement %s.',
            CustomMappedUserMapper::class,
            LocalKeycloakUserBridgeMapperInterface::class,
        ));

        $services->keycloakService();
    }

    public function testRefusesAnAppMapperWithoutAResolver(): void
    {
        $services = $this->services(
            userEntities: [CustomMappedUser::class => ['realm' => 'r', 'mapper' => CustomMappedUserMapper::class]],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(sprintf(
            'The mapper "%s" is not the core\'s, and no mapper resolver was given to %s.',
            CustomMappedUserMapper::class,
            BridgeServices::class,
        ));

        $services->keycloakService();
    }

    public function testReadsUserPropertiesWithTheReaderTheAppGives(): void
    {
        $asked = [];
        $reader = new AttributeBagReader();
        $services = $this->services(propertyReader: static function (
            string $class,
        ) use (&$asked, $reader): AttributeBagReader {
            $asked[] = $class;

            return $reader;
        });

        $services->userEntities();

        self::assertSame([LocalUser::class], $asked);
    }

    public function testTheCatchUpIsRefusedWhenItIsOff(): void
    {
        $services = $this->services();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('keycloak.events.catch_up.enabled is false: the catch-up is not configured.');

        $services->catchUp();
    }

    public function testTheCatchUpKeepsItsCursorInTheCacheUnlessTheAppGivesAStore(): void
    {
        $pool = new InMemoryCachePool();
        $services = $this->services(cache: $pool, events: ['catch_up' => [
            'enabled' => true,
            'client_id' => 'reader',
            'client_secret' => 'reader-secret',
        ]]);
        $cursors = new InMemoryCursorStore();
        $cursors->save('users', EventFeedCursor::since(new DateTimeImmutable('@1798279200')));

        self::assertNull($services->catchUp()->storedCursor('users'));
        self::assertSame(1_798_279_200_000, $services->catchUp($cursors)->storedCursor('users')?->getTimeMs());
        self::assertSame([], $this->keycloak->requests);
    }

    public function testTheJobRunnerTakesTheAppsLockAndTheConfiguredTtl(): void
    {
        $pool = new InMemoryCachePool();
        $services = $this->services(cache: $pool, events: ['lock_ttl' => 120]);
        $lock = new InMemoryJobLock();
        $clock = new FixedClock();

        self::assertFalse($services->jobRunner()->hasLock());
        $runner = $services->jobRunner($lock, clock: $clock);
        self::assertNotSame($runner, $services->jobRunner($lock));

        self::assertTrue($runner->run(JobRunner::CATCH_UP, 'users', static fn(): array => ['pages' => 1])->ran);
        self::assertSame(120, $lock->acquired[0]['ttl']);
        self::assertEquals(
            new JobStatus($clock->now, ['pages' => 1]),
            new CacheJobStatusStore($pool)->last(JobRunner::CATCH_UP, 'users'),
            'the status is kept in the bridge cache',
        );
        self::assertSame('Keycloak {job} done.', $this->logger->records[0]['message'], 'with the bridge logger');

        $status = new CacheJobStatusStore(new InMemoryCachePool());
        $services->jobRunner(status: $status)->run(JobRunner::RECONCILE, 'users', static fn(): array => []);
        self::assertNotNull($status->last(JobRunner::RECONCILE, 'users'));
        self::assertNull(new CacheJobStatusStore($pool)->last(JobRunner::RECONCILE, 'users'));
    }

    public function testTheUserMigratorRunsUnderTheMigrationLockWithItsOwnTtl(): void
    {
        $pool = new InMemoryCachePool();
        $services = $this->services(cache: $pool);
        $lock = new InMemoryJobLock();
        $source = new InMemoryMigrationSource();

        $report = $services->userMigrator($source, $lock)->run(new MigrationOptions(LocalUser::class));

        self::assertSame(0, $report?->total());
        self::assertSame(7200, $lock->acquired[0]['ttl']);
        self::assertSame(
            'keycloak_bridge.lock.migration.' . hash('sha256', LocalUser::class),
            $lock->acquired[0]['name'],
        );
        self::assertNotNull(new CacheJobStatusStore($pool)->last(JobRunner::MIGRATION, LocalUser::class));

        $services->userMigrator($source, $lock, 60)->run(new MigrationOptions(LocalUser::class));
        self::assertSame(60, $lock->acquired[1]['ttl']);
        self::assertNotSame($services->userMigrator($source), $services->userMigrator($source));
        self::assertSame([], $this->keycloak->requests, 'no user to migrate: no request');
    }

    public function testThePasswordForwarderFindsTheRealmOfTheUsersClass(): void
    {
        $store = new InMemoryForwardStore();
        $clock = new FixedClock();
        $forwarder = $this->services()->passwordForwarder($store, $clock);

        $forward = $forwarder->forward(new LocalUser(), 'New-Secret-1');

        self::assertNotNull($forward);
        self::assertSame(self::localUserEntity()['realm'], $forward->realm);
        self::assertSame($clock->now, $forward->createdAt);
        self::assertSame([], $this->keycloak->requests, 'kept, not sent');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('No user entity is configured for ' . CustomMappedUser::class . '.');
        $forwarder->forward(new CustomMappedUser(), 'New-Secret-1');
    }

    public function testTheLegacyReportAndThePreflightUseTheRealmOfTheClass(): void
    {
        $services = $this->services();
        $source = new InMemoryMigrationSource();

        self::assertSame(0, $services->legacyCredentialReport($source)->run(LocalUser::class)->users);
        $preflight = $services->migrationPreflight(LocalUser::class);
        self::assertNotSame($preflight, $services->migrationPreflight(LocalUser::class));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('No user entity is configured for ' . CustomMappedUser::class . '.');
        $services->migrationPreflight(CustomMappedUser::class);
    }

    public function testTheReconcilerTakesTheAppsUsers(): void
    {
        $services = $this->services();

        self::assertNotSame($services->reconciler(), $services->reconciler());
    }

    /**
     * @param array<string, mixed> $events
     * @param ?array<class-string, array<mixed>> $userEntities
     * @param ?Closure(string): object $mapper
     * @param ?Closure(class-string): PropertyReaderInterface $propertyReader
     */
    private function services(
        CacheItemPoolInterface|CacheInterface|null $cache = null,
        array $events = [],
        ?array $userEntities = null,
        ?Closure $mapper = null,
        ?Closure $propertyReader = null,
    ): BridgeServices {
        $factory = new Psr17Factory();

        return new BridgeServices(
            BridgeConfig::fromArray([
                'base_url' => FakeKeycloak::BASE_URL,
                'client_realm' => FakeKeycloak::REALM,
                'client_id' => 'core-client',
                'client_secret' => 'secret',
                'callsign' => 'core',
                'security' => [
                    'allowed_issuers' => [FakeKeycloak::ISSUER],
                    'allowed_audiences' => [FakeKeycloak::AUDIENCE],
                ],
                'user_entities' => $userEntities ?? [LocalUser::class => self::localUserEntity()],
                'events' => [...['enabled' => true, 'secrets' => [Envelopes::SECRET]], ...$events],
            ]),
            $this->keycloak,
            $factory,
            $factory,
            $cache ?? new InMemoryCachePool(),
            new Psr14EventSink($this->dispatcher),
            $this->logger,
            $mapper,
            $propertyReader,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function localUserEntity(): array
    {
        return [
            'realm' => 'users',
            'attributes_map' => [[
                'property' => 'id',
                'attribute_name' => 'external_user_id',
                'jwt_claim_name' => 'external_user_id',
                'create_if_missing' => true,
            ]],
        ];
    }

    private function deliver(
        BridgeServices $services,
        string $body,
        string $secret = Envelopes::SECRET,
    ): WebhookOutcome {
        return $services->webhookRequestHandler()->handle(
            (string) strlen($body),
            static fn(): string => $body,
            Envelopes::signature($body, time(), $secret),
            null,
        );
    }
}
