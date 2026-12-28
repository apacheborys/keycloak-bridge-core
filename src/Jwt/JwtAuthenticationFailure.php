<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Jwt;

use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthenticationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakInvalidResponseException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use RuntimeException;
use Throwable;

final class JwtAuthenticationFailure extends RuntimeException
{
    public function __construct(private readonly FailureReason $reason, ?Throwable $previous = null)
    {
        parent::__construct(message: $reason->message(), previous: $previous);
    }

    public static function fromKeycloakException(KeycloakException $exception): self
    {
        return new self(
            match (true) {
                $exception instanceof KeycloakAuthenticationException => FailureReason::KeycloakAuthenticationFailed,
                $exception instanceof KeycloakAuthorizationException => FailureReason::KeycloakAuthorizationFailed,
                $exception instanceof KeycloakRateLimitException => FailureReason::KeycloakRateLimited,
                $exception instanceof KeycloakInvalidResponseException => FailureReason::KeycloakInvalidResponse,
                // Transport and server errors, and any other: Keycloak could not answer.
                default => FailureReason::KeycloakUnavailable,
            },
            $exception,
        );
    }

    public function getReason(): FailureReason
    {
        return $this->reason;
    }

    public function statusCode(bool $exposeInfrastructureFailure = true): int
    {
        return $this->reason->statusCode($exposeInfrastructureFailure);
    }
}
