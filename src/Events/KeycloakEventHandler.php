<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use Apacheborys\KeycloakPhpClient\Event\EnvelopeException;
use Apacheborys\KeycloakPhpClient\Event\EnvelopeParser;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEvent;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Parses, deduplicates and dispatches Keycloak events: the one path for the webhook route, the catch-up, and
 * consumers of SQS or Pub/Sub that the application runs itself (keycloak-cluster TDD-004 §4.9).
 *
 * An event is dispatched as the client's typed object (UserCreated, UserUpdated, …) to the sink: a PSR-14
 * dispatcher (Psr14EventSink), or an adapter's own dispatcher or bus. An id is remembered only after its
 * dispatch returned, so an event whose handler failed is dispatched again on the next delivery. Handlers must be
 * idempotent all the same: the dedupe pool can be cleared, and two deliveries can race.
 */
final readonly class KeycloakEventHandler
{
    public const int DEFAULT_DEDUPE_TTL = 345_600;

    private const string KEY_PREFIX = 'keycloak_bridge.event.';

    private EnvelopeParser $parser;

    public function __construct(
        private CacheItemPoolInterface $dedupePool,
        private EventSinkInterface $sink,
        private int $dedupeTtl = self::DEFAULT_DEDUPE_TTL,
    ) {
        $this->parser = new EnvelopeParser();
    }

    /**
     * @throws EnvelopeException when the body is not an envelope this version reads
     */
    public function handleBody(string $body): EventHandling
    {
        return $this->handle($this->parser->parse($body));
    }

    public function handle(KeycloakEvent $event): EventHandling
    {
        $key = self::KEY_PREFIX . hash('sha256', $event->getRealm() . "\0" . $event->getId());
        $item = $this->dedupePool->getItem($key);
        if ($item->isHit()) {
            return EventHandling::Duplicate;
        }

        $this->dispatch($event);

        $item->set(true);
        $item->expiresAfter($this->dedupeTtl);
        $this->dedupePool->save($item);

        return EventHandling::Dispatched;
    }

    /**
     * Without deduplication: for the bridge's own events, such as reconcile results.
     */
    public function dispatch(object $event): void
    {
        $this->sink->dispatch($event);
    }
}
