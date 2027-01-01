<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\Retry;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakConflictException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/** TDD-010 §4.1: 5 tries, exponential backoff with jitter, up to 30 s apart; a 429 waits its Retry-After. */
final class RetryTest extends TestCase
{
    public function testReturnsTheFirstSuccessAfterRetryableErrors(): void
    {
        $sleeps = [];
        $calls = 0;
        $retry = new Retry(5, 100, 1000, static function (int $ms) use (&$sleeps): void {
            $sleeps[] = $ms;
        }, static fn(int $max): int => $max);

        $result = $retry->call(static function () use (&$calls): string {
            if (++$calls < 4) {
                throw new RuntimeException('again');
            }

            return 'done';
        }, static fn(): bool => true);

        self::assertSame('done', $result);
        self::assertSame(4, $calls);
        self::assertSame([100, 200, 400], $sleeps);
    }

    public function testThrowsTheLastErrorAfterTheLastAttempt(): void
    {
        $calls = 0;
        $retry = new Retry(3, 0, 0, static function (): void {});

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('attempt 3');
        $retry->call(static function () use (&$calls): never {
            throw new RuntimeException('attempt ' . ++$calls);
        }, static fn(): bool => true);
    }

    public function testAnErrorThatIsNotRetryableIsThrownAtOnce(): void
    {
        $calls = 0;
        $retry = new Retry(5, 0, 0, static function (): never {
            self::fail('no sleep');
        });

        $this->expectException(RuntimeException::class);
        try {
            $retry->call(static function () use (&$calls): never {
                ++$calls;

                throw new RuntimeException('final');
            }, static fn(Throwable $e): bool => false);
        } finally {
            self::assertSame(1, $calls);
        }
    }

    public function testOneAttemptNeverSleeps(): void
    {
        $retry = new Retry(1, 10, 10, static function (): never {
            self::fail('no sleep');
        });

        $this->expectException(RuntimeException::class);
        $retry->call(static fn(): never => throw new RuntimeException('x'), static fn(): bool => true);
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function delayProvider(): iterable
    {
        // attempt, random part, expected: half of base * 2^(attempt-1), plus the random part
        yield 'first, no jitter' => [1, 0, 250];
        yield 'first, full jitter' => [1, 250, 500];
        yield 'third' => [3, 0, 1000];
        yield 'capped' => [10, 0, 1500];
        yield 'capped, full jitter' => [10, 1500, 3000];
        yield 'huge attempt stays capped' => [200, 0, 1500];
    }

    #[DataProvider('delayProvider')]
    public function testTheDelayDoublesWithJitterUpToTheCap(int $attempt, int $random, int $expected): void
    {
        $asked = [];
        $jitter = static function (int $max) use ($random, &$asked): int {
            $asked[] = $max;

            return $random;
        };
        $retry = new Retry(5, 500, 3000, static function (): void {}, $jitter);

        self::assertSame($expected, $retry->delayMs($attempt, new RuntimeException()));
        self::assertSame([intdiv(min(3000, 500 * 2 ** min($attempt - 1, 30)), 2)], $asked);
    }

    public function testARateLimitWaitsItsRetryAfterWithinTheCap(): void
    {
        $retry = new Retry(5, 500, 30_000, static function (): void {}, static fn(): int => 0);

        self::assertSame(7000, $retry->delayMs(1, self::rateLimit(7)));
        self::assertSame(30_000, $retry->delayMs(1, self::rateLimit(120)));
        self::assertSame(0, $retry->delayMs(1, self::rateLimit(0)));
        self::assertSame(250, $retry->delayMs(1, self::rateLimit(null)), 'no Retry-After: the backoff');
    }

    public function testTheDefaultRandomStaysWithinTheJitter(): void
    {
        $retry = new Retry(5, 1000, 1000);
        for ($i = 0; $i < 20; ++$i) {
            $delay = $retry->delayMs(1, new RuntimeException());
            self::assertGreaterThanOrEqual(500, $delay);
            self::assertLessThanOrEqual(1000, $delay);
        }
    }

    public function testTheDefaultSleepWaits(): void
    {
        $retry = new Retry(2, 20, 20, random: static fn(): int => 10);
        $calls = 0;
        $started = hrtime(true);

        $retry->call(static function () use (&$calls): bool {
            if (++$calls === 1) {
                throw new RuntimeException('again');
            }

            return true;
        }, static fn(): bool => true);

        self::assertGreaterThanOrEqual(19_000_000, hrtime(true) - $started);
    }

    /**
     * @return iterable<string, array{Throwable, bool}>
     */
    public static function transientProvider(): iterable
    {
        $context = new KeycloakErrorContext('POST', 'http://keycloak.test/users');
        yield '429' => [new KeycloakRateLimitException($context), true];
        yield '5xx' => [new KeycloakServerException($context), true];
        yield 'lost connection' => [new KeycloakTransportException($context), true];
        yield '400' => [
            new KeycloakTransportException(new KeycloakErrorContext('POST', 'http://keycloak.test/users', 400)),
            false,
        ];
        yield '409' => [new KeycloakConflictException($context), false];
        yield 'anything else' => [new RuntimeException(), false];
    }

    #[DataProvider('transientProvider')]
    public function testOnlyTransientKeycloakErrorsAreRetried(Throwable $e, bool $transient): void
    {
        self::assertSame($transient, Retry::isTransientKeycloakError($e));
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'no attempt' => [0, 0, 0];
        yield 'negative base' => [1, -1, 0];
        yield 'maximum under the base' => [1, 10, 9];
    }

    #[DataProvider('invalidProvider')]
    public function testRefusesAnInvalidPolicy(int $attempts, int $base, int $max): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Retry($attempts, $base, $max);
    }

    public function testTheDefaultPolicyIsFiveTriesFromHalfASecondUpToThirtySeconds(): void
    {
        $sleeps = [];
        $retry = new Retry(sleep: static function (int $ms) use (&$sleeps): void {
            $sleeps[] = $ms;
        }, random: static fn(int $max): int => $max);

        try {
            $retry->call(static fn(): never => throw new RuntimeException('down'), static fn(): bool => true);
        } catch (RuntimeException) {
        }

        self::assertSame([500, 1000, 2000, 4000], $sleeps);
        self::assertSame(30_000, $retry->delayMs(20, new RuntimeException()));
    }

    public function testAcceptsTheSmallestPolicy(): void
    {
        self::assertSame(0, new Retry(1, 0, 0)->delayMs(1, new RuntimeException()));
    }

    private static function rateLimit(?int $seconds): KeycloakRateLimitException
    {
        return new KeycloakRateLimitException(new KeycloakErrorContext(
            'POST',
            'http://keycloak.test/users',
            429,
            retryAfterSeconds: $seconds,
        ));
    }
}
