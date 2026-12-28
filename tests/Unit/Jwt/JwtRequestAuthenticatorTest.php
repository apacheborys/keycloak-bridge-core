<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Jwt;

use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Jwt\FailureReason;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryLogger;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\LocalUser;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthenticationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakInvalidResponseException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\KeycloakPhpClient\Service\Internal\LocalUserMapperResolver;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakOidcAuthenticationServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakRealmServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakRoleManagementServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakService;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserManagementServiceInterface;
use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

/**
 * The cases of the Symfony bundle's KeycloakJwtAuthenticatorTest (0.6.0), on the framework-free authenticator.
 */
final class JwtRequestAuthenticatorTest extends TestCase
{
    private const string ISSUER = 'https://example.test/realms/users-realm';

    public function testAcceptsATokenAndReturnsTheIdentifierRolesAndSubject(): void
    {
        $jwt = self::buildJwt(
            realmRoles: ['bridge.payment.ROLE_USER.svc'],
            accountRoles: ['manage-account'],
            additionalPayloadClaims: ['external_user_id' => 'bridge.some-external-user-id'],
        );

        $token = $this->createAuthenticator(true)->authenticate('Bearer ' . $jwt);

        self::assertSame('some-external-user-id', $token->getIdentifier());
        self::assertSame(['bridge.payment.ROLE_USER.svc', 'manage-account'], $token->getRoles());
        self::assertSame('8fb97efd-f1f8-4728-a8e7-84037d2bc688', $token->getSubject());
        self::assertSame($jwt, $token->getRawToken());
        self::assertSame(self::ISSUER, $token->getJwt()->getPayload()->getIss());
    }

    public function testReadsTheIdentifierFromTheConfiguredClaimName(): void
    {
        $jwt = self::buildJwt(additionalPayloadClaims: ['external_user_id_test' => 'bridge.alias-user-id']);

        self::assertSame(
            'alias-user-id',
            $this->createAuthenticator(true)->authenticate('Bearer ' . $jwt)->getIdentifier(),
        );
    }

    public function testAcceptsANumericIdentifier(): void
    {
        $jwt = self::buildJwt(additionalPayloadClaims: ['external_user_id' => 42]);

        self::assertSame('42', $this->createAuthenticator(true)->authenticate('Bearer ' . $jwt)->getIdentifier());
    }

    /**
     * @return iterable<string, array{?string, FailureReason}>
     */
    public static function refusedHeaders(): iterable
    {
        yield 'no header' => [null, FailureReason::TokenNotProvided];
        yield 'another scheme' => ['Basic dXNlcjpwYXNz', FailureReason::TokenNotProvided];
        yield 'not a JWT' => ['Bearer not-a-jwt', FailureReason::MalformedToken];
        yield 'another issuer' => [
            'Bearer ' . self::buildJwt(issuer: 'https://other.example.test/realms/users-realm'),
            FailureReason::UnsupportedIssuer,
        ];
        yield 'an ID token' => [
            'Bearer ' . self::buildJwt(additionalPayloadClaims: ['typ' => 'ID', 'external_user_id' => 'bridge.u']),
            FailureReason::TokenValidationFailed,
        ];
        yield 'no identifier' => ['Bearer ' . self::buildJwt(), FailureReason::IdentifierClaimMissing];
        yield 'an identifier that is only the callsign' => [
            'Bearer ' . self::buildJwt(additionalPayloadClaims: ['external_user_id_test' => 'bridge. ']),
            FailureReason::IdentifierClaimMissing,
        ];
        yield 'a blank identifier' => [
            'Bearer ' . self::buildJwt(additionalPayloadClaims: ['external_user_id' => '  ']),
            FailureReason::IdentifierClaimMissing,
        ];
        yield 'an identifier that is not a scalar' => [
            'Bearer ' . self::buildJwt(additionalPayloadClaims: ['external_user_id' => ['a']]),
            FailureReason::IdentifierClaimMissing,
        ];
    }

