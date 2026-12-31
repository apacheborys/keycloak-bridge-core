<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Migration;

use Apacheborys\KeycloakBridgeCore\Config\ReflectionPropertyReader;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOutcome;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationPreflight;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationReport;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationResult;
use Apacheborys\KeycloakBridgeCore\Migration\PreflightCheck;
use Apacheborys\KeycloakBridgeCore\Migration\PreflightStatus;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/** TDD-010 §4.6: nothing is written before these pass. */
final class MigrationPreflightTest extends TestCase
{
    private ?Throwable $usersError = null;
    private ?Throwable $profileError = null;

    /** @var list<string> */
    private array $declared = ['external_user_id'];

    /** @var list<SearchUsersDto> */
    private array $searches = [];

    public function testAllChecksPass(): void
    {
        $checks = $this->preflight()->run(static fn(): MigrationReport => self::report(MigrationOutcome::WouldCreate));

        self::assertSame(
            [
                '[ok] keycloak: realm users answers and its users can be read; creating them needs manage-users',
                '[ok] local-id-attribute: external_user_id is declared',
                '[ok] dry-run: first batch: would-create 1',
            ],
            array_map(static fn(PreflightCheck $c): string => $c->line(), $checks),
        );
        self::assertTrue(MigrationPreflight::passed($checks));
        self::assertSame(['first' => 0, 'max' => 1, 'exact' => 'false'], $this->searches[0]->getQueryParameters());
        self::assertSame('users', $this->searches[0]->getRealm());
    }

    public function testWithoutADryRunTwoChecks(): void
    {
        self::assertCount(2, $this->preflight()->run());
    }

    public function testAClientWithoutTheRolesStopsThePreflight(): void
    {
        $this->usersError = new KeycloakAuthorizationException(self::context(403));

        $checks = $this->preflight()->run(static fn(): never => throw new RuntimeException('not called'));

        self::assertCount(1, $checks);
        self::assertSame(
            '[failed] keycloak: the client may not read the users of realm users: give it view-users and manage-users',
            $checks[0]->line(),
        );
        self::assertFalse(MigrationPreflight::passed($checks));
    }

    public function testKeycloakDownStopsThePreflight(): void
    {
        $this->usersError = new KeycloakServerException(self::context(502));

        $checks = $this->preflight()->run();

        self::assertCount(1, $checks);
        self::assertStringStartsWith('[failed] keycloak: ' . KeycloakServerException::class . ': ', $checks[0]->line());
    }

    public function testAMissingLocalIdAttributeFails(): void
    {
        $this->declared = [];

        $checks = $this->preflight()->run();

        self::assertSame(
            '[failed] local-id-attribute: external_user_id is not in the user profile of realm users:'
            . ' run keycloak:bootstrap first',
            $checks[1]->line(),
        );
        self::assertFalse(MigrationPreflight::passed($checks));
    }

    public function testAnUnreadableProfileFails(): void
    {
        $this->profileError = new RuntimeException('profile down');

        self::assertSame(
            '[failed] local-id-attribute: RuntimeException: profile down',
            $this->preflight()->run()[1]->line(),
        );
    }

    public function testADryRunWithAConflictFails(): void
    {
        $checks = $this->preflight()->run(static fn(): MigrationReport => self::report(MigrationOutcome::Conflict));

        self::assertSame('[failed] dry-run: first batch: conflict 1', $checks[2]->line());
        self::assertFalse(MigrationPreflight::passed($checks));
    }

    public function testADryRunThatThrowsFails(): void
    {
        $checks = $this->preflight()->run(static fn(): never => throw new RuntimeException('no database'));

        self::assertSame('[failed] dry-run: RuntimeException: no database', $checks[2]->line());
    }

    public function testADryRunSkippedByTheLockIsAWarning(): void
    {
        $checks = $this->preflight()->run(static fn(): ?MigrationReport => null);

        self::assertSame(PreflightStatus::Warning, $checks[2]->status);
        self::assertSame('[warning] dry-run: skipped: a migration of the class is running', $checks[2]->line());
        self::assertTrue(MigrationPreflight::passed($checks));
    }

    private static function context(int $status): KeycloakErrorContext
    {
        return new KeycloakErrorContext('GET', 'http://keycloak.test/users', $status);
    }

    private static function report(MigrationOutcome $outcome): MigrationReport
    {
        $report = new MigrationReport();
        $report->add(new MigrationResult('a', $outcome));

        return $report;
    }

    private function preflight(): MigrationPreflight
    {
        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('getUsers')->willReturnCallback(function (SearchUsersDto $dto): array {
            $this->searches[] = $dto;
            if ($this->usersError !== null) {
                throw $this->usersError;
            }

            return [];
        });
        $keycloak->method('getUserProfile')->willReturnCallback(function (): UserProfileDto {
            if ($this->profileError !== null) {
                throw $this->profileError;
            }

            return UserProfileDto::fromArray([
                'attributes' => array_map(static fn(string $name): array => ['name' => $name], $this->declared),
            ]);
        });

        return new MigrationPreflight($keycloak, UserEntityConfig::fromArray(LocalUser::class, [
            'realm' => 'users',
            'attributes_map' => [[
                'property' => 'id',
                'attribute_name' => 'external_user_id',
                'jwt_claim_name' => 'external_user_id',
                'create_if_missing' => true,
            ]],
        ], new ReflectionPropertyReader()));
    }
}
