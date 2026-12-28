<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

/**
 * What the webhook route answers: an adapter sends it as a JSON response.
 */
final readonly class WebhookOutcome
{
    /**
     * @param array<string, string> $body
     */
    public function __construct(
        private int $statusCode,
        private array $body,
    ) {}

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, string>
     */
    public function getBody(): array
    {
        return $this->body;
    }
}
