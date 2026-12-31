<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * One line of keycloak:migration:preflight.
 */
final readonly class PreflightCheck
{
    public function __construct(
        public string $name,
        public PreflightStatus $status,
        public string $message,
    ) {}

    public function line(): string
    {
        return sprintf('[%s] %s: %s', $this->status->value, $this->name, $this->message);
    }
}
