<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\LocalPasswordHashesInterface;
use Override;

final class InMemoryLocalPasswordHashes implements LocalPasswordHashesInterface
{
    /** @var list<string> */
    public array $asked = [];

    /** @var list<string> */
    public array $forgotten = [];

    /**
     * @param list<string> $known the Keycloak ids of the app's users
     */
    public function __construct(private readonly array $known = []) {}

    #[Override]
    public function forget(string $keycloakId): bool
    {
        $this->asked[] = $keycloakId;
        if (!in_array($keycloakId, $this->known, true)) {
            return false;
        }

        $this->forgotten[] = $keycloakId;

        return true;
    }
}
