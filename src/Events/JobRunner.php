<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Runs a scheduled job (catch-up, reconcile) under a lock and records how it ended (keycloak-cluster TDD-007).
 *
 * - Another run holds the lock: the job is skipped, logged at INFO, and nothing is recorded.
 * - The job returns: its counts are recorded as the last success.
 * - The job throws: the error is recorded as the last failure, and the exception goes on to the caller.
 *
 * Without a lock, runs are not kept apart; the bridges' commands say so.
 */
final readonly class JobRunner
{
    public const string CATCH_UP = 'catch-up';
    public const string RECONCILE = 'reconcile';
    public const string MIGRATION = 'migration';

    /** What the bridges' commands print, so that they read alike: sprintf() with the realm. */
    public const string BUSY_MESSAGE = 'Realm %s: another run holds the lock; skipped.';

    /** sprintf() with the job. */
    public const string NO_LOCK_WARNING = 'No lock is configured: overlapping runs of %s are not kept apart.';

    private const int ERROR_LENGTH = 500;

    public function __construct(
        private JobStatusStoreInterface $status,
        private ?JobLockInterface $lock = null,
        private int $lockTtl = 900,
        private ?ClockInterface $clock = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        if ($lockTtl < 1) {
            throw new InvalidArgumentException('The lock TTL must be at least one second.');
        }
    }

    public function hasLock(): bool
    {
        return $this->lock !== null;
    }

    public function status(string $job, string $realm): ?JobStatus
    {
        return $this->status->last(self::checkedJob($job), $realm);
    }

    /**
     * @param Closure(): array<string, int> $work the job; returns its counts
     *
     * @throws Throwable what the job threw, after it is recorded
     */
    public function run(string $job, string $realm, Closure $work): JobRun
    {
        $job = self::checkedJob($job);
        $lease = $this->lock?->acquire(
            'keycloak_bridge.lock.' . $job . '.' . hash('sha256', $realm),
            $this->lockTtl,
        );
        if ($this->lock !== null && $lease === null) {
            $this->logger->info('Keycloak {job} skipped: another run holds the lock.', [
                'job' => $job,
                'realm' => $realm,
            ]);

            return JobRun::busy();
        }

        try {
            try {
                $counts = $work();
            } catch (Throwable $e) {
                $this->recordFailure($job, $realm, $e);

                throw $e;
            }

            $this->status->recordSuccess($job, $realm, $this->now(), $counts);
            $this->logger->info('Keycloak {job} done.', ['job' => $job, 'realm' => $realm] + $counts);

            return JobRun::ran($counts);
        } finally {
            $lease?->release();
        }
    }

    /**
     * @internal the job names that go into store and lock keys
     */
    public static function checkedJob(string $job): string
    {
        if (preg_match('/^[a-z][a-z0-9-]{0,31}\z/', $job) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'The job name "%s" must be lower-case letters, digits and dashes, starting with a letter.',
                $job,
            ));
        }

        return $job;
    }

    private function recordFailure(string $job, string $realm, Throwable $e): void
    {
        $error = $e::class . ': ' . $e->getMessage();
        // Cut by characters, not bytes, without needing ext-mbstring; invalid UTF-8 is cut by bytes.
        $error = preg_match('/^.{0,' . self::ERROR_LENGTH . '}/su', $error, $m) === 1
            ? $m[0]
            : substr($error, 0, self::ERROR_LENGTH);
        try {
            $this->status->recordFailure($job, $realm, $this->now(), $error);
        } catch (Throwable $storeError) {
            // The job's own error matters more; the status store's goes to the log.
            $this->logger->warning('The status of Keycloak {job} could not be recorded: {error}', [
                'job' => $job,
                'realm' => $realm,
                'error' => $storeError->getMessage(),
            ]);
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock?->now() ?? new DateTimeImmutable();
    }
}
