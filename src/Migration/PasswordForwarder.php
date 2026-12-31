<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use Apacheborys\KeycloakPhpClient\DTO\Request\User\SetUserPasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;

/**
 * Sends a password the app changed to Keycloak, after the user is migrated and before the app's login goes through
 * Keycloak (keycloak-cluster ADR 0020, TDD-010 §4.4). The app writes its own change, and only to Keycloak (§4.0);
 * every app, this one too, then empties its local hash on Keycloak's `user.password_changed`.
 *
 * The app calls forward() where it changes a password; a worker calls sendPending() (a table) or send() (a queue).
 * A re-hash on login is not a change, and is never forwarded.
 */
final readonly class PasswordForwarder
{
    public const int MAX_ATTEMPTS = 5;

    /** @var Closure(KeycloakUserInterface): string */
    private Closure $realmOf;

    /**
     * @param Closure(KeycloakUserInterface): string $realmOf the realm of the user's class
     */
    public function __construct(
        private KeycloakHttpClientInterface $keycloak,
        private PasswordForwardStoreInterface $store,
        Closure $realmOf,
        private ?ClockInterface $clock = null,
        private LoggerInterface $logger = new NullLogger(),
        private int $maxAttempts = self::MAX_ATTEMPTS,
    ) {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('A password forward needs at least one attempt.');
        }

        $this->realmOf = $realmOf;
    }

    /**
     * Keeps the new password for the worker. Does nothing for a user not yet migrated: the migration exports its
     * hash.
     *
     * @return ?PasswordForward null when the user has no Keycloak id
     */
    public function forward(KeycloakUserInterface $user, #[\SensitiveParameter] string $plainPassword): ?PasswordForward
    {
        $keycloakId = $user->getKeycloakId();
        if ($keycloakId === null || $keycloakId === '') {
            return null;
        }

        $forward = new PasswordForward(
            Uuid::uuid4()->toString(),
            ($this->realmOf)($user),
            $keycloakId,
            $plainPassword,
            $this->clock?->now() ?? new DateTimeImmutable(),
        );
        $this->store->add($forward);

        return $forward;
    }

    /**
     * Sends one forward, once. A queue's consumer acknowledges it unless the outcome is Failed.
     */
    public function send(PasswordForward $forward): ForwardOutcome
    {
        if (!Uuid::isValid($forward->keycloakId)) {
            $this->logger->warning('Keycloak password forward {id}: the Keycloak id is not a UUID.', [
                'id' => $forward->id,
            ]);

            return ForwardOutcome::Rejected;
        }

        try {
            $this->keycloak->setPassword(new SetUserPasswordDto(
                $forward->realm,
                Uuid::fromString($forward->keycloakId),
                $forward->plainPassword,
            ));
        } catch (KeycloakNotFoundException) {
            return ForwardOutcome::Gone;
        } catch (KeycloakException $e) {
            if (Retry::isTransientKeycloakError($e)) {
                return ForwardOutcome::Failed;
            }

            // The message names the request and Keycloak's error, never the request body.
            $this->logger->warning('Keycloak refused the password forward {id} of user {user}: {error}', [
                'id' => $forward->id,
                'user' => $forward->keycloakId,
                'error' => $e->getMessage(),
            ]);

            return ForwardOutcome::Rejected;
        }

        return ForwardOutcome::Sent;
    }

    /**
     * Sends the store's due forwards. Each is removed when sent, gone, refused, or after its last attempt. An older
     * forward of a user with a newer one in the same batch is removed unsent.
     */
    public function sendPending(int $limit = 100): ForwardRunResult
    {
        $counts = ['sent' => 0, 'gone' => 0, 'rejected' => 0, 'retrying' => 0, 'givenUp' => 0, 'superseded' => 0];
        $due = [...$this->store->due($limit)];
        $latest = [];
        foreach ($due as $forward) {
            $newest = $latest[$forward->keycloakId] ?? null;
            if ($newest === null || $forward->createdAt >= $newest->createdAt) {
                $latest[$forward->keycloakId] = $forward;
            }
        }

        foreach ($due as $forward) {
            if ($latest[$forward->keycloakId] !== $forward) {
                $this->store->remove($forward->id);
                ++$counts['superseded'];

                continue;
            }

            $outcome = $this->send($forward);
            if ($outcome !== ForwardOutcome::Failed) {
                $this->store->remove($forward->id);
                ++$counts[$outcome->value];

                continue;
            }

            $attempts = $forward->attempts + 1;
            if ($attempts < $this->maxAttempts) {
                $this->store->attemptFailed($forward->id, $attempts);
                ++$counts['retrying'];

                continue;
            }

            $this->store->remove($forward->id);
            ++$counts['givenUp'];
            $this->logger->warning(
                'Keycloak password forward {id} of user {user} given up after {attempts} attempts.',
                ['id' => $forward->id, 'user' => $forward->keycloakId, 'attempts' => $attempts],
            );
        }

        return new ForwardRunResult(...$counts);
    }
}
