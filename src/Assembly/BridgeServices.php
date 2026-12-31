<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Assembly;

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Config\PropertyReaderInterface;
use Apacheborys\KeycloakBridgeCore\Config\ReflectionPropertyReader;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Events\CacheCatchUpCursorStore;
use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\EventSinkInterface;
use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\JobStatusStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakBridgeCore\Mapper\CallsignedLocalUserMapper;
use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\KeycloakBridgeCore\Migration\LegacyCredentialReport;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationPreflight;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwardStoreInterface;
use Apacheborys\KeycloakBridgeCore\Migration\Retry;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher;
use Apacheborys\KeycloakPhpClient\Cache\SimpleCachePool;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEventFeed;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientFactory;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Mapper\LocalKeycloakUserBridgeMapperInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceFactory;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureVerifier;
use Closure;
use InvalidArgumentException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;

/**
 * The client and the core services built from a BridgeConfig and the app's PSR objects (keycloak-cluster TDD-006
 * §4.6), so every framework bridge builds them the same way. Each method builds its service on the first call and
 * returns the same one afterwards: a container exposes them as lazy shared entries, and a wrong configuration fails
 * at the first use with the core's or the client's message.
 *
 * The HTTP client is the bridge's: its timeouts are in BridgeConfig, and the choice of client is the framework's.
 */
final class BridgeServices
{
    /** Two hours: about 500 000 users at the default pace. */
    public const int MIGRATION_LOCK_TTL = 7200;

    private readonly CacheItemPoolInterface $pool;

    /** @var array<string, object> */
    private array $built = [];

    /** @var ?list<UserEntityConfig> */
    private ?array $userEntities = null;

    /**
     * @param ?Closure(string): object $mapper gives the app's mapper of that class (from its container)
     * @param ?Closure(class-string): PropertyReaderInterface $propertyReader the reader for a user class; reflection
     *                                                                       when null
     */
    public function __construct(
        private readonly BridgeConfig $config,
        private readonly ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
        CacheItemPoolInterface|CacheInterface $cache,
        private readonly EventSinkInterface $eventSink,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?Closure $mapper = null,
        private readonly ?Closure $propertyReader = null,
    ) {
        $this->pool = $cache instanceof CacheItemPoolInterface ? $cache : new SimpleCachePool($cache, $logger);
    }

    public function config(): BridgeConfig
    {
        return $this->config;
    }

    /**
     * The PSR-6 pool every service caches in: the app's pool, or its PSR-16 cache behind the client's
     * SimpleCachePool.
     */
    public function cachePool(): CacheItemPoolInterface
    {
        return $this->pool;
    }

    /**
     * @return list<UserEntityConfig>
     */
    public function userEntities(): array
    {
        if ($this->userEntities === null) {
            $this->userEntities = [];
            foreach ($this->config->userEntities as $className => $entity) {
                $this->userEntities[] = UserEntityConfig::fromArray(
                    $className,
                    $entity,
                    $this->propertyReader === null
                        ? new ReflectionPropertyReader()
                        : ($this->propertyReader)($className),
                );
            }
        }

        return $this->userEntities;
    }

    public function callsignPrefixer(): CallsignValuePrefixer
    {
        return $this->once(
            CallsignValuePrefixer::class,
            fn(): CallsignValuePrefixer => new CallsignValuePrefixer($this->config->callsign),
        );
    }

    public function keycloakHttpClient(): KeycloakHttpClientInterface
    {
        return $this->once(
            KeycloakHttpClientInterface::class,
            fn(): KeycloakHttpClientInterface => new KeycloakHttpClientFactory()->create(
                $this->config->clientConfig(),
                $this->httpClient,
                $this->requestFactory,
                $this->streamFactory,
                $this->pool,
                $this->logger,
            ),
        );
    }

