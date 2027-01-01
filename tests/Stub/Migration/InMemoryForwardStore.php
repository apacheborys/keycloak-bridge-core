<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\PasswordForward;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwardStoreInterface;
use Override;

final class InMemoryForwardStore implements PasswordForwardStoreInterface
{
    /** @var array<string, PasswordForward> */
    public array $forwards = [];

    /** @var list<int> */
    public array $limits = [];

    #[Override]
    public function add(PasswordForward $forward): void
    {
        $this->forwards = array_filter(
            $this->forwards,
            static fn(PasswordForward $f): bool => $f->keycloakId !== $forward->keycloakId,
        );
        $this->forwards[$forward->id] = $forward;
    }

    /** A queue-like store that keeps every forward, for the in-batch guard. */
    public function push(PasswordForward $forward): void
    {
        $this->forwards[$forward->id] = $forward;
    }

    #[Override]
    public function due(int $limit): iterable
    {
        $this->limits[] = $limit;

        return array_slice(array_values($this->forwards), 0, $limit);
    }

    #[Override]
    public function remove(string $id): void
    {
        unset($this->forwards[$id]);
    }

    #[Override]
    public function attemptFailed(string $id, int $attempts): void
    {
        $f = $this->forwards[$id];
        $this->forwards[$id] = new PasswordForward(
            $f->id,
            $f->realm,
            $f->keycloakId,
            $f->plainPassword,
            $f->createdAt,
            $attempts,
        );
    }
}
