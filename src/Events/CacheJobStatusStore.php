<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use DateTimeImmutable;
use Override;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Keeps the job status in the cache pool that also keeps the catch-up cursor: a store that is emptied loses both,
 * and the status command then reports the job as never run.
 */
final readonly class CacheJobStatusStore implements JobStatusStoreInterface
{
    private const string KEY_PREFIX = 'keycloak_bridge.status.';

    public function __construct(private CacheItemPoolInterface $pool) {}

    #[Override]
    public function recordSuccess(string $job, string $realm, DateTimeImmutable $at, array $counts): void
    {
        $last = $this->last($job, $realm) ?? new JobStatus();
        $this->save($job, $realm, new JobStatus($at, $counts, $last->lastFailureAt, $last->lastError));
    }

    #[Override]
    public function recordFailure(string $job, string $realm, DateTimeImmutable $at, string $error): void
    {
        $last = $this->last($job, $realm) ?? new JobStatus();
        $this->save($job, $realm, new JobStatus($last->lastSuccessAt, $last->counts, $at, $error));
    }

    #[Override]
    public function last(string $job, string $realm): ?JobStatus
    {
        return JobStatus::fromArray($this->pool->getItem(self::key($job, $realm))->get());
    }

    private function save(string $job, string $realm, JobStatus $status): void
    {
        $item = $this->pool->getItem(self::key($job, $realm));
        $item->set($status->toArray());
        $this->pool->save($item);
    }

    private static function key(string $job, string $realm): string
    {
        return self::KEY_PREFIX . JobRunner::checkedJob($job) . '.' . hash('sha256', $realm);
    }
}