    /**
     * The client's service, with a mapper for each mapper class the user entities name: the core's LocalEntityMapper
     * for the default, the app's mapper (wrapped to prefix the callsign) for any other.
     *
     * @throws InvalidArgumentException when a mapper class is not a LocalKeycloakUserBridgeMapperInterface
     */
    public function keycloakService(): KeycloakServiceInterface
    {
        return $this->once(KeycloakServiceInterface::class, function (): KeycloakServiceInterface {
            $entities = $this->userEntities();
            $prefixer = $this->callsignPrefixer();
            $mappers = [];
            $mapperClasses = array_unique(array_map(
                static fn(UserEntityConfig $entity): string => $entity->getMapper(),
                $entities,
            ));
            foreach ($mapperClasses as $mapperClass) {
                if ($mapperClass === LocalEntityMapper::class) {
                    $mappers[] = new LocalEntityMapper(
                        $entities,
                        $this->config->clientId,
                        $this->config->clientSecret,
                        $prefixer,
                    );
                    continue;
                }

                $mappers[] = new CallsignedLocalUserMapper($this->appMapper($mapperClass), $prefixer);
            }

            return new KeycloakServiceFactory()->create($this->keycloakHttpClient(), $mappers, $this->logger);
        });
    }

    public function jwtRequestAuthenticator(): JwtRequestAuthenticator
    {
        return $this->once(
            JwtRequestAuthenticator::class,
            fn(): JwtRequestAuthenticator => new JwtRequestAuthenticator(
                $this->keycloakService(),
                $this->config->allowedIssuers,
                $this->config->allowedAudiences,
                $this->userEntities(),
                $this->callsignPrefixer(),
                $this->logger,
            ),
        );
    }

    public function bootstrapper(): KeycloakBootstrapper
    {
        return $this->once(
            KeycloakBootstrapper::class,
            fn(): KeycloakBootstrapper => new KeycloakBootstrapper($this->keycloakService(), $this->userEntities()),
        );
    }

    public function signingKeyRefresher(): SigningKeyRefresher
    {
        return $this->once(
            SigningKeyRefresher::class,
            fn(): SigningKeyRefresher => new SigningKeyRefresher(
                $this->keycloakHttpClient(),
                $this->config->allowedIssuers,
            ),
        );
    }

    public function eventHandler(): KeycloakEventHandler
    {
        return $this->once(
            KeycloakEventHandler::class,
            fn(): KeycloakEventHandler => new KeycloakEventHandler(
                $this->pool,
                $this->eventSink,
                $this->config->dedupeTtl,
            ),
        );
    }

    /**
     * @throws InvalidArgumentException when no event secret is configured
     */
    public function webhookRequestHandler(): WebhookRequestHandler
    {
        return $this->once(
            WebhookRequestHandler::class,
            fn(): WebhookRequestHandler => new WebhookRequestHandler(
                new WebhookSignatureVerifier(null, $this->config->eventTolerance),
                $this->config->eventSecrets,
                $this->eventHandler(),
                $this->logger,
            ),
        );
    }

    /**
     * A reconciler on the app's local users. Not shared: the app may give a different iterator per call.
     */
    public function reconciler(?LocalUserIteratorInterface $localUsers = null): EventsReconciler
    {
        return new EventsReconciler($this->keycloakHttpClient(), $this->eventHandler(), $localUsers);
    }

    /**
     * The catch-up, with the reader client of `events.catch_up` and the cursor in the cache unless the app gives
     * its own store. Not shared, for the same reason as reconciler().
     *
     * @throws \LogicException when the catch-up is off
     */
    public function catchUp(?CatchUpCursorStoreInterface $cursors = null): EventsCatchUp
    {
        $store = new KeycloakHttpClientFactory()->createEventStoreHttpClient(
            $this->config->catchUpClientConfig(),
            $this->httpClient,
            $this->requestFactory,
            $this->streamFactory,
            $this->pool,
        );

        return new EventsCatchUp(
            new KeycloakEventFeed($store, $this->config->catchUpOverlapMs),
            $cursors ?? new CacheCatchUpCursorStore($this->pool),
            $this->eventHandler(),
        );
    }

