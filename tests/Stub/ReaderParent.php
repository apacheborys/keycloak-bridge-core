<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub;

/**
 * Properties ReflectionPropertyReader must find on a parent, or refuse.
 */
class ReaderParent
{
    public static string $shared = 'static';

    private string $secretOfTheParent = 'from the parent';

    public function secret(): string
    {
        return $this->secretOfTheParent;
    }
}