    #[DataProvider('refusedHeaders')]
    public function testRefusesWithItsReason(?string $header, FailureReason $reason): void
    {
        $failure = self::failureOf($this->createAuthenticator(true), $header);

        self::assertSame($reason, $failure->getReason());
        self::assertSame($reason->message(), $failure->getMessage());
        self::assertSame(401, $failure->statusCode());
    }

    public function testRefusesATokenTheClientDoesNotVerify(): void
    {
        $jwt = self::buildJwt(additionalPayloadClaims: ['external_user_id' => 'bridge.u']);

        self::assertSame(
            FailureReason::TokenValidationFailed,
            self::failureOf($this->createAuthenticator(false), 'Bearer ' . $jwt)->getReason(),
        );
    }

    public function testAMalformedTokenKeepsTheParserError(): void
    {
        self::assertInstanceOf(
            Throwable::class,
            self::failureOf($this->createAuthenticator(true), 'Bearer x.y.z')->getPrevious(),
        );
    }

    /**
     * @return iterable<string, array{Throwable, FailureReason, int, string}>
     */
    public static function keycloakFailures(): iterable
    {
        $context = new KeycloakErrorContext(method: 'GET', uri: 'https://example.test', statusCode: 400);

        yield 'authentication' => [
            new KeycloakAuthenticationException($context),
            FailureReason::KeycloakAuthenticationFailed,
            401,
            LogLevel::WARNING,
        ];
        yield 'authorization' => [
            new KeycloakAuthorizationException($context),
            FailureReason::KeycloakAuthorizationFailed,
            403,
            LogLevel::WARNING,
        ];
        yield 'rate limit' => [
            new KeycloakRateLimitException($context),
            FailureReason::KeycloakRateLimited,
            429,
            LogLevel::WARNING,
        ];
        yield 'invalid response' => [
            new KeycloakInvalidResponseException($context),
            FailureReason::KeycloakInvalidResponse,
            502,
            LogLevel::ERROR,
        ];
        yield 'server' => [
            new KeycloakServerException($context),
            FailureReason::KeycloakUnavailable,
            503,
            LogLevel::ERROR,
        ];
        yield 'transport' => [
            new KeycloakTransportException($context),
            FailureReason::KeycloakUnavailable,
            503,
            LogLevel::ERROR,
        ];
    }

    /**
     * A rejected or throttled client is a warning; Keycloak or the network failing is an error. Hiding the
     * infrastructure status turns every status into 401 and keeps the reason.
     */
    #[DataProvider('keycloakFailures')]
    public function testMapsAKeycloakFailure(
        Throwable $exception,
        FailureReason $reason,
        int $status,
        string $level,
    ): void {
        $logger = new InMemoryLogger();
        $jwt = self::buildJwt(additionalPayloadClaims: ['external_user_id' => 'bridge.u']);

        $failure = self::failureOf($this->createAuthenticator($exception, $logger), 'Bearer ' . $jwt);

        self::assertSame($reason, $failure->getReason());
        self::assertSame($exception, $failure->getPrevious());
        self::assertSame($status, $failure->statusCode());
        self::assertSame($status, $failure->statusCode(exposeInfrastructureFailure: true));
        self::assertSame(401, $failure->statusCode(exposeInfrastructureFailure: false));
        self::assertSame([$level], array_column($logger->records, 'level'));
    }

