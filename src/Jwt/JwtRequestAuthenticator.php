<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Jwt;

use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthenticationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Psr\Log\LoggerInterface;

/**
 * Accepts the bearer token of an API request, without framework types: the Symfony bundle's authenticator, the
 * Laravel guard and the Yii3 authentication method wrap it.
 *
 * Checks, in order: a bearer token is present; it parses; its issuer is allowed; it is an access token (typ
 * "Bearer"; Keycloak signs ID tokens with the same key and issuer); the client verifies signature, expiry and
 * audience; it carries a configured identifier claim. Each failure is a JwtAuthenticationFailure with its reason.
 * The token and secrets are never logged: only a SHA-1 fingerprint of the token.
 */
final readonly class JwtRequestAuthenticator
{
    private const string KEYCLOAK_JWT_VERIFICATION_FAILED_MESSAGE = 'Keycloak JWT verification failed.';

    /** @var list<string> */
    private array $configuredIdentifierClaimNames;

    /**
     * @param list<string> $allowedIssuers
     * @param list<string> $allowedAudiences
     * @param iterable<UserEntityConfig> $userEntityConfigs
     */
    public function __construct(
        private KeycloakJwtAcceptanceServiceInterface $jwtAcceptanceService,
        private array $allowedIssuers,
        private array $allowedAudiences,
        iterable $userEntityConfigs,
        private CallsignValuePrefixer $callsignValuePrefixer,
        private ?LoggerInterface $logger = null,
    ) {
        $configuredIdentifierClaimNames = [];
        foreach ($userEntityConfigs as $userEntityConfig) {
            foreach ($userEntityConfig->getUserIdentifierJwtClaimNames() as $claimName) {
                $configuredIdentifierClaimNames[$claimName] = true;
            }
        }

        $this->configuredIdentifierClaimNames = array_keys($configuredIdentifierClaimNames);
    }

    /**
     * The token of an `Authorization: Bearer <token>` header value, or null when there is none.
     */
    public static function bearerToken(?string $authorizationHeader): ?string
    {
        if ($authorizationHeader === null || preg_match('/^Bearer\s+(.+)$/i', $authorizationHeader, $matches) !== 1) {
            return null;
        }

        $token = trim($matches[1]);
        if ($token === '') {
            return null;
        }

        return $token;
    }

    /**
     * @param ?string $authorizationHeader the request's `Authorization` header value
     *
     * @throws JwtAuthenticationFailure
     */
    public function authenticate(?string $authorizationHeader): AcceptedToken
    {
        $rawJwt = self::bearerToken($authorizationHeader);
        if ($rawJwt === null) {
            throw new JwtAuthenticationFailure(FailureReason::TokenNotProvided);
        }

        try {
            $jwt = JsonWebToken::fromRawToken(rawToken: $rawJwt);
        } catch (\Throwable $exception) {
            throw new JwtAuthenticationFailure(FailureReason::MalformedToken, $exception);
        }

        if (!in_array($jwt->getPayload()->getIss(), $this->allowedIssuers, true)) {
            $this->logger?->debug('Keycloak JWT acceptance failed: issuer is not allowed.', [
                'jwt_fingerprint' => sha1($rawJwt),
                'reason' => 'issuer_not_allowed',
            ]);

            throw new JwtAuthenticationFailure(FailureReason::UnsupportedIssuer);
        }

        // Only access tokens. Keycloak signs ID tokens with the same key and issuer; client 0.7 checks this too,
        // and this check stays for clients that do not.
        if ($jwt->getPayload()->getTyp() !== 'Bearer') {
            $this->logger?->debug('Keycloak JWT acceptance failed: token type is not allowed.', [
                'jwt_fingerprint' => sha1($rawJwt),
                'reason' => 'token_type_not_allowed',
            ]);

            throw new JwtAuthenticationFailure(FailureReason::TokenValidationFailed);
        }

        try {
            $verificationResult = $this->verifyTokenAcceptance($rawJwt);
        } catch (KeycloakException $exception) {
            $this->logKeycloakVerificationFailure($exception);

            throw JwtAuthenticationFailure::fromKeycloakException($exception);
        }

        if (!$verificationResult) {
            throw new JwtAuthenticationFailure(FailureReason::TokenValidationFailed);
        }

        $userIdentifier = $this->resolveUserIdentifier(jwt: $jwt);
        if ($userIdentifier === null) {
            throw new JwtAuthenticationFailure(FailureReason::IdentifierClaimMissing);
        }

        return new AcceptedToken(
            identifier: $userIdentifier,
            roles: $this->extractRoles(jwt: $jwt),
            rawToken: $rawJwt,
            jwt: $jwt,
        );
    }

    /**
     * @return ?non-empty-string
     */
    private function resolveUserIdentifier(JsonWebToken $jwt): ?string
    {
        foreach ($this->configuredIdentifierClaimNames as $claimName) {
            if (!$jwt->getPayload()->hasClaim($claimName)) {
                continue;
            }

            $claimValue = $jwt->getPayload()->getClaim($claimName);
            if (is_string($claimValue)) {
                $normalizedClaimValue = trim($claimValue);
                if ($normalizedClaimValue !== '') {
                    $strippedClaimValue = $this->callsignValuePrefixer->strip($normalizedClaimValue);
                    if ($strippedClaimValue !== '') {
                        return $strippedClaimValue;
                    }
                }

                continue;
            }

            if (is_int($claimValue) || is_float($claimValue)) {
                return (string) $claimValue;
            }
        }

        return null;
    }

    /**
     * Realm and client roles as the token carries them. The client checks that both are lists of strings
     * (JwtPayload, 0.5.1); KeycloakJwtUser trims, deduplicates and falls back to ROLE_USER.
     *
     * @return list<string>
     */
    private function extractRoles(JsonWebToken $jwt): array
    {
        $roles = $jwt->getPayload()->getRealmAccess()['roles'];
        foreach ($jwt->getPayload()->getResourceAccess() as $resourceAccess) {
            $roles = [...$roles, ...$resourceAccess['roles']];
        }

        return $roles;
    }

    /**
     * Custom acceptance services can propagate upstream exceptions even though
     * the default client implementation reports verification failures as false
     * (KeycloakException; not declared by the interface, so not as @throws here).
     */
    private function verifyTokenAcceptance(string $rawJwt): bool
    {
        return $this->jwtAcceptanceService->verifyJwt(
            jwt: $rawJwt,
            allowedIssuers: $this->allowedIssuers,
            allowedAudiences: $this->allowedAudiences,
        );
    }

    private function logKeycloakVerificationFailure(KeycloakException $exception): void
    {
        if ($this->logger === null) {
            return;
        }

        $context = $exception->getContext();
        $logContext = [
            'method' => $context->getMethod(),
            'uri' => $context->getUri(),
            'status_code' => $context->getStatusCode(),
            'keycloak_error' => self::sanitizeLogValue($context->getKeycloakError()),
            'keycloak_error_description' => self::sanitizeLogValue($context->getKeycloakErrorDescription()),
            'correlation_id' => self::sanitizeLogValue($context->getCorrelationId()),
            'exception_class' => $exception::class,
        ];

        if (
            $exception instanceof KeycloakAuthenticationException
            || $exception instanceof KeycloakAuthorizationException
            || $exception instanceof KeycloakRateLimitException
        ) {
            $this->logger->warning(self::KEYCLOAK_JWT_VERIFICATION_FAILED_MESSAGE, $logContext);

            return;
        }

        $this->logger->error(self::KEYCLOAK_JWT_VERIFICATION_FAILED_MESSAGE, $logContext);
    }

    private static function sanitizeLogValue(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        $sanitizedValue = $value;
        $patterns = [
            '/Authorization\s*:\s*Bearer\s+\S+/i' => '[redacted credentials]',
            '/\bBearer\s+\S+/i' => '[redacted credentials]',
            '/\b(client_secret|refresh_token|access_token|password)\b\s*[:=]\s*\S+/i' => '$1=[redacted]',
            '/\b[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+\b/' => '[redacted jwt]',
            '/\bAuthorization\b/i' => 'redacted',
            '/\bBearer\b/i' => 'redacted',
            '/\bclient_secret\b/i' => 'redacted',
            '/\brefresh_token\b/i' => 'redacted',
            '/\baccess_token\b/i' => 'redacted',
            '/\bpassword\b/i' => 'redacted',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $sanitizedValue = (string) preg_replace($pattern, $replacement, $sanitizedValue);
        }

        return $sanitizedValue;
    }
}
