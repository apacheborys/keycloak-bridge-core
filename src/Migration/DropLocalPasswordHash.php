<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use Apacheborys\KeycloakPhpClient\Event\UserPasswordChanged;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The listener for Keycloak's `user.password_changed` (keycloak-cluster ADR 0020, TDD-010 §4.4): empties the local
 * hash of that user, whoever made the change (§4.0), the app itself included. A user the app does not know is not an
 * error: another app's user.
 */
final readonly class DropLocalPasswordHash
{
    public function __construct(
        private LocalPasswordHashesInterface $hashes,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    public function __invoke(UserPasswordChanged $event): void
    {
        $keycloakId = $event->getUserId();
        if ($keycloakId === null || $keycloakId === '') {
            return;
        }

        if ($this->hashes->forget($keycloakId)) {
            $this->logger->info('Keycloak user {user} changed the password: the local hash is emptied.', [
                'user' => $keycloakId,
                'event' => $event->getId(),
            ]);
        }
    }
}
