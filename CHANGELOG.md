# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.4.1] - 2027-01-01

### Fixed

- A 400 or 422 from Keycloak is final, no longer retried: the client reports it as a `KeycloakTransportException`
  with its status, which `Retry::isTransientKeycloakError()` took for a lost connection. The migration tried such a
  user five times, with waits, before it reported it failed; a password forward that Keycloak's password policy
  refused was retried until given up, instead of counted as rejected.

## [0.4.0] - 2027-01-01

Needs keycloak-php-client 0.11.

### Added

- `Migration\UserMigrator` (keycloak-cluster ADR 0019, TDD-010 §4.1, TASK-093): moves an app's users into
  Keycloak, one at a time.
  - It links a user found by the local id attribute, and creates the others: with their hash, or with
    `UPDATE_PASSWORD`.
  - It writes each id back only if the user's hash is unchanged.
  - It retries Keycloak's 429, 5xx and lost connections, and any error of the write-back.
  - It reports each user, and resumes where the last run stopped.
- `Migration\MigrationUserSourceInterface`, for the bridges.
- `MigrationCandidate`, `MigrationOptions`, `MigrationOutcome`, `MigrationResult`, `MigrationReport`,
  `MigrationReportWriter` (JSON lines or CSV), `MigrationProgress` and `Retry`.
- `Migration\PasswordForwarder` (keycloak-cluster ADR 0020, TDD-010 §4.4):
  - `forward()` keeps a password the app changed for a migrated user;
  - `sendPending()` (a table) and `send()` (a queue) set it in Keycloak by id;
  - a forward is removed once sent, gone or refused, or after its fifth failure.
  - only a user's latest password is sent: a store keeps one forward per Keycloak id, and `sendPending()` drops an
    older one it finds in the same batch (`superseded`).
- `PasswordForward`, `PasswordForwardStoreInterface`, `ForwardOutcome`, `ForwardRunResult`.
- `PasswordSealer`: encrypts a forward's password while it waits (sodium; needs `ext-sodium`).
- `Migration\DropLocalPasswordHash`: the listener of `UserPasswordChanged`. It empties the local hash through the
  bridge's `LocalPasswordHashesInterface`, whoever made the change.
- `BridgeServices::passwordForwarder()`.
- `Migration\LegacyCredentialReport` and `LegacyReportResult` (TDD-010 §4.5): migrated users counted by the
  algorithm of their password. A legacy one means the user has not logged in to Keycloak since the export.
- `Migration\MigrationPreflight`, `PreflightCheck` and `PreflightStatus` (§4.6): Keycloak readable, the local id
  attribute declared, a clean dry run.
- `BridgeServices::legacyCredentialReport()` and `migrationPreflight()`.
- `BridgeServices::userMigrator()`, with its own lock TTL (two hours by default); `JobRunner::MIGRATION`.

## [0.3.0] - 2026-12-30

### Added

- `Events\JobRunner`: runs a scheduled job (the catch-up, the reconcile) under an optional lock, and records its
  last success and last failure (keycloak-cluster TDD-007). A run that finds the lock held is skipped, and a job
  that throws is recorded before its exception goes on.
- `Events\JobLockInterface` and `Events\JobLeaseInterface`, for the bridges to adapt their framework's lock. The
  lease releases only itself.
- `Events\JobStatusStoreInterface`, `Events\CacheJobStatusStore` (in the bridge cache, keys
  `keycloak_bridge.status.`) and `Events\JobStatus` with `isFresh()`, for a status command.
- `Events\JobReport`: the lines and the exit code of a status command, and its `--max-age` durations; with
  `JobRunner::BUSY_MESSAGE` and `JobRunner::NO_LOCK_WARNING`, the bridges print the same text.
- `BridgeServices::jobRunner()`, and the `events.lock_ttl` key (900 seconds by default) in `BridgeConfig`
  (`jobLockTtl`).
- `CatchUpResult::toCounts()` and `ReconcileResult::toCounts()`.

### Changed

- Requires `psr/clock` (the client already did).

## [0.2.0] - 2026-12-30

### Added

