<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Jwt;

use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;

/**
 * A token JwtRequestAuthenticator accepted.
 */
final readonly class AcceptedToken
{
    /**
     * @param non-empty-string $identifier the local user id from the identifier claim, callsign stripped
     * @param list<string> $roles realm and client roles as the token carries them, not yet normalised
     */
    public function __construct(
        private string $identifier,
        private array $roles,
        private string $rawToken,
        private JsonWebToken $jwt,
    ) {}

    /**
     * @return non-empty-string
     */
    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    /**
     * The Keycloak user id (`sub`).
     */
    public function getSubject(): string
    {
        return $this->jwt->getPayload()->getSub()->toString();
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getRawToken(): string
    {
        return $this->rawToken;
    }

    public function getJwt(): JsonWebToken
    {
        return $this->jwt;
    }
}
