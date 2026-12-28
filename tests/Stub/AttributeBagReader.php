<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub;

use Apacheborys\KeycloakBridgeCore\Config\PropertyReaderInterface;
use InvalidArgumentException;
use Override;

/**
 * What an Eloquent reader does: any name is accepted at configuration, and checked at the first read.
 */
final class AttributeBagReader implements PropertyReaderInterface
{
    /** @var list<string> */
    public array $asserted = [];

    #[Override]
    public function assertReadable(string $className, string $property): void
    {
        $this->asserted[] = $className . '::' . $property;
    }

    #[Override]
    public function read(object $localUser, string $property): mixed
    {
        if (!$localUser instanceof AttributeBagUser || !$localUser->hasAttribute($property)) {
            throw new InvalidArgumentException(
                sprintf('Configured attribute property "%s" was not found on "%s".', $property, $localUser::class),
            );
        }

        return $localUser->getAttribute($property);
    }
}
