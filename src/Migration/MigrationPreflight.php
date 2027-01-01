<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\GetUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Closure;
use Throwable;

/**
 * Checks before a migration writes anything (keycloak-cluster TDD-010 §4.6): Keycloak answers and lets the client read
 * users, the realm declares the local id attribute, and a dry run of the first batch is clean.
 */
final readonly class MigrationPreflight
{
    public function __construct(
        private KeycloakHttpClientInterface $keycloak,
        private UserEntityConfig $entity,
    ) {}

    /**
     * @param ?Closure(): ?MigrationReport $dryRun the dry run of the first batch; null when another run holds the lock
     *
     * @return list<PreflightCheck>
     */
    public function run(?Closure $dryRun = null): array
    {
        $realm = $this->entity->getRealm();
        $checks = [$this->usersReadable($realm)];
        if ($checks[0]->status === PreflightStatus::Failed) {
            return $checks;
        }

        $checks[] = $this->localIdAttribute($realm);
        if ($dryRun !== null) {
            $checks[] = self::dryRun($dryRun);
        }

        return $checks;
    }

    /**
     * @param list<PreflightCheck> $checks
     */
    public static function passed(array $checks): bool
    {
        return array_all($checks, fn(PreflightCheck $check): bool => $check->status !== PreflightStatus::Failed);
    }

    private function usersReadable(string $realm): PreflightCheck
    {
        try {
            $this->keycloak->getUsers(new SearchUsersDto(realm: $realm, max: 1));
        } catch (KeycloakAuthorizationException) {
            return new PreflightCheck(
                'keycloak',
                PreflightStatus::Failed,
                sprintf('the client may not read the users of realm %s: give it view-users and manage-users', $realm),
            );
        } catch (Throwable $e) {
            return new PreflightCheck('keycloak', PreflightStatus::Failed, self::describe($e));
        }

        return new PreflightCheck(
            'keycloak',
            PreflightStatus::Ok,
            sprintf('realm %s answers and its users can be read; creating them needs manage-users', $realm),
        );
    }

    private function localIdAttribute(string $realm): PreflightCheck
    {
        $name = $this->entity->getUserIdentifierAttributeConfig()->getAttributeName();
        try {
            $declared = $this->keycloak->getUserProfile(new GetUserProfileDto($realm))->hasAttribute($name);
        } catch (Throwable $e) {
            return new PreflightCheck('local-id-attribute', PreflightStatus::Failed, self::describe($e));
        }

        return $declared
            ? new PreflightCheck('local-id-attribute', PreflightStatus::Ok, sprintf('%s is declared', $name))
            : new PreflightCheck(
                'local-id-attribute',
                PreflightStatus::Failed,
                sprintf('%s is not in the user profile of realm %s: run keycloak:bootstrap first', $name, $realm),
            );
    }

    /**
     * @param Closure(): ?MigrationReport $dryRun
     */
    private static function dryRun(Closure $dryRun): PreflightCheck
    {
        try {
            $report = $dryRun();
        } catch (Throwable $e) {
            return new PreflightCheck('dry-run', PreflightStatus::Failed, self::describe($e));
        }

        if ($report === null) {
            return new PreflightCheck(
                'dry-run',
                PreflightStatus::Warning,
                'skipped: a migration of the class is running',
            );
        }

        return new PreflightCheck(
            'dry-run',
            $report->isClean() ? PreflightStatus::Ok : PreflightStatus::Failed,
            'first batch: ' . $report->summary(),
        );
    }

    private static function describe(Throwable $e): string
    {
        return $e::class . ': ' . $e->getMessage();
    }
}