- `Config\BridgeConfig` and `Config\ConfigReader`, moved from laravel-keycloak-bridge 0.1 without its Laravel keys
  (`cache_store`, `security.user`): the bridge configuration array with the Laravel bridge's keys and defaults,
  checked, with errors that name the full key under a prefix (`keycloak` by default). `clientConfig()` and
  `catchUpClientConfig()` build the client's `KeycloakClientConfig`. `ConfigReader` is public, with `oneOf()`
  for a bridge's own modes (keycloak-cluster TDD-006 §4.6).
- `Assembly\BridgeServices`: the client, its service and every core service, built once each from a
  `BridgeConfig`, a PSR-18 client, PSR-17 factories, a PSR-6 pool or PSR-16 cache, an event sink and a logger,
  as the Laravel bridge 0.1's service provider built them. The app's custom mappers and property readers come
  from two optional closures.

### Changed

- Requires keycloak-php-client `^0.9` (was `^0.8 || ^0.9`), for `SimpleCachePool`, and `psr/http-client`,
  `psr/http-factory` and `psr/simple-cache`. Apps on the client 0.8 stay on the core 0.1.

## [0.1.1] - 2026-12-29

### Changed

- Accepts keycloak-php-client 0.9 as well as 0.8 (`^0.8 || ^0.9`). With 0.9, a PSR-16 cache can be given to the
  event deduplication and the catch-up cursor through the client's `Cache\SimpleCachePool` (keycloak-cluster
  TDD-006 §9 Q2). No code changed.

## [0.1.0] - 2026-12-28

### Added

- The core, moved from symfony-keycloak-bundle 0.6.0 (keycloak-cluster ADR 0016, TDD-005), with its tests.
  - Moved with namespace changes only:
    - `Config\UserEntityConfig`, `Config\UserEntityAttributeConfig`, `Config\UserEntityConfigFactory`;
    - `Mapper\LocalEntityMapper`, `Mapper\CallsignedLocalUserMapper`;
    - `Callsign\CallsignValuePrefixer` (was `Service\Internal`);
    - `Bootstrap\KeycloakBootstrapper`, `SigningKeys\SigningKeyRefresher`;
    - `Events\EventHandling`, `KeycloakUserMissing`, `KeycloakUserReconciled`, `CatchUpCursorStoreInterface`,
      `CacheCatchUpCursorStore`, `LocalUserIteratorInterface`.
  - Moved with a changed constructor: `Events\KeycloakEventHandler` takes an `EventSinkInterface`, in place of the
    bundle's PSR-14 dispatcher and Messenger bus. `Psr14EventSink` is the PSR-14 one.
- `Config\PropertyReaderInterface` and `ReflectionPropertyReader`. Attribute values are read through a reader, so
  models whose attributes are not declared properties (Eloquent) can be mapped. The default reader keeps the
  bundle's behaviour.
- `UserEntityConfig::fromArray()`: the bundle's `user_entities.<class>` keys, with its defaults and type checks.
  `attributes_map` entries need only `property`.
- `Jwt\JwtRequestAuthenticator`, `AcceptedToken`, `JwtAuthenticationFailure`, `FailureReason`: the bundle's JWT
  acceptance without Symfony types, with the same reason codes and status codes.
- `Events\WebhookRequestHandler` (and `WebhookOutcome`): the bundle's webhook controller without HttpFoundation.
- `Events\EventsCatchUp` (`CatchUpResult`) and `Events\EventsReconciler` (`ReconcileResult`): the loops of the
  bundle's catch-up and reconcile commands.

### Changed (compared with the bundle 0.6.0)

- `UserEntityConfig` refuses a blank realm.
- `WebhookRequestHandler` refuses an empty secret list or an empty secret when it is built. The bundle's Config
  tree did this; without the check every delivery would fail with an uncaught exception.
- `UserEntityConfig::__construct()` and the factory accept `attributes_map` entries without `attribute_name`,
  `jwt_claim_name` or `create_if_missing`. They were required in code and filled by the Config tree.

[Unreleased]: https://github.com/apacheborys/keycloak-bridge-core/compare/0.4.1...HEAD
[0.4.1]: https://github.com/apacheborys/keycloak-bridge-core/compare/0.4.0...0.4.1
[0.4.0]: https://github.com/apacheborys/keycloak-bridge-core/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/apacheborys/keycloak-bridge-core/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/apacheborys/keycloak-bridge-core/compare/0.1.1...0.2.0
[0.1.1]: https://github.com/apacheborys/keycloak-bridge-core/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/apacheborys/keycloak-bridge-core/releases/tag/0.1.0
