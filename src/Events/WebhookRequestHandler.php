<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use Apacheborys\KeycloakPhpClient\Event\EnvelopeException;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureException;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureVerifier;
use Closure;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The webhook route of keycloak-event-delivery's http transport (keycloak-cluster TDD-004 §4.9), without framework
 * types. Answers, which the extension maps: 200 dispatched or duplicate (delivered); 401 bad signature, 400 not an
 * envelope, 413 too large (dead); 500 a handler failed (retried later).
 */
final readonly class WebhookRequestHandler
{
    public const string SIGNATURE_HEADER = WebhookSignatureVerifier::HEADER;

    public const string EVENT_ID_HEADER = 'X-Keycloak-Event-Id';

    private const int MAX_BODY_BYTES = 65_536;

    /**
     * @param list<string> $secrets the current secret and, during a rotation, the previous one
     *
     * @throws InvalidArgumentException when no secret is given or one is empty: refused here, at wiring time,
     *                                  rather than on every request
     */
    public function __construct(
        private WebhookSignatureVerifier $verifier,
        private array $secrets,
        private KeycloakEventHandler $handler,
        private ?LoggerInterface $logger = null,
    ) {
        if ($secrets === []) {
            throw new InvalidArgumentException('At least one webhook secret is required.');
        }

        if (in_array('', $secrets, true)) {
            throw new InvalidArgumentException('A webhook secret cannot be empty.');
        }
    }

    /**
     * @param ?string $contentLength the request's Content-Length header
     * @param Closure(): string $readBody reads the body; not called when the declared length is over the bound
     * @param ?string $signature the request's SIGNATURE_HEADER header
     * @param ?string $eventId the request's EVENT_ID_HEADER header, for logs only
     */
    public function handle(
        ?string $contentLength,
        Closure $readBody,
        ?string $signature,
        ?string $eventId,
    ): WebhookOutcome {
        // A declared length over the bound is refused before the body is read.
        if ((int) ($contentLength ?? '0') > self::MAX_BODY_BYTES) {
            return new WebhookOutcome(413, ['error' => 'too_large']);
        }

        $body = $readBody();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return new WebhookOutcome(413, ['error' => 'too_large']);
        }

        try {
            $this->verifier->verify($body, $signature, $this->secrets);
        } catch (WebhookSignatureException $exception) {
            $this->logger?->warning('Keycloak event refused: signature {reason}', [
                'reason' => $exception->getReason()->value,
            ]);

            return new WebhookOutcome(401, ['error' => 'signature_' . $exception->getReason()->value]);
        }

        try {
            $handling = $this->handler->handleBody($body);
        } catch (EnvelopeException $exception) {
            $this->logger?->warning('Keycloak event refused: {error}', [
                'error' => $exception->getMessage(),
                'event_id' => $eventId,
            ]);

            return new WebhookOutcome(400, ['error' => 'malformed_envelope']);
        } catch (Throwable $exception) {
            // The body is never logged: it is signed, but the handler's failure is what matters here.
            $this->logger?->error('Keycloak event handler failed: {class}', [
                'class' => $exception::class,
                'event_id' => $eventId,
                'exception' => $exception,
            ]);

            return new WebhookOutcome(500, ['error' => 'handler_failed']);
        }

        return new WebhookOutcome(200, ['status' => $handling->value]);
    }
}
