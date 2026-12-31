<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub\Migration;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakConflictException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Throwable;

/**
 * Keycloak's users as the migration sees them, behind the client's service (wired by the test's mock): created and
 * found by local id, with errors a test queues per call.
 */
final class FakeKeycloakUsers
{
    /** @var array<string, array{localId: string, password: ?PasswordDto}> Keycloak id => user */
    public array $users = [];

    /** @var array<string, list<?Throwable>> method => per call: the error to throw, or null to answer */
    public array $errors = [];

    /** @var list<string> method calls, in order */
    public array $calls = [];

    /** @var array<string, true> usernames Keycloak refuses with a 409 */
    public array $taken = [];

    private int $next = 0;

    public function add(string $localId): string
    {
        $id = sprintf('00000000-0000-4000-8000-%012d', ++$this->next);
        $this->users[$id] = ['localId' => $localId, 'password' => null];

        return $id;
    }

    /**
     * @return list<?string> the plain password each user was created with, in creation order
     */
    public function plainPasswords(): array
    {
        return array_values(array_map(
            static fn(array $u): ?string => $u['password']?->getPlainPassword(),
            $this->users,
        ));
    }

    /**
     * @return list<KeycloakUser>
     */
    public function findUsersByLocalId(KeycloakUserInterface $user): array
    {
        $this->call(__FUNCTION__);
        $found = [];
        foreach ($this->users as $id => $u) {
            if ($u['localId'] === (string) $user->getId()) {
                $found[] = self::entity($id);
            }
        }

        return $found;
    }

    public function create(KeycloakUserInterface $user, ?PasswordDto $password, string $method): KeycloakUser
    {
        $this->call($method);
        if (isset($this->taken[$user->getUsername()])) {
            throw new KeycloakConflictException(new KeycloakErrorContext('POST', 'http://keycloak.test/users', 409));
        }

        $id = $this->add((string) $user->getId());
        $this->users[$id]['password'] = $password;

        return self::entity($id);
    }

    public function delete(KeycloakUserInterface $user): void
    {
        $this->call('deleteUser');
        foreach ($this->users as $id => $u) {
            if ($u['localId'] === (string) $user->getId()) {
                unset($this->users[$id]);

                return;
            }
        }

        throw new KeycloakNotFoundException(new KeycloakErrorContext('DELETE', 'http://keycloak.test/users', 404));
    }

    public function find(KeycloakUserInterface $user): KeycloakUser
    {
        $this->call('findUser');
        $id = (string) $user->getKeycloakId();
        if (!isset($this->users[$id])) {
            throw new KeycloakNotFoundException(new KeycloakErrorContext('GET', 'http://keycloak.test/users', 404));
        }

        return self::entity($id);
    }

    private function call(string $method): void
    {
        $this->calls[] = $method;
        if (($this->errors[$method] ?? []) !== []) {
            $error = array_shift($this->errors[$method]);
            if ($error !== null) {
                throw $error;
            }
        }
    }

    private static function entity(string $id): KeycloakUser
    {
        return KeycloakUser::fromArray(['id' => $id, 'username' => 'u' . $id, 'createdTimestamp' => 1_767_225_600_000]);
    }
}
