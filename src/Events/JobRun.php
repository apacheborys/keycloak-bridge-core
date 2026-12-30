<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

/**
 * What JobRunner::run() did: ran the job, or skipped it because another run held the lock.
 */
final readonly class JobRun
{
    /**
     * @param array<string, int> $counts
     */
    private function __construct(
        public bool $ran,
        public array $counts,
    ) {}

    /**
     * @param array<string, int> $counts
     */
    public static function ran(array $counts): self
    {
        return new self(true, $counts);
    }

    public static function busy(): self
    {
        return new self(false, []);
    }
}
