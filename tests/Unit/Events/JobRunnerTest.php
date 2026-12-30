<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Events;

use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\JobStatus;
use Apacheborys\KeycloakBridgeCore\Events\JobStatusStoreInterface;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryCachePool;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryLogger;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Job\FixedClock;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Job\InMemoryJobLock;
use DateTimeImmutable;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;

final class JobRunnerTest extends TestCase
{
    private const string LOCK = 'keycloak_bridge.lock.catch-up.';

    private InMemoryJobLock $lock;
    private CacheJobStatusStore $status;
    private FixedClock $clock;
    private InMemoryLogger $logger;

    #[Override]
    protected function setUp(): void
    {
        $this->lock = new InMemoryJobLock();
        $this->status = new CacheJobStatusStore(new InMemoryCachePool());
        $this->clock = new FixedClock();
        $this->logger = new InMemoryLogger();
    }

    public function testRunsUnderTheLockAndRecordsTheSuccess(): void
    {
        $held = null;
        $run = $this->runner()->run(JobRunner::CATCH_UP, 'demo', function () use (&$held): array {
            $held = $this->lock->held;

            return ['dispatched' => 2];
        });

        self::assertTrue($run->ran);
        self::assertSame(['dispatched' => 2], $run->counts);
        self::assertSame([self::LOCK . hash('sha256', 'demo')], array_keys((array) $held));
        self::assertSame([['name' => self::LOCK . hash('sha256', 'demo'), 'ttl' => 600]], $this->lock->acquired);
        self::assertSame([], $this->lock->held, 'released after the run');
        self::assertEquals(
            new JobStatus($this->clock->now, ['dispatched' => 2]),
            $this->runner()->status(JobRunner::CATCH_UP, 'demo'),
        );
        self::assertSame(LogLevel::INFO, $this->logger->records[0]['level']);
        self::assertSame(
            ['job' => 'catch-up', 'realm' => 'demo', 'dispatched' => 2],
            $this->logger->records[0]['context'],
        );
    }

    public function testSkipsWhenAnotherRunHoldsTheLock(): void
    {
        $this->lock->acquire(self::LOCK . hash('sha256', 'demo'), 60);
        $called = false;

        $run = $this->runner()->run(JobRunner::CATCH_UP, 'demo', static function () use (&$called): array {
            $called = true;

            return [];
        });

        self::assertFalse($run->ran);
        self::assertSame([], $run->counts);
        self::assertFalse($called);
        self::assertNull($this->status->last(JobRunner::CATCH_UP, 'demo'), 'the other run records');
        self::assertCount(1, $this->lock->held, 'the other run keeps its lock');
        self::assertSame(LogLevel::INFO, $this->logger->records[0]['level']);
        self::assertStringContainsString('another run holds the lock', $this->logger->records[0]['message']);
        self::assertSame(['job' => 'catch-up', 'realm' => 'demo'], $this->logger->records[0]['context']);
    }

    public function testOtherRealmsAndJobsAreNotBlocked(): void
    {
        $this->lock->acquire(self::LOCK . hash('sha256', 'demo'), 60);

        self::assertTrue($this->runner()->run(JobRunner::CATCH_UP, 'other', static fn(): array => [])->ran);
        self::assertTrue($this->runner()->run(JobRunner::RECONCILE, 'demo', static fn(): array => [])->ran);
    }

    public function testRecordsTheFailureReleasesAndRethrows(): void
    {
        $this->status->recordSuccess(JobRunner::CATCH_UP, 'demo', new DateTimeImmutable('@100'), ['pages' => 1]);
        $error = new RuntimeException('Keycloak answered 503.');

        try {
            $this->runner()->run(JobRunner::CATCH_UP, 'demo', static fn(): array => throw $error);
            self::fail('The error must reach the caller.');
        } catch (RuntimeException $e) {
            self::assertSame($error, $e);
        }

        self::assertSame([], $this->lock->held);
        self::assertEquals(
            new JobStatus(
                new DateTimeImmutable('@100'),
                ['pages' => 1],
                $this->clock->now,
                'RuntimeException: Keycloak answered 503.',
            ),
            $this->status->last(JobRunner::CATCH_UP, 'demo'),
        );
    }

