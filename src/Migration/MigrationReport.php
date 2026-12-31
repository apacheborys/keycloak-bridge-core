<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * The counts of a run, per outcome. The lines themselves go to the run's listener, so a run of any size keeps only
 * these counts.
 */
final class MigrationReport
{
    /** @var array<string, int> */
    private array $counts = [];

    public function add(MigrationResult $result): void
    {
        $outcome = $result->outcome->value;
        $this->counts[$outcome] = ($this->counts[$outcome] ?? 0) + 1;
    }

    public function count(MigrationOutcome $outcome): int
    {
        return $this->counts[$outcome->value] ?? 0;
    }

    public function total(): int
    {
        return array_sum($this->counts);
    }

    /**
     * True when no user is a conflict or a failure: the command exits 0.
     */
    public function isClean(): bool
    {
        return $this->count(MigrationOutcome::Conflict) === 0 && $this->count(MigrationOutcome::Failed) === 0;
    }

    /**
     * @return array<string, int> per outcome, in the enum's order, zeros left out
     */
    public function counts(): array
    {
        $counts = [];
        foreach (MigrationOutcome::cases() as $outcome) {
            if (isset($this->counts[$outcome->value])) {
                $counts[$outcome->value] = $this->counts[$outcome->value];
            }
        }

        return $counts;
    }

    public function summary(): string
    {
        $parts = [];
        foreach ($this->counts() as $outcome => $count) {
            $parts[] = $outcome . ' ' . $count;
        }

        return $parts === [] ? 'no users to migrate' : implode(', ', $parts);
    }
}
