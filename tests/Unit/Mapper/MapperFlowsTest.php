<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Mapper;

use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Mapper\CallsignedLocalUserMapper;
use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\AttributeBagUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\CustomMappedUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Mapper\CustomMappedUserMapper;
use Apacheborys\KeycloakPhpClient\DTO\RoleDto;
use LogicException;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/**
 * The mapper flows that the Symfony bundle covered through its container tests (0.6.0).
 */
final class MapperFlowsTest extends TestCase
{
    private const string KEYCLOAK_ID = '5d9f44d8-a86e-4028-a237-8fe2e5ecdb44';

    private const string CUSTOM_KEYCLOAK_ID = 'f97d59cc-eb9d-4370-91b1-8f7bfbb86c20';

    private const string ROLE_ID = '7a0c3b8e-0d5e-4f4a-9d61-3f0b1c2d4e5f';

    public function testTheRealmAndTheLoginComeFromTheConfig(): void
    {
        $mapper = self::mapper();
        $login = $mapper->prepareLocalUserForKeycloakLoginUser(new LocalUser(), 'the password');

        self::assertSame('users-realm', $mapper->getRealm(new LocalUser()));
        self::assertSame('users-realm', $login->getRealm());
        self::assertSame(
            [
                'grant_type' => 'password',
                'client_id' => 'bridge-client',
                'client_secret' => 'bridge-secret',
                'username' => 'local-username',
                'password' => 'the password',
            ],
            array_intersect_key(
                $login->toFormParams(),
                array_flip(['grant_type', 'client_id', 'client_secret', 'username', 'password']),
            ),
        );
    }

    public function testSupportsOnlyUsersItIsConfiguredFor(): void
    {
        $mapper = new LocalEntityMapper(
            userEntityConfigs: [
                new UserEntityConfig(realm: 'users-realm', className: LocalUser::class),
                new UserEntityConfig(realm: 'users-realm', className: CustomMappedUser::class, mapper: 'App\\Other'),
            ],
            clientId: 'bridge-client',
            clientSecret: 'bridge-secret',
            callsignValuePrefixer: new CallsignValuePrefixer('bridge'),
        );

        self::assertTrue($mapper->support(new LocalUser()));
        self::assertFalse($mapper->support(new CustomMappedUser()), 'configured for another mapper');
        self::assertFalse(self::mapper()->support(new CustomMappedUser()), 'not configured');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('is configured to use mapper "App\\Other"');
        $mapper->getRealm(new CustomMappedUser());
    }

    public function testRefusesAUserWithoutConfig(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('No user entity configuration for ' . CustomMappedUser::class);
        self::mapper()->getRealm(new CustomMappedUser());
    }

    public function testASubclassUsesItsParentsConfig(): void
    {
        $mapper = new LocalEntityMapper(
            userEntityConfigs: [new UserEntityConfig(realm: 'parents', className: AttributeBagUser::class)],
            clientId: 'bridge-client',
            clientSecret: 'bridge-secret',
            callsignValuePrefixer: new CallsignValuePrefixer('bridge'),
        );

        $child = new readonly class (['id' => 1]) extends AttributeBagUser {};

        self::assertSame('parents', $mapper->getRealm($child));
        self::assertTrue($mapper->support($child));
    }

    public function testRolesAreSentOnlyWhenTheyChanged(): void
    {
        $mapper = self::mapper(roleAllowCreation: true);
        $available = [new RoleDto(name: 'bridge.app.ROLE_USER', id: Uuid::fromString(self::ROLE_ID))];

        $same = $mapper->prepareLocalUserRolesForKeycloakUserUpdate(
            new LocalUser(roles: ['ROLE_USER', ' ']),
            new LocalUser(roles: [' ROLE_USER ', 'ROLE_USER']),
            $available,
        );
        $changed = $mapper->prepareLocalUserRolesForKeycloakUserUpdate(
            new LocalUser(roles: ['ROLE_USER']),
            new LocalUser(roles: ['ROLE_USER', 'ROLE_ADMIN']),
            $available,
        );

        self::assertSame('users-realm', $same->getRealm());
        self::assertNull($same->getRoles());
        self::assertSame(
            [['bridge.app.ROLE_USER', self::ROLE_ID], ['bridge.app.ROLE_ADMIN', null]],
            array_map(
                static fn(RoleDto $r): array => [$r->getName(), $r->getId()?->toString()],
                $changed->getRoles() ?? [],
            ),
        );
    }

