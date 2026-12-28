<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Config;

use Apacheborys\KeycloakBridgeCore\Config\ReflectionPropertyReader;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\AttributeBagReader;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\AttributeBagUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\ReaderParent;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class PropertyReaderTest extends TestCase
{
    public function testTheReflectionReaderReadsAPrivateDeclaredProperty(): void
    {
        $reader = new ReflectionPropertyReader();
        $reader->assertReadable(LocalUser::class, 'email');

        self::assertSame('local@example.test', $reader->read(new LocalUser(), 'email'));
    }

    public function testTheReflectionReaderReadsAPropertyDeclaredOnAParent(): void
    {
        $child = new class extends ReaderParent {};

        new ReflectionPropertyReader()->assertReadable($child::class, 'secretOfTheParent');
        self::assertSame('from the parent', new ReflectionPropertyReader()->read($child, 'secretOfTheParent'));
    }

    public function testTheReflectionReaderRefusesAnUndeclaredProperty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(
            sprintf('Configured attribute property "nope" was not found on "%s".', LocalUser::class),
        );
        new ReflectionPropertyReader()->assertReadable(LocalUser::class, 'nope');
    }

    public function testTheReflectionReaderRefusesAStaticProperty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(
            sprintf('Configured attribute property "shared" on "%s" cannot be static.', ReaderParent::class),
        );
        new ReflectionPropertyReader()->assertReadable(ReaderParent::class, 'shared');
    }

    /**
     * The spike (keycloak-cluster TASK-069) failed here: an Eloquent attribute is not a declared property.
     */
    public function testAnotherReaderMapsAttributesThatAreNotDeclaredProperties(): void
    {
        $reader = new AttributeBagReader();
        $config = UserEntityConfig::fromArray(AttributeBagUser::class, [
            'realm' => 'demo',
            'attributes_map' => [
                ['property' => 'id', 'required' => false],
                ['property' => 'email', 'attribute_name' => 'laravel-email'],
            ],
        ], $reader);

        self::assertSame([AttributeBagUser::class . '::email'], $reader->asserted, 'the reserved id is never asked');
        self::assertSame(
            ['external-user-id' => '42', 'laravel-email' => 'bag@example.test'],
            $config->resolveMappedAttributes(new AttributeBagUser(['id' => 42, 'email' => 'bag@example.test'])),
        );
    }

    public function testAMissingAttributeFailsAtTheFirstRead(): void
    {
        $config = UserEntityConfig::fromArray(
            AttributeBagUser::class,
            ['realm' => 'demo', 'attributes_map' => [['property' => 'nickname']]],
            new AttributeBagReader(),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Configured attribute property "nickname" was not found');
        $config->resolveMappedAttributes(new AttributeBagUser(['id' => 1]));
    }

    public function testAnAttributeThatIsNotStringableFails(): void
    {
        $config = UserEntityConfig::fromArray(
            AttributeBagUser::class,
            ['realm' => 'demo', 'attributes_map' => [['property' => 'tags']]],
            new AttributeBagReader(),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('must resolve to a stringable scalar value');
        $config->resolveMappedAttributes(new AttributeBagUser(['id' => 1, 'tags' => ['a']]));
    }
}
