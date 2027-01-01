<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * What sending one password forward did.
 */
enum ForwardOutcome: string
{
    /** Keycloak has the password. */
    case Sent = 'sent';
    /** Keycloak has no such user any more: nothing to send. */
    case Gone = 'gone';
    /** Keycloak refused the password (its password policy, say): sending it again would not help. */
    case Rejected = 'rejected';
    /** 429, 5xx or a lost connection: to try again later. */
    case Failed = 'failed';
}
