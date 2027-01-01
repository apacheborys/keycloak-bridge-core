<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * One line of the migration report: never a hash or a password.
 */
final readonly class MigrationResult
{
    public function __construct(
        public string $key,
        public MigrationOutcome $outcome,
        public ?string $keycloakId = null,
        public ?string $reason = null,
    ) {}

    /**
     * @return array{key: string, outcome: string, keycloak_id: ?string, reason: ?string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'outcome' => $this->outcome->value,
            'keycloak_id' => $this->keycloakId,
            'reason' => $this->reason,
        ];
    }
}
