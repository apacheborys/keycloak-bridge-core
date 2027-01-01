<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use InvalidArgumentException;

/**
 * One local user to migrate, as the bridge's source gives it: the user, its key (for the cursor and the report), and
 * its exported hash, or the reason it has none.
 */
final readonly class MigrationCandidate
{
    /**
     * @param ?string $noPasswordReason why there is no hash to export (no password, a hasher that cannot be exported)
     */
    public function __construct(
        public KeycloakUserInterface $user,
        public string $key,
        public ?PasswordDto $password,
        public ?string $noPasswordReason = null,
    ) {
        if ($key === '') {
            throw new InvalidArgumentException('A migration candidate needs a key.');
        }

        if ($password === null && ($noPasswordReason === null || $noPasswordReason === '')) {
            throw new InvalidArgumentException(sprintf(
                'The migration candidate %s has no password: give the reason.',
                $key,
            ));
        }
    }
}
