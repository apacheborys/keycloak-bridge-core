<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * What `keycloak:events:status` prints and its exit code, the same in every bridge (keycloak-cluster TDD-007 §4.3).
 * It reads only the status store, so it answers while Keycloak is down.
 */
final readonly class JobReport
{
    /**
     * @param list<string> $lines
     */
    private function __construct(
        public bool $healthy,
        public array $lines,
    ) {}

    public static function for(
        ?JobStatus $status,
        string $job,
        string $realm,
        DateTimeImmutable $now,
        string $maxAge,
    ): self {
        $seconds = self::seconds($maxAge);
        $status ??= new JobStatus();
        $lines = [];
        $lines[] = $status->lastSuccessAt === null
            ? sprintf('%s, realm %s: no successful run recorded.', $job, $realm)
            : sprintf(
                '%s, realm %s: last success %s (%s).',
                $job,
                $realm,
                $status->lastSuccessAt->format(DATE_ATOM),
                self::counts($status->counts),
            );
        if ($status->lastFailureAt !== null) {
            $lines[] = sprintf(
                'Last failure %s: %s',
                $status->lastFailureAt->format(DATE_ATOM),
                $status->lastError ?? '',
            );
        }

        $healthy = $status->isFresh($now, $seconds);
        $lines[] = $healthy
            ? sprintf('OK: a run succeeded within %s.', $maxAge)
            : sprintf('STALE: no run succeeded within %s.', $maxAge);

        return new self($healthy, $lines);
    }

    /**
     * Seconds in "90", "90s", "30m", "2h" or "7d".
     *
     * @throws InvalidArgumentException naming the value
     */
    public static function seconds(string $maxAge): int
    {
        if (preg_match('/^([1-9]\d{0,6})([smhd]?)\z/', $maxAge, $m) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '--max-age: "%s" is not a duration such as 90s, 30m, 2h or 7d.',
                $maxAge,
            ));
        }

        return (int) $m[1] * match ($m[2]) {
            'm' => 60,
            'h' => 3600,
            'd' => 86_400,
            default => 1,
        };
    }

    /**
     * @param array<string, int> $counts
     */
    private static function counts(array $counts): string
    {
        if ($counts === []) {
            return 'nothing to count';
        }

        $parts = [];
        foreach ($counts as $name => $count) {
            $parts[] = $name . ' ' . $count;
        }

        return implode(', ', $parts);
    }
}
