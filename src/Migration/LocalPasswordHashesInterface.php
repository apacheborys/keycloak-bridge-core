<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * The app's local password hashes, as a bridge empties them (keycloak-cluster ADR 0020).
 */
interface LocalPasswordHashesInterface
{
    /**
     * Empties the local hash of the user with that Keycloak id, so that the app's next login goes through Keycloak.
     *
     * @return bool false when no local user has that id
     */
    public function forget(string $keycloakId): bool;
}
