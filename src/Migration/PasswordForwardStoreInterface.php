<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * Where a bridge keeps the password forwards until they are sent (keycloak-cluster TDD-010 §4.4): a table, or a
 * queue. A queue store sends from its own consumer with PasswordForwarder::send(), and needs only add().
 */
interface PasswordForwardStoreInterface
{
    /** Keeps the forward, encrypted. */
    public function add(PasswordForward $forward): void;

    /**
     * The oldest forwards first.
     *
     * @return iterable<PasswordForward> at most $limit
     */
    public function due(int $limit): iterable;

    /** Deletes the forward, and so its password. */
    public function remove(string $id): void;

    /** Records one more failed attempt. */
    public function attemptFailed(string $id, int $attempts): void;
}