    /**
     * The runner of the scheduled jobs (catch-up, reconcile): the app's lock, if it gives one, and the job status
     * in the cache unless it gives its own store (keycloak-cluster TDD-007). Not shared, as the lock may differ.
     */
    public function jobRunner(
        ?JobLockInterface $lock = null,
        ?JobStatusStoreInterface $status = null,
        ?ClockInterface $clock = null,
    ): JobRunner {
        return new JobRunner(
            $status ?? new CacheJobStatusStore($this->pool),
            $lock,
            $this->config->jobLockTtl,
            $clock,
            $this->logger,
        );
    }

    /**
     * The migration of the app's users (keycloak-cluster TDD-010 §4.1), with the bridge's Keycloak service and
     * logger. A new one on each call.
     *
     * @param int $lockTtl seconds; set it above the longest run, as the lock is not renewed during a run
     */
    public function userMigrator(
        MigrationUserSourceInterface $source,
        ?JobLockInterface $lock = null,
        int $lockTtl = self::MIGRATION_LOCK_TTL,
        ?JobStatusStoreInterface $status = null,
        ?ClockInterface $clock = null,
    ): UserMigrator {
        return new UserMigrator(
            $this->keycloakService(),
            $source,
            new JobRunner($status ?? new CacheJobStatusStore($this->pool), $lock, $lockTtl, $clock, $this->logger),
            new Retry(),
            $clock,
            $this->logger,
        );
    }

    /**
     * The forward of the passwords the app changes (keycloak-cluster ADR 0020, TDD-010 §4.4). The realm of a user is
     * the one of its class in the user entities.
     */
    public function passwordForwarder(
        PasswordForwardStoreInterface $store,
        ?ClockInterface $clock = null,
    ): PasswordForwarder {
        return new PasswordForwarder(
            $this->keycloakHttpClient(),
            $store,
            fn(KeycloakUserInterface $user): string => $this->userEntity($user::class)->getRealm(),
            $clock,
            $this->logger,
        );
    }

    /**
     * The count of migrated users still on a legacy hash (keycloak-cluster TDD-010 §4.5).
     */
    public function legacyCredentialReport(MigrationUserSourceInterface $source): LegacyCredentialReport
    {
        return new LegacyCredentialReport(
            $this->keycloakHttpClient(),
            $source,
            fn(string $className): string => $this->userEntity($className)->getRealm(),
        );
    }

    /**
     * The checks before a migration of the class (keycloak-cluster TDD-010 §4.6).
     *
     * @throws InvalidArgumentException when no user entity is configured for the class
     */
    public function migrationPreflight(string $className): MigrationPreflight
    {
        return new MigrationPreflight($this->keycloakHttpClient(), $this->userEntity($className));
    }

    /**
     * The user entity of the class, or of its nearest configured parent.
     *
     * @throws InvalidArgumentException when none is configured
     */
    private function userEntity(string $className): UserEntityConfig
    {
        foreach ($this->userEntities() as $entity) {
            if (is_a($className, $entity->getClassName(), true)) {
                return $entity;
            }
        }

        throw new InvalidArgumentException(sprintf('No user entity is configured for %s.', $className));
    }

    private function appMapper(string $mapperClass): LocalKeycloakUserBridgeMapperInterface
    {
        $mapper = $this->mapper === null ? null : ($this->mapper)($mapperClass);
        if (!$mapper instanceof LocalKeycloakUserBridgeMapperInterface) {
            throw new InvalidArgumentException(sprintf(
                $this->mapper === null
                    ? 'The mapper "%s" is not the core\'s, and no mapper resolver was given to %3$s.'
                    : 'The mapper "%s" does not implement %s.',
                $mapperClass,
                LocalKeycloakUserBridgeMapperInterface::class,
                self::class,
            ));
        }

        return $mapper;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     * @param Closure(): T $build
     *
     * @return T
     */
    private function once(string $id, Closure $build): object
    {
        $service = $this->built[$id] ??= $build();
        \assert($service instanceof $id);

        return $service;
    }
}