    public function testAnUpdateFallsBackToTheOldKeycloakId(): void
    {
        $dto = self::mapper()->prepareLocalUserDiffForKeycloakUserUpdate(
            new LocalUser(),
            new LocalUser(keycloakId: null),
        );

        self::assertSame(self::KEYCLOAK_ID, $dto->getUserId()?->toString());
        self::assertSame('58f5b67f-bcf4-4d12-86a3-a54f7704f326', $dto->getLocalUserId());
        self::assertNull(self::mapper()->prepareLocalUserDiffForKeycloakUserUpdate(
            new LocalUser(keycloakId: null),
            new LocalUser(keycloakId: null),
        )->getUserId());
    }

    /**
     * The bundle wraps only custom mappers in CallsignedLocalUserMapper: LocalEntityMapper applies the callsign
     * itself.
     */
    public function testTheCallsignedMapperPassesThroughAndPrefixes(): void
    {
        $mapper = new CallsignedLocalUserMapper(new CustomMappedUserMapper(), new CallsignValuePrefixer('bridge'));
        $old = new CustomMappedUser();
        $new = new CustomMappedUser(email: 'new@example.test', roles: ['ROLE_CUSTOM', 'ROLE_ADMIN']);

        self::assertSame('custom-realm', $mapper->getRealm($old));
        self::assertTrue($mapper->support($old));
        self::assertSame('custom-realm', $mapper->prepareLocalUserForKeycloakLoginUser($old, 'pw')->getRealm());
        self::assertSame(
            self::CUSTOM_KEYCLOAK_ID,
            $mapper->prepareLocalUserForKeycloakUserDeletion($old)->getUserId()?->toString(),
        );

        $update = $mapper->prepareLocalUserDiffForKeycloakUserUpdate($old, $new);
        self::assertSame('custom-realm', $update->getRealm());
        self::assertSame(self::CUSTOM_KEYCLOAK_ID, $update->getUserId()?->toString());
        self::assertSame('new@example.test', $update->getProfile()->getEmail());
        foreach ($update->getProfile()->getAttributes() ?? [] as $values) {
            foreach ($values as $value) {
                self::assertStringStartsWith('bridge.', $value);
            }
        }

        // The inner mapper sees the roles without the callsign; the result gets it back, once.
        $roles = $mapper->prepareLocalUserRolesForKeycloakUserUpdate(
            $old,
            $new,
            [new RoleDto(name: 'bridge.ROLE_CUSTOM', id: Uuid::fromString(self::ROLE_ID))],
        );
        self::assertSame('custom-realm', $roles->getRealm());
        self::assertContains(
            ['bridge.ROLE_CUSTOM', self::ROLE_ID],
            array_map(
                static fn(RoleDto $r): array => [$r->getName(), $r->getId()?->toString()],
                $roles->getRoles() ?? [],
            ),
        );
    }

    private static function mapper(bool $roleAllowCreation = false): LocalEntityMapper
    {
        return new LocalEntityMapper(
            userEntityConfigs: [
                new UserEntityConfig(
                    realm: 'users-realm',
                    className: LocalUser::class,
                    roleAllowCreation: $roleAllowCreation,
                    rolePrefix: 'app.',
                ),
            ],
            clientId: 'bridge-client',
            clientSecret: 'bridge-secret',
            callsignValuePrefixer: new CallsignValuePrefixer('bridge'),
        );
    }
}
