<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserByIdDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use DateTimeImmutable;
use Ramsey\Uuid\Uuid;

/**
 * Dispatches the current state of every Keycloak user of a realm (KeycloakUserReconciled), and reports local users
 * that Keycloak no longer has (KeycloakUserMissing). It closes any gap the events left, but says only what is true
 * now, not what happened.
 */
final readonly class EventsReconciler
{
    private const int PAGE_SIZE = 100;

    public function __construct(
        private KeycloakHttpClientInterface $keycloak,
        private KeycloakEventHandler $handler,
        private ?LocalUserIteratorInterface $localUsers = null,
    ) {}

    /**
     * @param ?DateTimeImmutable $since only users created at or after it are dispatched; missing users are still
     *                                  reported
     */
    public function run(string $realm, ?DateTimeImmutable $since = null): ReconcileResult
    {
        $known = [];
        $reconciled = 0;
        $first = 0;
        do {
            $users = $this->keycloak->getUsers(new SearchUsersDto(realm: $realm, first: $first, max: self::PAGE_SIZE));
            foreach ($users as $user) {
                if ($this->localUsers !== null) {
                    $known[] = $user->getKeycloakId(); // only needed to find missing users
                }

                if ($since === null || $user->getCreatedAt() >= $since) {
                    $this->handler->dispatch(new KeycloakUserReconciled($realm, $user));
                    ++$reconciled;
                }
            }

            $first += self::PAGE_SIZE;
        } while (count($users) === self::PAGE_SIZE);

        $missing = 0;
        $known = array_flip($known);
        if ($this->localUsers !== null) {
            foreach ($this->localUsers->keycloakUserIds($realm) as $userId) {
                if (!isset($known[$userId]) && $this->isGone($realm, $userId)) {
                    $this->handler->dispatch(new KeycloakUserMissing($realm, $userId));
                    ++$missing;
                }
            }
        }

        return new ReconcileResult($reconciled, $missing, $this->localUsers !== null);
    }

    /**
     * Paging can skip a user when others are deleted during the walk, so a user not seen is looked up once more
     * before it is reported missing.
     */
    private function isGone(string $realm, string $userId): bool
    {
        // Ids that are not UUIDs (federated users, f:…) cannot be looked up through the client: not reported.
        if (!Uuid::isValid($userId)) {
            return false;
        }

        try {
            $this->keycloak->getUserById(new GetUserByIdDto($realm, Uuid::fromString($userId)));
        } catch (KeycloakNotFoundException) {
            return true;
        }

        return false;
    }
}
