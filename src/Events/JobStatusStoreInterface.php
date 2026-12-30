<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use DateTimeImmutable;

/**
 * Where the last run of each scheduled job is kept, for `keycloak:events:status` (keycloak-cluster TDD-007 §4.2).
 */
interface JobStatusStoreInterface
{
    /**
     * @param array<string, int> $counts
     */
    public function recordSuccess(string $job, string $realm, DateTimeImmutable $at, array $counts): void;

    public function recordFailure(string $job, string $realm, DateTimeImmutable $at, string $error): void;

    /**
     * @return ?JobStatus null when the job never ran, or its store was emptied
     */
    public function last(string $job, string $realm): ?JobStatus;
}
