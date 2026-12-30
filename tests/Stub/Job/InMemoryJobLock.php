<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub\Job;

use Apacheborys\KeycloakBridgeCore\Events\JobLeaseInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Override;

/**
 * A lock for tests: one holder per name, with an owner token, as the framework locks have.
 */
final class InMemoryJobLock implements JobLockInterface
{
    /** @var array<string, int> the owner token of each held name */
    public array $held = [];

    /** @var list<array{name: string, ttl: int}> */
    public array $acquired = [];

    private int $tokens = 0;

    #[Override]
    public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface
    {
        if (isset($this->held[$name])) {
            return null;
        }

        $token = ++$this->tokens;
        $this->held[$name] = $token;
        $this->acquired[] = ['name' => $name, 'ttl' => $ttlSeconds];

        return new InMemoryJobLease($this, $name, $token);
    }

    /**
     * What the TTL does: the lock goes, whoever held it.
     */
    public function expire(string $name): void
    {
        unset($this->held[$name]);
    }

    public function releaseIfOwner(string $name, int $token): void
    {
        if (($this->held[$name] ?? null) === $token) {
            unset($this->held[$name]);
        }
    }
}
