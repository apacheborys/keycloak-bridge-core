<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * Where a run stands after a batch: done of total, users per second, time left.
 */
final readonly class MigrationProgress
{
    public function __construct(
        public int $done,
        public int $total,
        public float $elapsedSeconds,
    ) {}

    public function perSecond(): float
    {
        return $this->elapsedSeconds > 0.0 ? $this->done / $this->elapsedSeconds : 0.0;
    }

    /**
     * @return ?int null until the pace is known
     */
    public function secondsLeft(): ?int
    {
        $pace = $this->perSecond();

        return $pace > 0.0 ? (int) ceil(max(0, $this->total - $this->done) / $pace) : null;
    }

    public function line(): string
    {
        $left = $this->secondsLeft();

        return sprintf(
            '%d of %d users, %.1f/s, %s left',
            $this->done,
            $this->total,
            $this->perSecond(),
            $left === null ? '?' : gmdate($left >= 3600 ? 'G\h i\m' : 'i\m s\s', $left),
        );
    }
}
