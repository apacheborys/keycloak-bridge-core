<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Config;

use InvalidArgumentException;

/**
 * How a configured attribute's value is read from a local user. ReflectionPropertyReader reads declared properties
 * (Doctrine entities, plain objects); adapters supply readers for models whose attributes are not declared, such as
 * Eloquent's.
 */
interface PropertyReaderInterface
{
    /**
     * Called once, when the configuration is built.
     *
     * @param class-string $className
     *
     * @throws InvalidArgumentException when the property can never be read on that class
     */
    public function assertReadable(string $className, string $property): void;

    /**
     * @throws InvalidArgumentException when the property cannot be read on this object
     */
    public function read(object $localUser, string $property): mixed;
}
