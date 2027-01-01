<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

use InvalidArgumentException;

/**
 * One run of keycloak:users:migrate (keycloak-cluster TDD-010 §4.2).
 */
final readonly class MigrationOptions
{
    public const int MAX_BATCH = 1000;

    /**
     * @param class-string $className
     * @param ?int $limit at most this many users, then the run stops
     * @param ?string $afterKey start after this key: skips users already reported
     * @param bool $verify read back the users that already have a Keycloak id
     * @param bool $refuseWithoutHash refuse a user without an exportable hash instead of creating it with
     *                                UPDATE_PASSWORD
     */
    public function __construct(
        public string $className,
        public int $batch = 100,
        public ?int $limit = null,
        public bool $dryRun = false,
        public ?string $afterKey = null,
        public bool $verify = false,
        public bool $refuseWithoutHash = false,
    ) {
        if ($className === '') {
            throw new InvalidArgumentException('The migration needs a user class.');
        }

        if ($batch < 1 || $batch > self::MAX_BATCH) {
            throw new InvalidArgumentException(sprintf('The batch must be from 1 to %d.', self::MAX_BATCH));
        }

        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('The limit must be at least 1.');
        }
    }
}
