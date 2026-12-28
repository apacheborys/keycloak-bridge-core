<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Jwt;

/**
 * Why a request's token was refused. The values are the `reason` codes the adapters return in their JSON error
 * body; they are part of the public API.
 */
enum FailureReason: string
{
    case TokenNotProvided = 'token_not_provided';
    case MalformedToken = 'malformed_token';
    case UnsupportedIssuer = 'unsupported_issuer';
    case TokenValidationFailed = 'token_validation_failed';
    case IdentifierClaimMissing = 'identifier_claim_missing';
    case KeycloakAuthenticationFailed = 'keycloak_authentication_failed';
    case KeycloakAuthorizationFailed = 'keycloak_authorization_failed';
    case KeycloakUnavailable = 'keycloak_unavailable';
    case KeycloakRateLimited = 'keycloak_rate_limited';
    case KeycloakInvalidResponse = 'keycloak_invalid_response';

    public function message(): string
    {
        return match ($this) {
            self::TokenNotProvided => 'JWT bearer token was not provided.',
            self::MalformedToken => 'Malformed JWT token.',
            self::UnsupportedIssuer => 'JWT issuer is not supported.',
            self::TokenValidationFailed => 'JWT validation failed.',
            self::IdentifierClaimMissing => 'Configured JWT user identifier attribute is missing.',
            self::KeycloakAuthenticationFailed => 'Keycloak authentication failed.',
            self::KeycloakAuthorizationFailed => 'Keycloak authorization failed.',
            self::KeycloakUnavailable => 'Keycloak is temporarily unavailable.',
            self::KeycloakRateLimited => 'Keycloak rate limit exceeded.',
            self::KeycloakInvalidResponse => 'Keycloak returned an invalid response.',
        };
    }

    /**
     * The HTTP status for this reason. A failure of Keycloak itself is not the client's fault: 403, 429, 502 or
     * 503 tell it so. With $exposeInfrastructureFailure false every reason gives 401, so a client learns nothing
     * about Keycloak's state.
     */
    public function statusCode(bool $exposeInfrastructureFailure = true): int
    {
        if (!$exposeInfrastructureFailure) {
            return 401;
        }

        return match ($this) {
            self::KeycloakAuthorizationFailed => 403,
            self::KeycloakRateLimited => 429,
            self::KeycloakInvalidResponse => 502,
            self::KeycloakUnavailable => 503,
            default => 401,
        };
    }
}
