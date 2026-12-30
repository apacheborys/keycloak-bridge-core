<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Events;

use Apacheborys\KeycloakBridgeCore\Events\JobReport;
use Apacheborys\KeycloakBridgeCore\Events\JobStatus;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JobReportTest extends TestCase
{
    private const int NOW = 1_767_225_600; // 2026-01-01T00:00:00+00:00

    public function testAFreshSuccess(): void
    {
        $report = JobReport::for(
            new JobStatus(new DateTimeImmutable('@' . (self::NOW - 600)), ['dispatched' => 2, 'pages' => 1]),
            'catch-up',
            'users',
            new DateTimeImmutable('@' . self::NOW),
            '30m',
        );

        self::assertTrue($report->healthy);
        self::assertSame([
            'catch-up, realm users: last success 2025-12-31T23:50:00+00:00 (dispatched 2, pages 1).',
            'OK: a run succeeded within 30m.',
        ], $report->lines);
    }

    public function testAStaleSuccessAfterAFailure(): void
    {
        $report = JobReport::for(
            new JobStatus(
                new DateTimeImmutable('@' . (self::NOW - 7200)),
                [],
                new DateTimeImmutable('@' . (self::NOW - 60)),
                'RuntimeException: Keycloak answered 503.',
            ),
            'reconcile',
            'users',
            new DateTimeImmutable('@' . self::NOW),
            '1h',
        );

        self::assertFalse($report->healthy);
        self::assertSame([
            'reconcile, realm users: last success 2025-12-31T22:00:00+00:00 (nothing to count).',
            'Last failure 2025-12-31T23:59:00+00:00: RuntimeException: Keycloak answered 503.',
            'STALE: no run succeeded within 1h.',
        ], $report->lines);
    }

    public function testNeverRan(): void
    {
        $report = JobReport::for(null, 'catch-up', 'users', new DateTimeImmutable('@' . self::NOW), '30m');

        self::assertFalse($report->healthy);
        self::assertSame([
            'catch-up, realm users: no successful run recorded.',
            'STALE: no run succeeded within 30m.',
        ], $report->lines);
    }

    public function testAFailureWithoutAMessage(): void
    {
        $report = JobReport::for(
            new JobStatus(null, [], new DateTimeImmutable('@' . self::NOW)),
            'catch-up',
            'users',
            new DateTimeImmutable('@' . self::NOW),
            '30m',
        );

        self::assertSame('Last failure 2026-01-01T00:00:00+00:00: ', $report->lines[1]);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function durations(): iterable
    {
        yield 'bare seconds' => ['90', 90];
        yield 'seconds' => ['90s', 90];
        yield 'minutes' => ['30m', 1800];
        yield 'hours' => ['2h', 7200];
        yield 'days' => ['7d', 604_800];
        yield 'the longest' => ['9999999', 9_999_999];
        yield 'one' => ['1', 1];
    }

    #[DataProvider('durations')]
    public function testReadsDurations(string $value, int $seconds): void
    {
        self::assertSame($seconds, JobReport::seconds($value));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badDurations(): iterable
    {
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'a leading zero' => ['030m'];
        yield 'negative' => ['-5m'];
        yield 'an unknown unit' => ['5w'];
        yield 'a unit alone' => ['m'];
        yield 'too long' => ['10000000'];
        yield 'a new line' => ["30m\n"];
        yield 'a space' => ['30 m'];
    }

    #[DataProvider('badDurations')]
    public function testRefusesOtherDurations(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(sprintf('--max-age: "%s" is not a duration', $value));
        JobReport::seconds($value);
    }

    public function testAReportRefusesABadDuration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        JobReport::for(null, 'catch-up', 'users', new DateTimeImmutable(), 'soon');
    }
}
