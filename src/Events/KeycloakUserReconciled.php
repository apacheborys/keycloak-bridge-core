<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;

/**
 * The reconcile (EventsReconciler) found this user in Keycloak. It says what is, not what happened: update the
 * local copy from it, idempotently (keycloak-cluster ADR 0013).
 */
final readonly class KeycloakUserReconciled
{
    public function __construct(
        private string $realm,
        private KeycloakUser $user,
    ) {}

    public function getRealm(): string
    {
        return $this->realm;
    }

    public function getUser(): KeycloakUser
    {
        return $this->user;
    }
}
