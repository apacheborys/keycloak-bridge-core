<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * The app's users, as each bridge reads and writes them for the migration (keycloak-cluster TDD-010 §4.1).
 */
interface MigrationUserSourceInterface
{
    /**
     * Users of the class without a Keycloak id, in key order, after the key (from the start when null).
     *
     * @param class-string $className
     *
     * @return iterable<MigrationCandidate> at most $batch
     */
    public function pending(string $className, ?string $afterKey, int $batch): iterable;

    /**
     * @param class-string $className
     */
    public function countPending(string $className): int;

    /**
     * Users of the class with a Keycloak id, in key order, after the key; for --verify.
     *
     * @param class-string $className
     *
     * @return iterable<MigrationCandidate> at most $batch
     */
    public function migrated(string $className, ?string $afterKey, int $batch): iterable;

    /**
     * Writes the Keycloak id into the app's database, only if the user's hash is still the one in the candidate (a
     * conditional update), before the next user.
     *
     * @return bool false when the app changed the password since the candidate was read: nothing is written
     */
    public function markMigrated(MigrationCandidate $candidate, string $keycloakId): bool;
}