    public function testLogsSafeContextWhenVerificationThrows(): void
    {
        $logger = new InMemoryLogger();
        $rawJwt = self::buildJwt(additionalPayloadClaims: ['external_user_id' => 'bridge.some-external-user-id']);
        $authenticator = $this->createAuthenticator(
            new KeycloakServerException(
                new KeycloakErrorContext(
                    method: 'GET',
                    uri: 'https://example.test/protocol/openid-connect/certs?client_secret=secret&foo=bar',
                    statusCode: 503,
                    responseBody: 'sensitive response body',
                    keycloakError: 'Bearer ' . $rawJwt,
                    keycloakErrorDescription: 'Authorization: Bearer ' . $rawJwt,
                    correlationId: 'access_token=secret refresh_token=secret client_secret=secret password=secret',
                ),
            ),
            $logger,
        );

        self::assertSame(
            FailureReason::KeycloakUnavailable,
            self::failureOf($authenticator, 'Bearer ' . $rawJwt)->getReason(),
        );
        self::assertCount(1, $logger->records);
        $record = $logger->records[0];
        self::assertSame(LogLevel::ERROR, $record['level']);
        self::assertSame('Keycloak JWT verification failed.', $record['message']);
        self::assertSame('GET', $record['context']['method']);
        self::assertSame(
            'https://example.test/protocol/openid-connect/certs?client_secret=[redacted]&foo=bar',
            $record['context']['uri'],
        );
        self::assertSame(503, $record['context']['status_code']);
        self::assertSame('[redacted credentials]', $record['context']['keycloak_error']);
        self::assertSame('[redacted credentials]', $record['context']['keycloak_error_description']);
        self::assertSame(KeycloakServerException::class, $record['context']['exception_class']);
        self::assertIsString($record['context']['correlation_id']);
        self::assertStringContainsString('[redacted]', $record['context']['correlation_id']);

        $serialized = json_encode($record, JSON_THROW_ON_ERROR);
        $secrets = [
            $rawJwt,
            'Authorization',
            'Bearer',
            'client_secret=secret',
            'access_token=secret',
            'refresh_token=secret',
            'password=secret',
            'sensitive response body',
        ];
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $serialized);
        }
    }

    public function testAFailureMessageNeverCarriesTheToken(): void
    {
        $failure = self::failureOf($this->createAuthenticator(true), 'Bearer header.payload.signature');

        self::assertStringNotContainsString('header.payload.signature', $failure->getMessage());
    }

    public function testForwardsTheAllowlistsToTheAcceptanceService(): void
    {
        $jwt = self::buildJwt(additionalPayloadClaims: ['external_user_id' => 'bridge.user-id']);
        $service = $this->createMock(KeycloakJwtAcceptanceServiceInterface::class);
        $service->expects(self::once())->method('verifyJwt')
            ->with($jwt, [self::ISSUER], ['bridge-api'])
            ->willReturn(true);
        $authenticator = $this->createAuthenticator(true, acceptanceService: $service);

        self::assertSame('user-id', $authenticator->authenticate('Bearer ' . $jwt)->getIdentifier());
    }

    public function testRefusesAndLogsAnotherRealmBeforeCallingTheAcceptanceService(): void
    {
        $service = $this->createMock(KeycloakJwtAcceptanceServiceInterface::class);
        $service->expects(self::never())->method('verifyJwt');
        $logger = new InMemoryLogger();
        $jwt = self::buildJwt(issuer: 'https://example.test/realms/other-realm');

        $failure = self::failureOf($this->createAuthenticator(true, $logger, $service), 'Bearer ' . $jwt);

        self::assertSame(FailureReason::UnsupportedIssuer, $failure->getReason());
        self::assertSame([
            [
                'level' => LogLevel::DEBUG,
                'message' => 'Keycloak JWT acceptance failed: issuer is not allowed.',
                'context' => ['jwt_fingerprint' => sha1($jwt), 'reason' => 'issuer_not_allowed'],
            ],
        ], $logger->records);
    }

    public function testLogsARefusedTokenType(): void
    {
        $logger = new InMemoryLogger();
        $jwt = self::buildJwt(additionalPayloadClaims: ['typ' => 'Refresh']);

        self::failureOf($this->createAuthenticator(true, $logger), 'Bearer ' . $jwt);

        self::assertSame([
            [
                'level' => LogLevel::DEBUG,
                'message' => 'Keycloak JWT acceptance failed: token type is not allowed.',
                'context' => ['jwt_fingerprint' => sha1($jwt), 'reason' => 'token_type_not_allowed'],
            ],
        ], $logger->records);
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('audienceCases')]
    public function testUsesTheClientAudiencePolicy(array $claims, bool $accepted): void
    {
        $verification = $this->createMock(KeycloakJwtVerificationServiceInterface::class);
        $verification->expects($accepted ? self::once() : self::never())->method('verifyJwt')->willReturn(true);
        $service = new KeycloakService(
            userManagementService: self::createStub(KeycloakUserManagementServiceInterface::class),
            roleManagementService: self::createStub(KeycloakRoleManagementServiceInterface::class),
            userIdentifierAttributeService: self::createStub(KeycloakUserIdentifierAttributeServiceInterface::class),
            oidcAuthenticationService: self::createStub(KeycloakOidcAuthenticationServiceInterface::class),
            jwtVerificationService: $verification,
            realmService: self::createStub(KeycloakRealmServiceInterface::class),
            mapperResolver: new LocalUserMapperResolver([]),
        );
        $header = 'Bearer ' . self::buildJwt(
            additionalPayloadClaims: [...$claims, 'external_user_id' => 'bridge.user-id'],
        );
        $authenticator = $this->createAuthenticator(true, acceptanceService: $service);

        if ($accepted) {
            self::assertSame('user-id', $authenticator->authenticate($header)->getIdentifier());

            return;
        }

        // A null, empty or non-string audience does not even parse (malformed_token); a wrong one fails validation.
        $failure = self::failureOf($authenticator, $header);
        self::assertContains(
            $failure->getReason(),
            [FailureReason::MalformedToken, FailureReason::TokenValidationFailed],
        );
        self::assertSame(401, $failure->statusCode());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function audienceCases(): iterable
    {
        yield 'string audience, different requesting client' => [['aud' => 'bridge-api', 'azp' => 'frontend'], true];
        yield 'multiple audiences with a match' => [['aud' => ['account', 'bridge-api']], true];
        yield 'azp cannot replace wrong audience' => [['aud' => 'account', 'azp' => 'bridge-api'], false];
        yield 'azp cannot replace null audience' => [['aud' => null, 'azp' => 'bridge-api'], false];
        yield 'case-sensitive audience' => [['aud' => 'Bridge-Api'], false];
        yield 'empty audiences' => [['aud' => []], false];
        yield 'invalid audience type' => [['aud' => 42], false];
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function authorizationHeaders(): iterable
    {
        yield 'Bearer' => ['Bearer a.b.c', 'a.b.c'];
        yield 'scheme in lower case (RFC 9110: case-insensitive)' => ['bearer a.b.c', 'a.b.c'];
        yield 'several spaces' => ['Bearer    a.b.c', 'a.b.c'];
        yield 'surrounding spaces of the token' => ['Bearer a.b.c   ', 'a.b.c'];
        yield 'another scheme' => ['Basic dXNlcjpwYXNz', null];
        yield 'scheme not at the start' => ['xBearer a.b.c', null];
        yield 'no token' => ['Bearer ', null];
        yield 'blank token' => ['Bearer     ', null];
        yield 'a line break inside' => ["Bearer a.b.c\nX-Injected: 1", null];
        yield 'empty header' => ['', null];
        yield 'no header' => [null, null];
    }

    #[DataProvider('authorizationHeaders')]
    public function testFindsOnlyABearerToken(?string $header, ?string $token): void
    {
        self::assertSame($token, JwtRequestAuthenticator::bearerToken($header));
    }

    public function testVerifiesTheTokenWithoutTheSurroundingSpaces(): void
    {
        $jwt = self::buildJwt(additionalPayloadClaims: ['external_user_id_test' => '  bridge.alice  ']);
        $verified = new ArrayObject();
        $acceptance = new readonly class ($verified) implements KeycloakJwtAcceptanceServiceInterface {
            /** @param ArrayObject<int, string> $verified */
            public function __construct(private ArrayObject $verified) {}

            public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool
            {
                $this->verified[] = $jwt;

                return true;
            }
        };

        $token = $this->createAuthenticator(
            true,
            acceptanceService: $acceptance,
        )->authenticate('Bearer ' . $jwt . '   ');

        self::assertSame([$jwt], $verified->getArrayCopy());
        self::assertSame('alice', $token->getIdentifier(), 'trimmed, then the callsign stripped');
    }

    public function testWithoutUserEntitiesNoTokenHasAnIdentifier(): void
    {
        $authenticator = new JwtRequestAuthenticator(
            jwtAcceptanceService: self::acceptance(true),
            allowedIssuers: [self::ISSUER],
            allowedAudiences: ['bridge-api'],
            userEntityConfigs: [],
            callsignValuePrefixer: new CallsignValuePrefixer('bridge'),
        );
        $jwt = self::buildJwt(additionalPayloadClaims: ['external_user_id' => 'bridge.u']);

        self::assertSame(
            FailureReason::IdentifierClaimMissing,
            self::failureOf($authenticator, 'Bearer ' . $jwt)->getReason(),
        );
    }

    private function createAuthenticator(
        bool|Throwable $verificationResult,
        ?LoggerInterface $logger = null,
        ?KeycloakJwtAcceptanceServiceInterface $acceptanceService = null,
    ): JwtRequestAuthenticator {
        return new JwtRequestAuthenticator(
            jwtAcceptanceService: $acceptanceService ?? self::acceptance($verificationResult),
            allowedIssuers: [self::ISSUER],
            allowedAudiences: ['bridge-api'],
            userEntityConfigs: [
                new UserEntityConfig(
                    realm: 'users-realm',
                    className: LocalUser::class,
                    attributesMap: [
                        [
                            'property' => 'id',
                            'attribute_name' => 'external_user_id',
                            'jwt_claim_name' => 'external_user_id_test',
                            'create_if_missing' => true,
                        ],
                    ],
                ),
            ],
            callsignValuePrefixer: new CallsignValuePrefixer('bridge'),
            logger: $logger,
        );
    }

    private static function acceptance(bool|Throwable $result): KeycloakJwtAcceptanceServiceInterface
    {
        return new readonly class ($result) implements KeycloakJwtAcceptanceServiceInterface {
            public function __construct(private bool|Throwable $result) {}

            public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool
            {
                if ($this->result instanceof Throwable) {
                    throw $this->result;
                }

                return $this->result;
            }
        };
    }

    private static function failureOf(JwtRequestAuthenticator $authenticator, ?string $header): JwtAuthenticationFailure
    {
        try {
            $authenticator->authenticate($header);
        } catch (JwtAuthenticationFailure $failure) {
            return $failure;
        }

        self::fail('Expected a JwtAuthenticationFailure.');
    }

    /**
     * @param list<string> $realmRoles
     * @param list<string> $accountRoles
     * @param array<string, mixed> $additionalPayloadClaims
     */
    private static function buildJwt(
        string $issuer = self::ISSUER,
        array $realmRoles = ['ROLE_USER'],
        array $accountRoles = ['view-profile'],
        array $additionalPayloadClaims = [],
    ): string {
        $now = time();
        $payload = [
            'exp' => $now + 3600,
            'iat' => $now - 60,
            'jti' => '6ed6bdad-4a6f-4e4e-a2b9-8ebf6f354be1',
            'iss' => $issuer,
            'aud' => ['bridge-api'],
            'sub' => '8fb97efd-f1f8-4728-a8e7-84037d2bc688',
            'typ' => 'Bearer',
            'azp' => 'bridge-client',
            'acr' => 1,
            'realm_access' => ['roles' => $realmRoles],
            'resource_access' => ['account' => ['roles' => $accountRoles]],
            'scope' => 'openid profile email',
            'email_verified' => true,
            'preferred_username' => 'local-user',
            'clientHost' => '127.0.0.1',
            'clientAddress' => '127.0.0.1',
            'client_id' => 'bridge-client',
        ];

        return self::encodeSegment(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'test-key-id'])
            . '.' . self::encodeSegment([...$payload, ...$additionalPayloadClaims])
            . '.signature';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encodeSegment(array $data): string
    {
        return rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }
}
