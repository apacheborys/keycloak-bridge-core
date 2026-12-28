<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Config;

use Apacheborys\KeycloakBridgeCore\Config\UserEntityAttributeConfig;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\TypedValues;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\AttributeRequiredDto;
use Apacheborys\KeycloakPhpClient\ValueObject\AttributeRequirement;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class UserEntityAttributeConfigTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function values(): iterable
    {
        yield 'a string' => ['text', 'text'];
        yield 'an int' => ['number', '7'];
        yield 'a float' => ['ratio', '1.5'];
        yield 'a string-backed enum' => ['tier', 'gold'];
        yield 'an int-backed enum' => ['level', '2'];
        yield 'a Stringable' => ['stringable', 'from __toString'];
    }

    #[DataProvider('values')]
    public function testResolvesAValueToAString(string $property, string $expected): void
    {
        self::assertSame($expected, self::config($property)->resolveValue(new TypedValues()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyValues(): iterable
    {
        yield 'an empty string-backed enum' => ['blankTier'];
        yield 'an empty Stringable' => ['blankStringable'];
    }

    #[DataProvider('emptyValues')]
    public function testRefusesAValueThatIsEmpty(string $property): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(
            sprintf(
                'Configured attribute property "%s" on "%s" cannot resolve to an empty string.',
                $property,
                TypedValues::class,
            ),
        );
        self::config($property)->resolveValue(new TypedValues());
    }

    public function testRefusesAnEmptyString(): void
    {
        $user = new TypedValues();
        $user->text = '';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('cannot resolve to an empty string');
        self::config('text')->resolveValue($user);
    }

    public function testRefusesAValueThatIsNotStringable(): void
    {
        $user = new TypedValues();
        $user->value = new stdClass();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(
            sprintf(
                'Configured attribute property "value" on "%s" must resolve to a stringable scalar value.',
                TypedValues::class,
            ),
        );
        self::config('value')->resolveValue($user);
    }

    public function testRefusesAnObjectOfAnotherClass(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(
            sprintf('Expected local user instance of "%s", got "%s".', TypedValues::class, stdClass::class),
        );
        self::config('text')->resolveValue(new stdClass());
    }

    public function testTheIdIsReservedForKeycloakUsers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(
            sprintf('Configured attribute property "id" on "%s" is reserved for', TypedValues::class),
        );
        self::config('id');
    }

    public function testTheIdComesFromGetId(): void
    {
        $config = new UserEntityAttributeConfig(LocalUser::class, 'id');

        self::assertTrue($config->isLocalUserIdProperty());
        self::assertSame('58f5b67f-bcf4-4d12-86a3-a54f7704f326', $config->resolveValue(new LocalUser()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'an unknown class' => [
            ['className' => 'No\\Such\\Class'],
            'Configured user entity class "No\\Such\\Class" does not exist.',
        ];
        yield 'an empty property' => [['property' => ''], 'The "property" configuration value cannot be empty.'];
        yield 'a blank attribute name' => [
            ['attributeName' => ' '],
            'The "attributeName" configuration value cannot be blank.',
        ];
        yield 'a blank claim name' => [
            ['jwtClaimName' => ' '],
            'The "jwtClaimName" configuration value cannot be blank.',
        ];
        yield 'an unknown required key' => [['required' => ['groups' => []]], 'contain unsupported keys: groups'];
        yield 'required roles not a list' => [
            ['required' => ['roles' => 'user']],
            '"required.roles" for attribute "text"',
        ];
        yield 'a blank required scope' => [
            ['required' => ['scopes' => [' ']]],
            '"required.scopes" for attribute "text"',
        ];
        yield 'a required role not a string' => [
            ['required' => ['roles' => [1]]],
            'must contain only non-empty strings',
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testRefusesAnInvalidArgument(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);
        // @phpstan-ignore argument.type (invalid on purpose)
        new UserEntityAttributeConfig(...[...['className' => TypedValues::class, 'property' => 'text'], ...$arguments]);
    }

    public function testDescribesTheKeycloakAttribute(): void
    {
        $config = new UserEntityAttributeConfig(
            className: TypedValues::class,
            property: 'text',
            attributeName: 'legacy_user.id',
            jwtClaimName: 'legacy_id',
            createIfMissing: true,
            required: ['roles' => [' user '], 'scopes' => ['profile']],
        );

        self::assertSame('legacy_user.id', $config->getAttributeName());
        self::assertSame(['legacy_user.id', 'legacy_id'], $config->getJwtClaimSearchNames());
        self::assertTrue($config->shouldExposeInJwt());
        self::assertTrue($config->hasRequiredConfiguration());
        self::assertTrue($config->requiresBootstrapSync());
        $dto = $config->buildEnsureAttributeDto();
        self::assertSame('Legacy User Id', $dto->getDisplayName());
        self::assertTrue($dto->shouldCreateIfMissing());
        self::assertEquals(
            AttributeRequirement::required(new AttributeRequiredDto(['user'], ['profile'])),
            $config->getRequirement(),
        );
    }

    public function testAClaimWithTheAttributesNameIsSearchedOnce(): void
    {
        $config = new UserEntityAttributeConfig(TypedValues::class, 'text', 'same', 'same');

        self::assertSame(['same'], $config->getJwtClaimSearchNames());
    }

    public function testAPlainAttributeNeedsNoBootstrap(): void
    {
        $config = self::config('text');

        self::assertSame('text', $config->getAttributeName());
        self::assertFalse($config->shouldExposeInJwt());
        self::assertFalse($config->hasRequiredConfiguration());
        self::assertFalse($config->requiresBootstrapSync());
        self::assertNull($config->getRequirement());
        self::assertFalse($config->buildEnsureAttributeDto()->shouldCreateIfMissing());
        self::assertTrue($config->buildEnsureAttributeDto(forceCreateIfMissing: true)->shouldCreateIfMissing());
        self::assertEquals(
            AttributeRequirement::optional(),
            new UserEntityAttributeConfig(TypedValues::class, 'text', required: false)->getRequirement(),
        );
    }

    private static function config(string $property): UserEntityAttributeConfig
    {
        return new UserEntityAttributeConfig(className: TypedValues::class, property: $property);
    }
}
