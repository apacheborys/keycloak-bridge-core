<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\MigrationCandidate;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Override;
use RuntimeException;

/**
 * The app's users for the migration tests: key => Keycloak id, password, reason.
 */
final class InMemoryMigrationSource implements MigrationUserSourceInterface
{
    /** @var array<string, array{keycloakId: ?string, password: ?PasswordDto, reason: ?string}> */
    public array $users = [];

    /** @var array<string, int> key => how many write-backs throw before one works */
    public array $markFailures = [];

    /** @var array<string, string> key => the message of its write-back errors */
    public array $failureMessages = [];

    /** @var array<string, true> keys whose password the app changes during the export */
    public array $changedDuringExport = [];

    /** @var list<array{string, ?string, int}> method, after key, batch */
    public array $reads = [];

    /** @var list<array{string, string}> key, Keycloak id */
    public array $marked = [];

    public function add(
        string $key,
        ?PasswordDto $password = null,
        ?string $keycloakId = null,
        ?string $reason = null,
    ): void {
        $this->users[$key] = [
            'keycloakId' => $keycloakId,
            'password' => $password ?? ($reason === null ? new PasswordDto(plainPassword: 'Secret-' . $key) : null),
            'reason' => $reason,
        ];
        ksort($this->users, SORT_STRING);
    }

    public static function user(string $key, ?string $keycloakId = null): LocalUser
    {
        return new LocalUser(
            id: $key,
            keycloakId: $keycloakId,
            username: $key,
            email: $key . '@example.test',
            localIdentifier: $key,
        );
    }

    #[Override]
    public function pending(string $className, ?string $afterKey, int $batch): iterable
    {
        $this->reads[] = ['pending', $afterKey, $batch];

        return $this->page(false, $afterKey, $batch);
    }

    #[Override]
    public function countPending(string $className): int
    {
        return count(array_filter($this->users, static fn(array $u): bool => $u['keycloakId'] === null));
    }

    #[Override]
    public function migrated(string $className, ?string $afterKey, int $batch): iterable
    {
        $this->reads[] = ['migrated', $afterKey, $batch];

        return $this->page(true, $afterKey, $batch);
    }

    #[Override]
    public function markMigrated(MigrationCandidate $candidate, string $keycloakId): bool
    {
        $key = $candidate->key;
        if (($this->markFailures[$key] ?? 0) > 0) {
            --$this->markFailures[$key];

            throw new RuntimeException($this->failureMessages[$key] ?? 'database is down');
        }

        if (isset($this->changedDuringExport[$key])) {
            unset($this->changedDuringExport[$key]);
            $this->users[$key]['password'] = new PasswordDto(plainPassword: 'Changed-' . $key);

            return false;
        }

        $this->users[$key]['keycloakId'] = $keycloakId;
        $this->marked[] = [$key, $keycloakId];

        return true;
    }

    /**
     * @return list<MigrationCandidate>
     */
    private function page(bool $migrated, ?string $afterKey, int $batch): array
    {
        $page = [];
        foreach ($this->users as $key => $u) {
            $key = (string) $key;
            if (($u['keycloakId'] !== null) !== $migrated || ($afterKey !== null && strcmp($key, $afterKey) <= 0)) {
                continue;
            }

            $page[] = new MigrationCandidate(self::user($key, $u['keycloakId']), $key, $u['password'], $u['reason']);
            if (count($page) === $batch) {
                break;
            }
        }

        return $page;
    }
}
