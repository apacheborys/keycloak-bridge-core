<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A password the app changed, waiting to be sent to Keycloak (keycloak-cluster ADR 0020, TDD-010 §4.4). The store
 * keeps it encrypted (PasswordSealer), and only until it is sent or given up.
 */
final readonly class PasswordForward
{
    public function __construct(
        public string $id,
        public string $realm,
        public string $keycloakId,
        #[\SensitiveParameter]
        public string $plainPassword,
        public DateTimeImmutable $createdAt,
        public int $attempts = 0,
    ) {
        if ($id === '' || $realm === '' || $keycloakId === '' || $plainPassword === '') {
            throw new InvalidArgumentException(
                'A password forward needs an id, a realm, a Keycloak id and a password.',
            );
        }

        if ($attempts < 0) {
            throw new InvalidArgumentException('A password forward cannot have fewer than 0 attempts.');
        }
    }

    /**
     * Never the password, in a dump or a log.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'realm' => $this->realm,
            'keycloakId' => $this->keycloakId,
            'plainPassword' => '***',
            'createdAt' => $this->createdAt,
            'attempts' => $this->attempts,
        ];
    }
}
