<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit;

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfigFactory;
use Apacheborys\KeycloakBridgeCore\Jwt\FailureReason;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\AttributeBagReader;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\AttributeBagUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakBridgeCore\Tests\Unit\Bootstrap\Stub\CapturingUserIdentifierAttributeService;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\AttributeValueDto;
use Apacheborys\KeycloakPhpClient\DTO\RoleDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/**
 * Branches the Symfony bundle reached only through its Config tree or container (0.6.0).
 */
final class EdgeCasesTest extends TestCase
{
    public function testTheFactoryPassesEverySettingAndTheReader(): void
    {
        $reader = new AttributeBagReader();
        $config = new UserEntityConfigFactory()->create(
            realm: 'demo',
            className: AttributeBagUser::class,
            roleAllowCreation: true,
            rolePrefix: 'p.',
            roleSuffix: '.s',
            mapper: 'App\\Mapper',
            attributesMap: [['property' => 'nickname']],
            propertyReader: $reader,
        );

        self::assertSame(['demo', true, 'p.', '.s', 'App\\Mapper'], [
            $config->getRealm(),
            $config->isRoleCreationAllowed(),
            $config->getRolePrefix(),
            $config->getRoleSuffix(),
            $config->getMapper(),
        ]);
        self::assertSame([AttributeBagUser::class . '::nickname'], $reader->asserted);
    }

    public function testRefusesAnUnknownClassAndADuplicatedAttributeName(): void
    {
        try {
            new UserEntityConfig(realm: 'demo', className: 'No\\Such\\User');
            self::fail('expected an unknown class');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Configured user entity class "No\\Such\\User" does not exist.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Configured Keycloak attribute name "same" is duplicated');
        new UserEntityConfig(realm: 'demo', className: LocalUser::class, attributesMap: [
            ['property' => 'email', 'attribute_name' => 'same'],
            ['property' => 'username', 'attribute_name' => 'same'],
        ]);
    }

    public function testThePrefixerHandlesEveryAttributeValueAndRoleList(): void
    {
        $prefixer = new CallsignValuePrefixer('app');
        $uuid = '7a0c3b8e-0d5e-4f4a-9d61-3f0b1c2d4e5f';

        self::assertSame(
            ['app.a', 'app.b'],
            $prefixer->prefixAttribute(new AttributeValueDto('x', ['a', 'b']))->getAttributeValue(),
        );
        self::assertSame(
            'app.' . $uuid,
            $prefixer->prefixAttribute(new AttributeValueDto('x', Uuid::fromString($uuid)))->getAttributeValue(),
        );
        self::assertSame('app.7', $prefixer->prefixAttribute(new AttributeValueDto('x', 7))->getAttributeValue());
        self::assertNull($prefixer->prefixRoles(null));
        self::assertSame(
            ['ROLE_USER', 'other.ROLE'],
            array_map(
                static fn(RoleDto $r): string => $r->getName(),
                $prefixer->stripRoles([new RoleDto('app.ROLE_USER'), new RoleDto('other.ROLE')]),
            ),
        );
    }

    public function testTheBootstrapSkipsAttributesThatNeedNothing(): void
    {
        $spy = new CapturingUserIdentifierAttributeService();
        $bootstrapper = new KeycloakBootstrapper($spy, [
            new UserEntityConfig(realm: 'demo', className: LocalUser::class, attributesMap: [
                ['property' => 'id', 'jwt_claim_name' => null],
                ['property' => 'email'],
            ]),
        ]);

        $bootstrapper->ensureConfiguredAttributes(LocalUser::class);

        self::assertSame(
            ['external-user-id'],
            array_map(static fn(array $call): string => $call['dto']->getAttributeName(), $spy->calls),
        );
    }

    public function testAKeycloakFailureWithoutALoggerIsStillMapped(): void
    {
        $authenticator = new JwtRequestAuthenticator(
            jwtAcceptanceService: new readonly class implements KeycloakJwtAcceptanceServiceInterface {
                public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool
                {
                    throw new KeycloakServerException(new KeycloakErrorContext('GET', 'https://example.test', 500));
                }
            },
            allowedIssuers: ['https://example.test/realms/r'],
            allowedAudiences: ['api'],
            userEntityConfigs: [],
            callsignValuePrefixer: new CallsignValuePrefixer('app'),
        );
        $payload = rtrim(strtr(base64_encode(json_encode([
            'exp' => time() + 60, 'iat' => time(), 'jti' => 'j', 'iss' => 'https://example.test/realms/r',
            'aud' => ['api'], 'sub' => '8fb97efd-f1f8-4728-a8e7-84037d2bc688', 'typ' => 'Bearer', 'azp' => 'c',
            'acr' => 1, 'realm_access' => ['roles' => []], 'resource_access' => [], 'scope' => 'openid',
            'email_verified' => true, 'preferred_username' => 'u', 'clientHost' => 'h', 'clientAddress' => 'a',
            'client_id' => 'c',
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        try {
            $authenticator->authenticate(
                'Bearer eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCIsImtpZCI6ImsifQ.' . $payload . '.sig',
            );
            self::fail('expected a failure');
        } catch (JwtAuthenticationFailure $failure) {
            self::assertSame(FailureReason::KeycloakUnavailable, $failure->getReason());
        }
    }
}
