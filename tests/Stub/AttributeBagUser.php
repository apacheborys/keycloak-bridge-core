<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Override;

/**
 * A model whose attributes are not declared properties, as Eloquent's: values sit in a bag behind getAttribute().
 */
readonly class AttributeBagUser implements KeycloakUserInterface
{
    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(private array $attributes) {}

    public function getAttribute(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }

    public function hasAttribute(string $name): bool
    {
        return array_key_exists($name, $this->attributes);
    }

    #[Override]
    public function getId(): string
    {
        $id = $this->attributes['id'] ?? null;

        return is_scalar($id) ? (string) $id : '';
    }

    #[Override]
    public function getKeycloakId(): ?string
    {
        return null;
    }

    #[Override]
    public function getUsername(): string
    {
        return 'bag-user';
    }

    #[Override]
    public function getEmail(): string
    {
        return 'bag@example.test';
    }

    #[Override]
    public function isEmailVerified(): bool
    {
        return true;
    }

    #[Override]
    public function getFirstName(): string
    {
        return 'Bag';
    }

    #[Override]
    public function getLastName(): string
    {
        return 'User';
    }

    #[Override]
    public function getRoles(): array
    {
        return [];
    }

    #[Override]
    public function getCreatedAt(): DateTimeInterface
    {
        return new DateTimeImmutable('2026-01-01T00:00:00Z');
    }

    #[Override]
    public function isEnabled(): bool
    {
        return true;
    }
}
