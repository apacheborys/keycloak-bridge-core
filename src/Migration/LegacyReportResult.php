<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * The counts of keycloak:users:legacy-report (keycloak-cluster TDD-010 §4.5).
 */
final readonly class LegacyReportResult
{
    /**
     * @param array<string, int> $byAlgorithm password credentials per algorithm, sorted by algorithm
     */
    public function __construct(
        public int $users = 0,
        public int $done = 0,
        public int $legacy = 0,
        public int $withoutPassword = 0,
        public int $missing = 0,
        public int $failed = 0,
        public array $byAlgorithm = [],
    ) {}

    /**
     * True when no migrated user still has a legacy hash, and every user was read: the decommission phase may start.
     */
    public function isDone(): bool
    {
        return $this->legacy === 0 && $this->failed === 0;
    }

    /**
     * @return array<string, int>
     */
    public function toCounts(): array
    {
        return [
            'users' => $this->users,
            'done' => $this->done,
            'legacy' => $this->legacy,
            'without_password' => $this->withoutPassword,
            'missing' => $this->missing,
            'failed' => $this->failed,
        ];
    }
}