    public function testCutsALongErrorByCharacters(): void
    {
        $message = str_repeat('é', 600);

        try {
            $this->runner()->run(
                JobRunner::CATCH_UP,
                'demo',
                static fn(): array => throw new RuntimeException($message),
            );
        } catch (RuntimeException) {
        }

        $error = (string) $this->status->last(JobRunner::CATCH_UP, 'demo')?->lastError;
        self::assertSame(500, preg_match_all('/./su', $error));
        self::assertStringStartsWith('RuntimeException: éé', $error);
    }

    public function testCutsInvalidUtf8ByBytes(): void
    {
        try {
            $this->runner()->run(
                JobRunner::CATCH_UP,
                'demo',
                static fn(): array => throw new RuntimeException(str_repeat("\xff", 600)),
            );
        } catch (RuntimeException) {
        }

        self::assertSame(
            'RuntimeException: ' . str_repeat("\xff", 482),
            $this->status->last(JobRunner::CATCH_UP, 'demo')?->lastError,
        );
    }

    public function testAFailingStatusStoreDoesNotHideTheJobsError(): void
    {
        $store = new class implements JobStatusStoreInterface {
            #[Override]
            public function recordSuccess(string $job, string $realm, DateTimeImmutable $at, array $counts): void {}

            #[Override]
            public function recordFailure(string $job, string $realm, DateTimeImmutable $at, string $error): void
            {
                throw new RuntimeException('cache down');
            }

            #[Override]
            public function last(string $job, string $realm): ?JobStatus
            {
                return null;
            }
        };
        $runner = new JobRunner($store, $this->lock, 600, $this->clock, $this->logger);

        $this->expectExceptionMessageIsOrContains('the job');
        try {
            $runner->run(JobRunner::CATCH_UP, 'demo', static fn(): array => throw new RuntimeException('the job'));
        } finally {
            self::assertSame([], $this->lock->held);
            self::assertSame(LogLevel::WARNING, $this->logger->records[0]['level']);
            self::assertSame(
                ['job' => 'catch-up', 'realm' => 'demo', 'error' => 'cache down'],
                $this->logger->records[0]['context'],
            );
        }
    }

    public function testAStaleLeaseDoesNotReleaseTheNextRunsLock(): void
    {
        $name = self::LOCK . hash('sha256', 'demo');

        $this->runner()->run(JobRunner::CATCH_UP, 'demo', function () use ($name): array {
            $this->lock->expire($name); // this run outlived its TTL
            $this->lock->acquire($name, 600); // and the next run took the lock

            return [];
        });

        self::assertArrayHasKey($name, $this->lock->held);
    }

    public function testRunsWithoutALock(): void
    {
        $runner = new JobRunner($this->status);

        self::assertFalse($runner->hasLock());
        self::assertTrue($this->runner()->hasLock());
        self::assertTrue($runner->run(JobRunner::RECONCILE, 'demo', static fn(): array => ['reconciled' => 3])->ran);
        self::assertSame(['reconciled' => 3], $this->status->last(JobRunner::RECONCILE, 'demo')?->counts);
        self::assertNotNull($this->status->last(JobRunner::RECONCILE, 'demo')->lastSuccessAt);
    }

    public function testRefusesATtlBelowOneSecond(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new JobRunner($this->status, null, 0);
    }

    public function testTheDefaultTtlIsFifteenMinutesAndOneSecondIsAccepted(): void
    {
        new JobRunner($this->status, $this->lock)->run(JobRunner::CATCH_UP, 'demo', static fn(): array => []);
        new JobRunner($this->status, $this->lock, 1)->run(JobRunner::CATCH_UP, 'other', static fn(): array => []);

        self::assertSame([900, 1], array_column($this->lock->acquired, 'ttl'));
    }

    #[DataProvider('badJobs')]
    public function testRefusesBadJobNames(string $job): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($job === '' ? 'The job name ""' : $job);
        $this->runner()->run($job, 'demo', static fn(): array => []);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badJobs(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['Catch-up'];
        yield 'a dot' => ['catch.up'];
        yield 'a digit first' => ['1job'];
        yield 'too long' => [str_repeat('a', 33)];
        yield 'a new line' => ["catch-up\n"];
    }

    public function testAcceptsTheLongestJobName(): void
    {
        self::assertSame(str_repeat('a', 32), JobRunner::checkedJob(str_repeat('a', 32)));
        self::assertSame('a', JobRunner::checkedJob('a'));
    }

    private function runner(): JobRunner
    {
        return new JobRunner($this->status, $this->lock, 600, $this->clock, $this->logger);
    }
}
