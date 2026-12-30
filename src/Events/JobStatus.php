<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The last success and the last failure of a scheduled job for one realm (keycloak-cluster TDD-007 §4.2).
 */
final readonly class JobStatus
{
    /**
     * @param array<string, int> $counts what the last successful run did
     */
    public function __construct(
        public ?DateTimeImmutable $lastSuccessAt = null,
        public array $counts = [],
        public ?DateTimeImmutable $lastFailureAt = null,
        public ?string $lastError = null,
    ) {}

    /**
     * True when a run succeeded within the last $maxAgeSeconds.
     */
    public function isFresh(DateTimeImmutable $now, int $maxAgeSeconds): bool
    {
        if ($maxAgeSeconds < 1) {
            throw new InvalidArgumentException('The maximum age must be at least one second.');
        }

        return $this->lastSuccessAt !== null
            && $now->getTimestamp() - $this->lastSuccessAt->getTimestamp() <= $maxAgeSeconds;
    }

    /**
     * @return array{success: ?int, counts: array<string, int>, failure: ?int, error: ?string}
     */
    public function toArray(): array
    {
        return [
            'success' => $this->lastSuccessAt?->getTimestamp(),
            'counts' => $this->counts,
            'failure' => $this->lastFailureAt?->getTimestamp(),
            'error' => $this->lastError,
        ];
    }

    /**
     * @return ?self null when $value is not a stored status
     */
    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value)) {
            return null;
        }

        $success = $value['success'] ?? null;
        $failure = $value['failure'] ?? null;
        $counts = $value['counts'] ?? [];
        $error = $value['error'] ?? null;
        if (
            $success !== null && !is_int($success)
            || $failure !== null && !is_int($failure)
            || $error !== null && !is_string($error)
            || !is_array($counts)
        ) {
            return null;
        }

        $checked = [];
        foreach ($counts as $name => $count) {
            if (!is_string($name) || !is_int($count)) {
                return null;
            }

            $checked[$name] = $count;
        }

        return new self(
            $success === null ? null : new DateTimeImmutable('@' . $success),
            $checked,
            $failure === null ? null : new DateTimeImmutable('@' . $failure),
            $error,
        );
    }
}
