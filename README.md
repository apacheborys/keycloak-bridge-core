# Keycloak bridge core

The framework-free core of the Keycloak bridges for Symfony, Laravel and Yii3. It is built on
[keycloak-php-client](https://github.com/apacheborys/keycloak-php-client) and depends on PSR interfaces only.

It contains:
- user-entity configuration and mapping;
- the user-profile bootstrap;
- JWT acceptance of API requests;
- Keycloak event handling: the webhook route, catch-up and reconcile.

Applications use it through an adapter, not directly:
- [symfony-keycloak-bundle](https://github.com/apacheborys/symfony-keycloak-bundle);
- [laravel-keycloak-bridge](https://github.com/apacheborys/laravel-keycloak-bridge);
- [yii3-keycloak-bridge](https://github.com/apacheborys/yii3-keycloak-bridge).

The core is for writing such an adapter. The design is
[ADR 0016](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/adr/0016-shared-bridge-core-for-framework-adapters.md)
and
[TDD-005](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/tdd/TDD-005-bridge-core-and-laravel.md)
in the demo stand.

## Status

Released as GitHub tags (latest: 0.3.0). The package is not on Packagist. Install it from GitHub:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/apacheborys/keycloak-bridge-core" },
        { "type": "vcs", "url": "https://github.com/apacheborys/keycloak-php-client" }
    ],
    "require": { "apacheborys/keycloak-bridge-core": "^0.3" }
}
```

Requirements: PHP 8.4, keycloak-php-client ^0.9 (0.1.x also accepts ^0.8), `psr/cache`, `psr/simple-cache`,
`psr/clock`, `psr/event-dispatcher`, `psr/http-client`, `psr/http-factory`, `psr/log`, `ramsey/uuid`.

The event deduplication and the catch-up cursor take a PSR-6 pool. With a PSR-16 cache (Laravel, Yii3), wrap it
in the client's `SimpleCachePool`: `new \Apacheborys\KeycloakPhpClient\Cache\SimpleCachePool($cache)`.
`BridgeServices` does that for you.

## Components

| Namespace | What it does |
|---|---|
| `Assembly` | `BridgeServices`: the client and every service below, built once from a `BridgeConfig` and the app's PSR objects, for a framework container to expose |
| `Config` | `BridgeConfig` and `ConfigReader`: the bridge's configuration array, checked, with errors that name the key. `UserEntityConfig` / `UserEntityAttributeConfig`: how a local user maps to Keycloak (realm, identifier attribute, other attributes, roles). `UserEntityConfig::fromArray()` takes the keys of the Symfony bundle's `user_entities.<class>` node, with the same defaults. A `PropertyReaderInterface` reads attribute values: `ReflectionPropertyReader` for declared properties; adapters bring their own, such as an Eloquent reader |
| `Mapper` | `LocalEntityMapper` and `CallsignedLocalUserMapper`: the client's `LocalKeycloakUserBridgeMapperInterface` built from the config |
| `Callsign` | `CallsignValuePrefixer`: the application's callsign on identifier values and role names |
| `Bootstrap` | `KeycloakBootstrapper`: puts the configured attributes into the realm's user profile |
| `SigningKeys` | `SigningKeyRefresher`: refreshes the cached signing keys of the configured realms, for a scheduled command |
| `Jwt` | `JwtRequestAuthenticator`: from an `Authorization` header to an `AcceptedToken` (identifier, subject, roles), or a `JwtAuthenticationFailure` with its `FailureReason` and HTTP status |
| `Migration` | `UserMigrator`: moves the app's users into Keycloak, one at a time, resumable, with retries and a report (keycloak-cluster ADR 0019, TDD-010) |
| `Events` | `KeycloakEventHandler` (deduplicate, dispatch to an `EventSinkInterface`), `WebhookRequestHandler` (the webhook route without framework types), `EventsCatchUp`, `EventsReconciler` |

### A bridge in one object

A framework bridge reads its configuration array, builds one `BridgeServices`, and exposes its methods as lazy
shared container entries. The keys are the Laravel bridge's `config/keycloak.php`; the prefix only names them in
errors.

```php
$config = BridgeConfig::fromArray($params['apacheborys/yii3-keycloak-bridge'], 'apacheborys/yii3-keycloak-bridge');

$services = new BridgeServices(
    $config,
    $psr18Client,                  // the bridge's, with $config->httpTimeout and $config->httpConnectTimeout
    $requestFactory,
    $streamFactory,
    $cache,                        // PSR-6 pool or PSR-16 cache
    new Psr14EventSink($dispatcher),
    $logger,
    mapper: fn(string $class): object => $container->get($class),  // for user_entities.*.mapper other than the core's
    propertyReader: null,          // or fn(string $class): PropertyReaderInterface, for an ORM's models
);

$services->jwtRequestAuthenticator();   // also: keycloakHttpClient(), keycloakService(), userEntities(),
$services->webhookRequestHandler();     // callsignPrefixer(), bootstrapper(), signingKeyRefresher(), eventHandler()
$services->reconciler($localUsers);     // new on each call: the app's LocalUserIteratorInterface
$services->catchUp();                   // new on each call; LogicException when events.catch_up.enabled is false
$services->jobRunner($lock);            // new on each call: the app's JobLockInterface, or none
```

Nothing calls Keycloak until a service is used. Keys a single framework has (Laravel's `cache_store`, a bridge's
`security.user` modes) stay in the bridge, read with `new ConfigReader($array, $prefix)`, so the errors read alike.

### JWT acceptance

```php
$authenticator = new JwtRequestAuthenticator(
    jwtAcceptanceService: $keycloakService,          // the client's KeycloakServiceInterface
    allowedIssuers: ['https://sso.example.com/realms/users'],
    allowedAudiences: ['my-api'],
    userEntityConfigs: [$userConfig],
    callsignValuePrefixer: new CallsignValuePrefixer('my-app'),
    logger: $logger,
);

try {
    $token = $authenticator->authenticate($request->getHeaderLine('Authorization'));
    $token->getIdentifier(); // the local user id, callsign stripped
    $token->getRoles();
} catch (JwtAuthenticationFailure $failure) {
    // e.g. {"message": "Authentication failed.", "reason": "token_validation_failed"}
    $status = $failure->statusCode(exposeInfrastructureFailure: true); // 401, 403, 429, 502 or 503
    $reason = $failure->getReason()->value;
}
```

The checks run in order:
1. a bearer token is present;
2. it parses;
3. its issuer is allowed;
4. it is an access token;
5. the client verifies the signature, expiry and audience;
6. it carries the configured identifier claim.

Tokens and secrets are never logged.

### Events

```php
$handler = new KeycloakEventHandler($psr6Pool, new Psr14EventSink($psr14Dispatcher));
$webhook = new WebhookRequestHandler(new WebhookSignatureVerifier(), [$secret], $handler, $logger);

$outcome = $webhook->handle(
    $request->getHeaderLine('Content-Length'),
    static fn(): string => (string) $request->getBody(),
    $request->getHeaderLine(WebhookRequestHandler::SIGNATURE_HEADER),
    $request->getHeaderLine(WebhookRequestHandler::EVENT_ID_HEADER),
);
// send $outcome->getBody() as JSON with $outcome->getStatusCode()
```

The deduplication and catch-up cache keys are the bundle 0.6's, so an upgrade keeps what was remembered.

### Scheduled jobs

Since 0.3, `JobRunner` runs the catch-up and the reconcile on a schedule (keycloak-cluster TDD-007). It keeps a job
to one run per realm at a time, and records how each run ended:

```php
$runner = $services->jobRunner($lock);  // a JobLockInterface on the framework's lock; null runs without one

$run = $runner->run(JobRunner::CATCH_UP, $realm, fn(): array => $catchUp->run($realm, $from)->toCounts());
if (!$run->ran) {
    // another run holds the lock: not an error, exit 0
}

$report = JobReport::for($runner->status(JobRunner::CATCH_UP, $realm), JobRunner::CATCH_UP, $realm, $now, '30m');
// print $report->lines; exit 0 when $report->healthy, else 1
```

- **The lock.** `JobLockInterface::acquire()` takes it without waiting, with a TTL (`events.lock_ttl`, 900 seconds),
  and returns a `JobLeaseInterface` that releases only itself. A run that outlived its TTL therefore does not
  release the next run's lock. Its store must be shared by every host that runs the job.
- **The status.** The last success (with its counts) and the last failure (the exception class and message, cut to
  500 characters) are kept in the bridge cache under `keycloak_bridge.status.`, unless the app gives its own
  `JobStatusStoreInterface`. A job that throws is recorded, and its exception goes on to the caller.
- **The report.** `JobReport` gives the status command's lines and exit code, and reads `--max-age` (`90s`, `30m`,
  `2h`, `7d`). With `JobRunner::BUSY_MESSAGE` and `NO_LOCK_WARNING`, every bridge prints the same text.

### Moving users into Keycloak

Since 0.4, `UserMigrator` creates the app's users in Keycloak and writes each Keycloak id back (keycloak-cluster
ADR 0019, TDD-010 §4.1). The bridge gives a `MigrationUserSourceInterface` over its users; the command wraps the
run:

```php
$migrator = $services->userMigrator($source, $lock);  // the job lock: one run per user class at a time

$report = $migrator->run(
    new MigrationOptions(User::class, batch: 100, dryRun: false),
    onResult: $writer->write(...),                 // MigrationReportWriter: JSON lines or CSV, never a hash
    onProgress: fn(MigrationProgress $p) => $output->writeln($p->line()),
);
// null: another run holds the lock. Exit 0 when $report->isClean().
```

For each user without a Keycloak id:
1. it looks the user up by the local id attribute. One match is `linked`; two are a `conflict`.
2. Otherwise it creates the user:
   - with its hash (`created`);
   - without one (`created-password-to-set`, with `UPDATE_PASSWORD`). With `refuseWithoutHash`, such a user is
     `refused` instead.
   - A 409 is a `conflict`, never a link.
3. It writes the id back through `markMigrated()`, only if the user's hash did not change. If the app changed the
   password meanwhile, the user just created is deleted, and the user stays pending (`retried`).

More about a run:
- **Retries.** Keycloak calls are retried on 429 (after `Retry-After`), 5xx and lost connections; the write-back is
  retried on any error. Each gets 5 tries, with backoff and jitter, up to 30 s apart. A user still failing is
  `failed`, and the run goes on.
- **Resuming.** A user with no Keycloak id is still pending, so the next run picks it up. A write-back lost after a
  create is healed by that run: it finds the user and links it.
- **`verify`** also reads back the users that already have a Keycloak id: each comes out `skipped` or `conflict`.
- **The lock.** The lock's TTL is two hours by default (`$lockTtl`), and it is not renewed during a run.

### Between the migration and the cut-over

While the app still checks passwords itself, a password it changes must reach Keycloak too (keycloak-cluster
ADR 0020, TDD-010 §4.4). The app writes its own change, and only to Keycloak; every app learns of it from Keycloak's
`user.password_changed`.

```php
// Where the app changes a password (the change-password and reset flows); not on a re-hash at login:
$services->passwordForwarder($store)->forward($user, $plainPassword);  // null: not migrated yet, nothing to do

// A worker, for a table store (a queue's consumer calls send() for each message instead):
$result = $forwarder->sendPending(100);  // sent, gone, rejected, retrying, given up

// The listener of Keycloak's UserPasswordChanged, in every app (this one too):
$dispatcher->listen(UserPasswordChanged::class, new DropLocalPasswordHash($localHashes));
```

- **The store.** The bridge gives a `PasswordForwardStoreInterface`. It keeps each forward encrypted until it is
  sent: `PasswordSealer` (sodium, a key derived from the app's secret), or the framework's own encryption.
- **The worker.** A forward is removed once it is:
  - sent;
  - gone (Keycloak has no such user);
  - refused (Keycloak's password policy, say: logged as a warning);
  - or failed five times on 429, 5xx or a lost connection.
- **Only the latest password.** The store keeps one forward per Keycloak id, or a retried older password would
  overwrite a newer one. A queue store deduplicates on the Keycloak id. `sendPending()` also drops, unsent, an older
  forward it finds in the same batch.
- **The listener.** `LocalPasswordHashesInterface::forget()` empties the local hash of the user with that Keycloak id.
  The app's next login of that user then goes through Keycloak. A user the app does not know is not an error.

### Before the migration, and before the decommission

```php
$checks = $services->migrationPreflight(User::class)->run(
    fn() => $migrator->run(new MigrationOptions(User::class, limit: 100, dryRun: true)),
);
// print $check->line() for each; exit 0 when MigrationPreflight::passed($checks)

$result = $services->legacyCredentialReport($source)->run(User::class, onLegacy: $printLine);
// exit 0 when $result->isDone()
```

- **The pre-flight** (keycloak-cluster TDD-010 §4.6) checks three things:
  - Keycloak answers, and the client may read the realm's users;
  - the user profile declares the local id attribute;
  - a dry run of the first batch has no conflict or failure.

  It writes nothing. It cannot check the legacy-hash provider or the realm's flags: the client has no API for them,
  and the runbook checks them by hand.
- **The legacy report** (§4.5) reads each migrated user's password credential. A legacy algorithm (`php-bcrypt`,
  `symfony-pbkdf2`, …, `LegacyCredentialReport::LEGACY_ALGORITHMS`) means the user has not logged in to Keycloak
  since the export. The runbook removes the provider once the report is done: no legacy hash left, and no user that
  could not be read.

## Development

Run the checks with `composer check`. In keycloak-cluster, `make test REPO=keycloak-bridge-core` runs the CI
workflow locally on PHP 8.4, 8.5 and 8.6. The gates are the client's and the bundle's: PHP-CS-Fixer,
PHP_CodeSniffer, PHPStan max, Rector, the dependency analyser, PHPUnit with a line-coverage floor, and Infection on
the whole source. A fitness test fails if the core requires or imports a framework.

## License

MIT, see [LICENSE](LICENSE).
