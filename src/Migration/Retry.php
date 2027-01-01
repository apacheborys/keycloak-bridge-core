<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Retries a call with exponential backoff and jitter (keycloak-cluster TDD-010 §4.1): 5 tries by default, up to 30 s
 * apart. A 429 waits what its Retry-After asks, within the same cap.
 */
final readonly class Retry
{
    /** @var Closure(int): void */
    private Closure $sleep;

    /** @var Closure(int): int */
    private Closure $random;

    /**
     * @param ?Closure(int): void $sleep waits that many milliseconds
     * @param ?Closure(int): int $random a whole number from 0 to the argument
     */
    public function __construct(
        private int $attempts = 5,
        private int $baseDelayMs = 500,
        private int $maxDelayMs = 30_000,
        ?Closure $sleep = null,
        ?Closure $random = null,
    ) {
        if ($attempts < 1) {
            throw new InvalidArgumentException('A retry needs at least one attempt.');
        }

        if ($baseDelayMs < 0 || $maxDelayMs < $baseDelayMs) {
            throw new InvalidArgumentException('The delays must be at least 0, the maximum at least the base.');
        }

        $this->sleep = $sleep ?? static function (int $ms): void {
            usleep($ms * 1000);
        };
        $this->random = $random ?? static fn(int $max): int => random_int(0, $max);
    }

    /**
     * Keycloak's answers worth another try: 429, 5xx, and a lost connection. A 4xx other than 429 is final: the
     * client reports a 400 or 422 as a transport error too, but with its status.
     */
    public static function isTransientKeycloakError(Throwable $e): bool
    {
        return $e instanceof KeycloakRateLimitException
            || $e instanceof KeycloakServerException
            || ($e instanceof KeycloakTransportException && $e->getContext()->getStatusCode() === null);
    }

    /**
     * @template T
     *
     * @param Closure(): T $call
     * @param Closure(Throwable): bool $retryable
     *
     * @throws Throwable the last error, or the first one that is not retryable
     *
     * @return T
     */
    public function call(Closure $call, Closure $retryable): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $call();
            } catch (Throwable $e) {
                if ($attempt >= $this->attempts || !$retryable($e)) {
                    throw $e;
                }

                ($this->sleep)($this->delayMs($attempt, $e));
            }
        }
    }

    /**
     * Half the exponential delay, plus a random part up to the other half; or the Retry-After of a 429.
     */
    public function delayMs(int $attempt, Throwable $e): int
    {
        $retryAfter = $e instanceof KeycloakRateLimitException ? $e->getContext()->getRetryAfterSeconds() : null;
        if ($retryAfter !== null) {
            return min($this->maxDelayMs, $retryAfter * 1000);
        }

        $delay = (int) min($this->maxDelayMs, $this->baseDelayMs * 2 ** min($attempt - 1, 30));
        $half = intdiv($delay, 2);

        return $delay - $half + ($this->random)($half);
    }
}
