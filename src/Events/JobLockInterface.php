<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

/**
 * Keeps a scheduled job (catch-up, reconcile) to one run per realm at a time (keycloak-cluster TDD-007 §4.1). Each
 * bridge adapts its framework's lock; the store must be shared by every host that runs the job.
 */
interface JobLockInterface
{
    /**
     * Takes the lock without waiting.
     *
     * @param int $ttlSeconds the lock expires after this, so a crashed run does not hold it for ever
     *
     * @return ?JobLeaseInterface null when another run holds the lock
     */
    public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface;
}
