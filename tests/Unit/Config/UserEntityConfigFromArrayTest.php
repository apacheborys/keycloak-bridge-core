<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Config;

use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * fromArray() applies the defaults of the Symfony bundle's `user_entities` Config tree (0.6.0), so a config built
 * from a Laravel or Yii3 array equals the one the bundle builds.
 */
final class UserEntityConfigFromArrayTest extends TestCase
{
    public function testOnlyTheRealmIsNeeded(): void
    {
        $config = UserEntityConfig::fromArray(LocalUser::class, ['realm' => 'demo']);

        self::assertEquals(new UserEntityConfig(realm: 'demo', className: LocalUser::class), $config);
        self::assertSame('demo', $config->getRealm());
        self::assertSame(LocalUser::class, $config->getClassName());
        self::assertFalse($config->isRoleCreationAllowed());
        self::assertSame('', $config->getRolePrefix());
        self::assertSame('', $config->getRoleSuffix());
        self::assertSame(LocalEntityMapper::class, $config->getMapper());
        self::assertSame('external-user-id', $config->getUserIdentifierAttributeConfig()->getAttributeName());
        self::assertSame(['external-user-id', 'external_user_id'], $config->getUserIdentifierJwtClaimNames());
        self::assertNull($config->getUserIdentifierAttributeConfig()->getRequirement());
    }

    /**
     * What the bundle's tree gives for an entry with only `property`: the other keys null or false.
     */
    public function testAnAttributeEntryNeedsOnlyItsProperty(): void
    {
        $short = UserEntityConfig::fromArray(LocalUser::class, [
            'realm' => 'demo',
            'attributes_map' => [['property' => 'id', 'required' => false], ['property' => 'email']],
        ]);
        $full = new UserEntityConfig(realm: 'demo', className: LocalUser::class, attributesMap: [
            [
                'property' => 'id',
                'attribute_name' => null,
                'jwt_claim_name' => null,
                'create_if_missing' => false,
                'required' => false,
            ],
            [
                'property' => 'email',
                'attribute_name' => null,
                'jwt_claim_name' => null,
                'create_if_missing' => false,
                'required' => null,
            ],
        ]);

        self::assertEquals($full, $short);
        self::assertSame(
            ['external-user-id' => '58f5b67f-bcf4-4d12-86a3-a54f7704f326', 'email' => 'local@example.test'],
            $short->resolveMappedAttributes(new LocalUser()),
        );
    }

    public function testTakesEveryKeyOfTheBundle(): void
    {
        $config = UserEntityConfig::fromArray(LocalUser::class, [
            'realm' => 'users',
            'attributes_map' => [[
                'property' => 'id',
                'attribute_name' => 'legacy-id',
                'jwt_claim_name' => 'legacy_id',
                'create_if_missing' => true,
                'required' => ['roles' => ['user']],
            ]],
            'role' => ['allow_creation' => true, 'prefix' => 'app.', 'suffix' => '.svc'],
            'mapper' => 'App\\Mapper',
        ]);

        self::assertTrue($config->isRoleCreationAllowed());
        self::assertSame(
            ['app.', '.svc', 'App\\Mapper'],
            [$config->getRolePrefix(), $config->getRoleSuffix(), $config->getMapper()],
        );
        $identifier = $config->getUserIdentifierAttributeConfig();
        self::assertSame('legacy-id', $identifier->getAttributeName());
        self::assertSame('legacy_id', $identifier->getJwtClaimName());
        self::assertTrue($identifier->shouldCreateIfMissing());
        self::assertNotNull($identifier->getRequirement());
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function invalidConfigs(): iterable
    {
        yield 'no realm' => [[], 'needs a "realm" string'];
        yield 'a blank realm' => [['realm' => ' '], 'realm for user entity'];
        yield 'a realm that is not a string' => [['realm' => 1], 'needs a "realm" string'];
        yield 'an unknown key' => [['realm' => 'demo', 'realms' => 'x'], 'has unknown keys: realms'];
        yield 'role not an array' => [['realm' => 'demo', 'role' => true], '"role" of'];
        yield 'an unknown role key' => [['realm' => 'demo', 'role' => ['create' => true]], 'has unknown keys: create'];
        yield 'allow_creation not a boolean' => [
            ['realm' => 'demo', 'role' => ['allow_creation' => 'yes']],
            'must be a boolean',
        ];
        yield 'a prefix not a string' => [['realm' => 'demo', 'role' => ['prefix' => 1]], 'must be a boolean'];
        yield 'a suffix not a string' => [['realm' => 'demo', 'role' => ['suffix' => 1]], 'must be a boolean'];
        yield 'a mapper not a string' => [['realm' => 'demo', 'mapper' => 1], 'must be a boolean'];
        yield 'a blank mapper' => [['realm' => 'demo', 'mapper' => ' '], '"mapper" of'];
        yield 'attributes_map not a list' => [['realm' => 'demo', 'attributes_map' => ['a' => []]], 'must be a list'];
        yield 'attributes_map a string' => [['realm' => 'demo', 'attributes_map' => 'id'], 'must be a list'];
        yield 'an entry not an array' => [['realm' => 'demo', 'attributes_map' => ['id']], 'must be an array'];
        yield 'an entry without property' => [
            ['realm' => 'demo', 'attributes_map' => [[]]],
            'needs a "property" string',
        ];
        yield 'an unknown entry key' => [
            ['realm' => 'demo', 'attributes_map' => [['property' => 'id', 'name' => 'x']]],
            'unknown keys: name',
        ];
        yield 'attribute_name not a string' => [
            ['realm' => 'demo', 'attributes_map' => [['property' => 'id', 'attribute_name' => 1]]],
            'needs a "property" string',
        ];
        yield 'jwt_claim_name not a string' => [
            ['realm' => 'demo', 'attributes_map' => [['property' => 'id', 'jwt_claim_name' => 1]]],
            'needs a "property" string',
        ];
        yield 'create_if_missing not a boolean' => [
            ['realm' => 'demo', 'attributes_map' => [['property' => 'id', 'create_if_missing' => 1]]],
            'needs a "property" string',
        ];
        yield 'required a string' => [
            ['realm' => 'demo', 'attributes_map' => [['property' => 'id', 'required' => 'yes']]],
            'needs a "property" string',
        ];
        yield 'an empty property' => [['realm' => 'demo', 'attributes_map' => [['property' => '']]], 'cannot be empty'];
    }

    /**
     * @param array<array-key, mixed> $config
     */
    #[DataProvider('invalidConfigs')]
    public function testRefuses(array $config, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);
        UserEntityConfig::fromArray(LocalUser::class, $config);
    }

    public function testNamesTheClassInItsErrors(): void
    {
        $this->expectExceptionMessageIsOrContains(LocalUser::class);
        UserEntityConfig::fromArray(LocalUser::class, ['realm' => 'demo', 'x' => 1]);
    }
}
