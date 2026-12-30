<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Events;

use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\JobStatus;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryCachePool;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JobStatusTest extends TestCase
{
    public function testIsFreshWithinTheMaximumAge(): void
    {
        $status = new JobStatus(new DateTimeImmutable('@1000'));

        self::assertTrue($status->isFresh(new DateTimeImmutable('@1600'), 600));
        self::assertFalse($status->isFresh(new DateTimeImmutable('@1601'), 600));
        self::assertFalse(new JobStatus()->isFresh(new DateTimeImmutable('@1000'), 600), 'never succeeded');
        self::assertFalse(
            new JobStatus(null, [], new DateTimeImmutable('@1000'), 'x')->isFresh(new DateTimeImmutable('@1000'), 600),
            'a failure is not a success',
        );
    }

    public function testAcceptsAMaximumAgeOfOneSecond(): void
    {
        self::assertTrue(new JobStatus(new DateTimeImmutable('@1000'))->isFresh(new DateTimeImmutable('@1001'), 1));
    }

    public function testRefusesAMaximumAgeBelowOneSecond(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new JobStatus()->isFresh(new DateTimeImmutable(), 0);
    }

    public function testRoundTrips(): void
    {
        $status = new JobStatus(
            new DateTimeImmutable('@1000'),
            ['dispatched' => 1, 'pages' => 2],
            new DateTimeImmutable('@900'),
            'RuntimeException: x',
        );

        self::assertEquals($status, JobStatus::fromArray($status->toArray()));
        self::assertEquals(new JobStatus(), JobStatus::fromArray(new JobStatus()->toArray()));
        self::assertEquals(new JobStatus(), JobStatus::fromArray([]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function junk(): iterable
    {
        yield 'text' => ['text'];
        yield 'success not a time' => [['success' => '1000']];
        yield 'failure not a time' => [['failure' => 1.5]];
        yield 'error not text' => [['error' => 5]];
        yield 'counts not a list' => [['counts' => 'x']];
        yield 'a count not a number' => [['counts' => ['pages' => '1']]];
        yield 'a count without a name' => [['counts' => [1]]];
    }

    #[DataProvider('junk')]
    public function testIgnoresWhatIsNotAStatus(mixed $value): void
    {
        self::assertNull(JobStatus::fromArray($value));
    }

    public function testTheCacheStoreKeepsSuccessAndFailureApartPerJobAndRealm(): void
    {
        $pool = new InMemoryCachePool();
        $store = new CacheJobStatusStore($pool);

        self::assertNull($store->last('catch-up', 'demo'));
        $store->recordFailure('catch-up', 'demo', new DateTimeImmutable('@900'), 'first');
        $store->recordSuccess('catch-up', 'demo', new DateTimeImmutable('@1000'), ['pages' => 1]);
        $store->recordSuccess('reconcile', 'demo', new DateTimeImmutable('@1100'), ['reconciled' => 5]);

        self::assertEquals(
            new JobStatus(new DateTimeImmutable('@1000'), ['pages' => 1], new DateTimeImmutable('@900'), 'first'),
            $store->last('catch-up', 'demo'),
        );
        self::assertSame(['reconciled' => 5], $store->last('reconcile', 'demo')?->counts);
        self::assertNull($store->last('catch-up', 'other'));
        self::assertArrayHasKey('keycloak_bridge.status.catch-up.' . hash('sha256', 'demo'), $pool->values);

        $store->recordFailure('catch-up', 'demo', new DateTimeImmutable('@1200'), 'second');
        self::assertEquals(
            new JobStatus(new DateTimeImmutable('@1000'), ['pages' => 1], new DateTimeImmutable('@1200'), 'second'),
            $store->last('catch-up', 'demo'),
        );
    }

    public function testTheCacheStoreRefusesABadJobName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CacheJobStatusStore(new InMemoryCachePool())->last('a.b', 'demo');
    }
}
