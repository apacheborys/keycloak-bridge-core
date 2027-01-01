<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * @internal why the legacy report has no algorithm for a user
 */
enum LegacyUserState: string
{
    /** No password credential: a user created to set a password, who has not done it yet. */
    case WithoutPassword = 'withoutPassword';
    /** Keycloak has no user with that id. */
    case Missing = 'missing';
    /** Still failing after the retries. */
    case Failed = 'failed';
}
