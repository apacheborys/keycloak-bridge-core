# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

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

[Unreleased]: https://github.com/apacheborys/keycloak-bridge-core/compare/0.1.1...HEAD
[0.1.1]: https://github.com/apacheborys/keycloak-bridge-core/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/apacheborys/keycloak-bridge-core/releases/tag/0.1.0
