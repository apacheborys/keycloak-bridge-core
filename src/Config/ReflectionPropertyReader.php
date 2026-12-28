<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Config;

use InvalidArgumentException;
use Override;
use ReflectionClass;
use ReflectionProperty;

/**
 * Reads declared properties, inherited private ones included, whatever their visibility. Static properties are
 * refused.
 */
final readonly class ReflectionPropertyReader implements PropertyReaderInterface
{
    #[Override]
    public function assertReadable(string $className, string $property): void
    {
        if ($this->resolve(className: $className, property: $property)->isStatic()) {
            throw new InvalidArgumentException(
                sprintf('Configured attribute property "%s" on "%s" cannot be static.', $property, $className),
            );
        }
    }

    #[Override]
    public function read(object $localUser, string $property): mixed
    {
        return $this->resolve(className: $localUser::class, property: $property)->getValue($localUser);
    }

    /**
     * @param class-string $className
     */
    private function resolve(string $className, string $property): ReflectionProperty
    {
        $reflection = new ReflectionClass($className);
        do {
            if ($reflection->hasProperty($property)) {
                return $reflection->getProperty($property);
            }

            $reflection = $reflection->getParentClass();
        } while ($reflection instanceof ReflectionClass);

        throw new InvalidArgumentException(
            sprintf('Configured attribute property "%s" was not found on "%s".', $property, $className),
        );
    }
}
