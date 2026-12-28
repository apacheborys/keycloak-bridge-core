<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Events;

use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakBridgeCore\Events\WebhookOutcome;
use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\Envelopes;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\RecordingDispatcher;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryCachePool;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryLogger;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureVerifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The cases of the Symfony bundle's KeycloakEventWebhookControllerTest (0.6.0), on the framework-free handler.
 */
final class WebhookRequestHandlerTest extends TestCase
{
    private RecordingDispatcher $dispatcher;
    private InMemoryLogger $logger;

    public function testDispatchesASignedEventAndAcknowledgesADuplicate(): void
    {
        $handler = $this->handler();
        $body = Envelopes::body();

        $first = $this->post($handler, $body);
        $second = $this->post($handler, $body);

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(['status' => 'dispatched'], $first->getBody());
        self::assertSame(200, $second->getStatusCode());
        self::assertSame(['status' => 'duplicate'], $second->getBody());
        self::assertCount(1, $this->dispatcher->events);
    }

    public function testTheHeaderNamesAreTheExtensionsOnes(): void
    {
        self::assertSame(WebhookSignatureVerifier::HEADER, WebhookRequestHandler::SIGNATURE_HEADER);
        self::assertSame('X-Keycloak-Event-Id', WebhookRequestHandler::EVENT_ID_HEADER);
    }

    public function testAcceptsThePreviousSecretDuringARotation(): void
    {
        $outcome = $this->post($this->handler(['new-secret-0123456789', Envelopes::SECRET]), Envelopes::body());

        self::assertSame(200, $outcome->getStatusCode());
    }

    public function testRefusesABadSignatureWith401AndItsReason(): void
    {
        $outcome = $this->post($this->handler(), Envelopes::body(), 'another-secret-0123456789');

        self::assertSame(401, $outcome->getStatusCode());
        self::assertSame(['error' => 'signature_mismatch'], $outcome->getBody());
        self::assertSame([], $this->dispatcher->events);
        self::assertSame(
            [[
                'level' => 'warning',
                'message' => 'Keycloak event refused: signature {reason}',
                'context' => ['reason' => 'mismatch'],
            ]],
            $this->logger->records,
        );
    }

    public function testRefusesAMissingSignature(): void
    {
        $outcome = $this->handler()->handle(null, static fn(): string => Envelopes::body(), null, null);

        self::assertSame(401, $outcome->getStatusCode());
        self::assertSame(['error' => 'signature_malformed'], $outcome->getBody());
    }

    public function testRefusesASignedBodyThatIsNotAnEnvelopeWith400(): void
    {
        $outcome = $this->post($this->handler(), '{"specversion":"2"}', eventId: 'e-7');

        self::assertSame(400, $outcome->getStatusCode());
        self::assertSame(['error' => 'malformed_envelope'], $outcome->getBody());
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame('Keycloak event refused: {error}', $this->logger->records[0]['message']);
        self::assertSame('Unsupported envelope specversion: 2', $this->logger->records[0]['context']['error'] ?? null);
        self::assertSame('e-7', $this->logger->records[0]['context']['event_id'] ?? null);
    }

    public function testRefusesBodiesOver64KiBWith413(): void
    {
        $over = $this->post($this->handler(), str_repeat('x', 65_537));
        $atTheLimit = $this->post($this->handler(), str_repeat('x', 65_536));

        self::assertSame(413, $over->getStatusCode());
        self::assertSame(['error' => 'too_large'], $over->getBody());
        self::assertSame(400, $atTheLimit->getStatusCode());

        // A body longer than its header says is still measured.
        self::assertSame(
            413,
            $this->post($this->handler(), str_repeat('x', 65_537), contentLength: '10')->getStatusCode(),
        );
    }

