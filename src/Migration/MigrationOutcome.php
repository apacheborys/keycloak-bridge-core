<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * What the migration did with one user (keycloak-cluster TDD-010 §4.1). Only a conflict or a failure makes the run
 * end with an error.
 */
enum MigrationOutcome: string
{
    /** Created with its hash. */
    case Created = 'created';
    /** Created without a credential, with UPDATE_PASSWORD: the user sets a password at the first login (§4.3). */
    case CreatedPasswordToSet = 'created-password-to-set';
    /** Found by its local id in Keycloak (a write-back lost by an earlier run): the id is written back. */
    case Linked = 'linked';
    /** Already has a Keycloak id that Keycloak knows (--verify). */
    case Skipped = 'skipped';
    /** Two Keycloak users hold its local id, Keycloak refused it (409), or its Keycloak id is unknown to Keycloak. */
    case Conflict = 'conflict';
    /** No exportable hash, and the run was asked to refuse such users (--refuse-without-hash). */
    case Refused = 'refused';
    /** Still failing after the retries; the user stays pending. */
    case Failed = 'failed';
    /** The app changed the password during the export: the created user was deleted, the user stays pending. */
    case Retried = 'retried';
    /** Dry run: would be created. */
    case WouldCreate = 'would-create';
    /** Dry run: would be linked. */
    case WouldLink = 'would-link';

    public function isProblem(): bool
    {
        return $this === self::Conflict || $this === self::Failed;
    }
}
