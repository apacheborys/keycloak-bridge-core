<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Events;

use Apacheborys\KeycloakBridgeCore\Events\EventHandling;
use Apacheborys\KeycloakBridgeCore\Events\EventSinkInterface;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\Envelopes;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\RecordingDispatcher;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryCachePool;
use Apacheborys\KeycloakPhpClient\Event\MalformedEnvelopeException;
use Apacheborys\KeycloakPhpClient\Event\UserCreated;
use Apacheborys\KeycloakPhpClient\Event\UserDeleted;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class KeycloakEventHandlerTest extends TestCase
{
    public function testDispatchesTheTypedEventOnceAndDropsDuplicates(): void
    {
        $dispatcher = new RecordingDispatcher();
        $handler = new KeycloakEventHandler(new InMemoryCachePool(), new Psr14EventSink($dispatcher));

        self::assertSame(EventHandling::Dispatched, $handler->handleBody(Envelopes::body('e-1')));
        self::assertSame(EventHandling::Duplicate, $handler->handleBody(Envelopes::body('e-1')));
        self::assertSame(EventHandling::Dispatched, $handler->handleBody(Envelopes::body('e-2', 'user.deleted')));

        self::assertCount(2, $dispatcher->events);
        self::assertInstanceOf(UserCreated::class, $dispatcher->events[0]);
        self::assertSame('e-1', $dispatcher->events[0]->getId());
        self::assertInstanceOf(UserDeleted::class, $dispatcher->events[1]);
    }

    public function testTheSameIdInAnotherRealmIsAnotherEvent(): void
    {
        $dispatcher = new RecordingDispatcher();
        $handler = new KeycloakEventHandler(new InMemoryCachePool(), new Psr14EventSink($dispatcher));

        $handler->handleBody(Envelopes::body('e-1', realm: 'a'));
        $handler->handleBody(Envelopes::body('e-1', realm: 'b'));
        $handler->handleBody(Envelopes::body('bc', realm: 'a'));
        $handler->handleBody(Envelopes::body('c', realm: 'ab'));

        self::assertCount(4, $dispatcher->events);
    }

    public function testAnEventWhoseListenerFailedIsDispatchedAgain(): void
    {
        $dispatcher = new RecordingDispatcher();
        $dispatcher->failures = 1;
        $handler = new KeycloakEventHandler(new InMemoryCachePool(), new Psr14EventSink($dispatcher));

        try {
            $handler->handleBody(Envelopes::body());
            self::fail('expected the listener failure');
        } catch (RuntimeException) {
        }

        self::assertSame(EventHandling::Dispatched, $handler->handleBody(Envelopes::body()));
        self::assertCount(1, $dispatcher->events);
    }

    public function testRemembersIdsForTheConfiguredTime(): void
    {
        $pool = new InMemoryCachePool();
        $handler = new KeycloakEventHandler($pool, new Psr14EventSink(new RecordingDispatcher()), 120);

        $handler->handleBody(Envelopes::body());

        self::assertCount(1, $pool->values);
        $key = (string) array_key_first($pool->values);
        // The key is kept from the bundle 0.6: ids remembered before an upgrade stay remembered.
        self::assertSame('keycloak_bridge.event.' . hash('sha256', "demo\0e-1"), $key);
        self::assertTrue($pool->getItem($key)->get());
        self::assertEqualsWithDelta(time() + 120, $pool->expiries[$key], 2);
    }

    public function testSendsEveryEventToTheSink(): void
    {
        $sink = new class implements EventSinkInterface {
            /** @var list<object> */
            public array $events = [];

            public function dispatch(object $event): void
            {
                $this->events[] = $event;
            }
        };
        $handler = new KeycloakEventHandler(new InMemoryCachePool(), $sink);

        $handler->handleBody(Envelopes::body());
        $handler->dispatch(new stdClass());

        self::assertCount(2, $sink->events);
        self::assertInstanceOf(UserCreated::class, $sink->events[0]);
        self::assertInstanceOf(stdClass::class, $sink->events[1]);
    }

    public function testTheDefaultTtlIsFourDays(): void
    {
        $pool = new InMemoryCachePool();
        new KeycloakEventHandler($pool, new Psr14EventSink(new RecordingDispatcher()))->handleBody(Envelopes::body());

        self::assertEqualsWithDelta(time() + 345_600, $pool->expiries[(string) array_key_first($pool->values)], 2);
    }

    public function testRefusesWhatIsNotAnEnvelope(): void
    {
        $this->expectException(MalformedEnvelopeException::class);
        new KeycloakEventHandler(
            new InMemoryCachePool(),
            new Psr14EventSink(new RecordingDispatcher()),
        )->handleBody('{"specversion":"1"}');
    }
}
