<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserCredentialsDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserCredential;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Closure;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * How many migrated users still have a legacy hash (keycloak-cluster TDD-010 §4.5). Keycloak re-hashes a password
 * into its own algorithm at the first login, so a legacy algorithm also means the user has not logged in to Keycloak
 * since the export. The decommission phase of the runbook waits for zero.
 */
final readonly class LegacyCredentialReport
{
    /** The ids of the legacy-hash provider (keycloak-cluster ADR 0011), aliases included. */
    public const array LEGACY_ALGORITHMS = [
        'php-argon2',
        'php-bcrypt',
        'symfony-message-digest',
        'symfony-pbkdf2',
        'md5',
        'argon',
        'argon2i',
        'argon2id',
        'bcrypt',
    ];

    /** @var Closure(class-string): string */
    private Closure $realmOf;

    /**
     * @param Closure(class-string): string $realmOf the realm of a user class
     */
    public function __construct(
        private KeycloakHttpClientInterface $keycloak,
        private MigrationUserSourceInterface $source,
        Closure $realmOf,
        private Retry $retry = new Retry(),
    ) {
        $this->realmOf = $realmOf;
    }

    /**
     * @param class-string $className
     * @param ?Closure(string, string, string): void $onLegacy each user still on a legacy hash: key, Keycloak id,
     *                                                     algorithm (--list)
     */
    public function run(string $className, int $batch = 100, ?Closure $onLegacy = null): LegacyReportResult
    {
        $realm = ($this->realmOf)($className);
        $counts = ['users' => 0, 'done' => 0, 'legacy' => 0, 'withoutPassword' => 0, 'missing' => 0, 'failed' => 0];
        $byAlgorithm = [];
        $cursor = null;
        do {
            $seen = 0;
            foreach ($this->source->migrated($className, $cursor, $batch) as $candidate) {
                ++$seen;
                ++$counts['users'];
                $cursor = $candidate->key;
                $keycloakId = (string) $candidate->user->getKeycloakId();
                $algorithm = $this->passwordAlgorithm($realm, $keycloakId);
                if (!is_string($algorithm)) {
                    ++$counts[$algorithm->value];

                    continue;
                }

                $byAlgorithm[$algorithm] = ($byAlgorithm[$algorithm] ?? 0) + 1;
                if (!in_array($algorithm, self::LEGACY_ALGORITHMS, true)) {
                    ++$counts['done'];

                    continue;
                }

                ++$counts['legacy'];
                if ($onLegacy !== null) {
                    $onLegacy($candidate->key, $keycloakId, $algorithm);
                }
            }
        } while ($seen === $batch);

        ksort($byAlgorithm, SORT_STRING);

        return new LegacyReportResult(...$counts, byAlgorithm: $byAlgorithm);
    }

    /**
     * @return LegacyUserState|string the algorithm of the user's password, or why there is none
     */
    private function passwordAlgorithm(string $realm, string $keycloakId): LegacyUserState|string
    {
        if (!Uuid::isValid($keycloakId)) {
            return LegacyUserState::Missing;
        }

        try {
            $credentials = $this->retry->call(
                fn(): array => $this->keycloak->getUserCredentials(
                    new GetUserCredentialsDto($realm, Uuid::fromString($keycloakId)),
                ),
                Retry::isTransientKeycloakError(...),
            );
        } catch (KeycloakNotFoundException) {
            return LegacyUserState::Missing;
        } catch (Throwable) {
            return LegacyUserState::Failed;
        }

        foreach ($credentials as $credential) {
            if ($credential instanceof KeycloakUserCredential && $credential->isPassword()) {
                return $credential->getAlgorithm() ?? '(unknown)';
            }
        }

        return LegacyUserState::WithoutPassword;
    }
}
