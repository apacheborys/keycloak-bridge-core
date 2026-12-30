<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

final readonly class ReconcileResult
{
    public function __construct(
        private int $reconciled,
        private int $missing,
        private bool $localUsersChecked,
    ) {}

    public function getReconciled(): int
    {
        return $this->reconciled;
    }

    public function getMissing(): int
    {
        return $this->missing;
    }

    /**
     * False when no LocalUserIterator is configured: missing users were not looked for.
     */
    public function areLocalUsersChecked(): bool
    {
        return $this->localUsersChecked;
    }

    /**
     * @return array{reconciled: int, missing: int}
     */
    public function toCounts(): array
    {
        return ['reconciled' => $this->reconciled, 'missing' => $this->missing];
    }
}