    public function testADeclaredLengthOverTheBoundIsRefusedWithoutReadingTheBody(): void
    {
        $read = false;
        $outcome = $this->handler()->handle('65537', static function () use (&$read): string {
            $read = true;

            return '{}';
        }, null, null);

        self::assertSame(413, $outcome->getStatusCode());
        self::assertSame(['error' => 'too_large'], $outcome->getBody());
        self::assertFalse($read);
        self::assertSame(400, $this->post($this->handler(), '{}', contentLength: '65536')->getStatusCode());
        self::assertSame(400, $this->post($this->handler(), '{}', contentLength: 'not a number')->getStatusCode());
    }

    public function testAnswers500WhenAHandlerFailsAndNeverLogsTheBody(): void
    {
        $dispatcher = new RecordingDispatcher();
        $dispatcher->failures = 1;

        $outcome = $this->post($this->handler(dispatcher: $dispatcher), Envelopes::body('e-9'), eventId: 'e-9');

        $logs = json_encode($this->logger->records, JSON_THROW_ON_ERROR);
        self::assertSame(500, $outcome->getStatusCode());
        self::assertSame(['error' => 'handler_failed'], $outcome->getBody());
        self::assertStringNotContainsString('specversion', $logs);
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertSame('Keycloak event handler failed: {class}', $this->logger->records[0]['message']);
        self::assertSame('RuntimeException', $this->logger->records[0]['context']['class'] ?? null);
        self::assertSame('e-9', $this->logger->records[0]['context']['event_id'] ?? null);
        self::assertArrayHasKey('exception', $this->logger->records[0]['context']);
    }

    public function testWorksWithoutALogger(): void
    {
        $handler = new WebhookRequestHandler(
            new WebhookSignatureVerifier(),
            [Envelopes::SECRET],
            new KeycloakEventHandler(new InMemoryCachePool(), new Psr14EventSink(new RecordingDispatcher())),
        );

        self::assertSame(401, $this->post($handler, Envelopes::body(), 'wrong-secret-0123456789')->getStatusCode());
        self::assertSame(400, $this->post($handler, '{}')->getStatusCode());

        $failing = new RecordingDispatcher();
        $failing->failures = 1;
        $handler = new WebhookRequestHandler(
            new WebhookSignatureVerifier(),
            [Envelopes::SECRET],
            new KeycloakEventHandler(new InMemoryCachePool(), new Psr14EventSink($failing)),
        );
        self::assertSame(500, $this->post($handler, Envelopes::body())->getStatusCode());
    }

    /**
     * The bundle's Config tree refuses these; an adapter without one gets the error when it wires the handler, not
     * a 500 on every delivery (which the extension would retry).
     *
     * @param list<string> $secrets
     */
    #[DataProvider('unusableSecrets')]
    public function testRefusesUnusableSecretsAtConstruction(array $secrets, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);
        $this->handler($secrets);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function unusableSecrets(): iterable
    {
        yield 'none' => [[], 'At least one webhook secret is required.'];
        yield 'an empty one' => [[Envelopes::SECRET, ''], 'A webhook secret cannot be empty.'];
    }

    /**
     * @param list<string> $secrets
     */
    private function handler(
        array $secrets = [Envelopes::SECRET],
        ?RecordingDispatcher $dispatcher = null,
    ): WebhookRequestHandler {
        $this->dispatcher = $dispatcher ?? new RecordingDispatcher();
        $this->logger = new InMemoryLogger();

        return new WebhookRequestHandler(
            new WebhookSignatureVerifier(),
            $secrets,
            new KeycloakEventHandler(new InMemoryCachePool(), new Psr14EventSink($this->dispatcher)),
            $this->logger,
        );
    }

    private function post(
        WebhookRequestHandler $handler,
        string $body,
        string $secret = Envelopes::SECRET,
        ?string $eventId = null,
        ?string $contentLength = null,
    ): WebhookOutcome {
        return $handler->handle(
            $contentLength ?? (string) strlen($body),
            static fn(): string => $body,
            Envelopes::signature($body, time(), $secret),
            $eventId,
        );
    }
}
