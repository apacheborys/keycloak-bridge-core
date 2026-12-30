<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Events;

use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\Envelopes;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\InMemoryCursorStore;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\InMemoryEventStore;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\Event\RecordingDispatcher;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryCachePool;
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Event\EventFeedUnsupportedException;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEventFeed;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The loop of the Symfony bundle's EventsCatchUpCommand (0.6.0); its tests' cases that are not about options.
 */
final class EventsCatchUpTest extends TestCase
{
    private const int T = 1_798_279_200_000;

    private InMemoryEventStore $store;
    private InMemoryCursorStore $cursors;
    private RecordingDispatcher $dispatcher;
    private KeycloakEventHandler $handler;

    protected function setUp(): void
    {
        $this->store = new InMemoryEventStore();
        $this->cursors = new InMemoryCursorStore();
        $this->dispatcher = new RecordingDispatcher();
        $this->handler = new KeycloakEventHandler(new InMemoryCachePool(), new Psr14EventSink($this->dispatcher));
    }

    public function testHasNoCursorBeforeTheFirstRun(): void
    {
        self::assertNull($this->catchUp()->storedCursor('demo'));
        self::assertSame(0, $this->cursors->saves);
    }

    public function testReadsFromTheStartDispatchesAndStoresTheCursor(): void
    {
        $this->store->add('e1', self::T);
        $this->store->add('e2', self::T + 10);
        $this->store->add('login', self::T + 20, 'LOGIN');
        $catchUp = $this->catchUp();

        $result = $catchUp->run('demo', EventFeedCursor::fromTheStart());

        self::assertSame(2, $result->getDispatched());
        self::assertSame(0, $result->getDuplicates());
        self::assertSame(1, $result->getPages());
        self::assertSame(['dispatched' => 2, 'duplicates' => 0, 'pages' => 1], $result->toCounts());
        self::assertCount(2, $this->dispatcher->events);
        self::assertSame(self::T + 20, $this->cursors->cursors['demo']->getTimeMs());
        self::assertEquals($this->cursors->cursors['demo'], $result->getCursor());
        self::assertEquals($result->getCursor(), $catchUp->storedCursor('demo'));

        // Next run: nothing new.
        $next = $catchUp->run('demo', $result->getCursor());
        self::assertSame([0, 0], [$next->getDispatched(), $next->getDuplicates()]);
    }

    public function testDropsEventsAlreadyReceivedByPush(): void
    {
        $this->handler->handleBody(Envelopes::body('e1'));
        $this->store->add('e1', self::T);
        $this->store->add('e2', self::T + 10);

        $result = $this->catchUp()->run('demo', EventFeedCursor::fromTheStart());

        self::assertSame([1, 1], [$result->getDispatched(), $result->getDuplicates()]);
    }

    public function testStartsAtTheGivenTime(): void
    {
        $this->store->add('old', self::T - 1_000);
        $this->store->add('new', self::T + 120_000);

        $result = $this->catchUp()->run('demo', EventFeedCursor::since(new DateTimeImmutable('2026-12-26T10:01:00Z')));

        self::assertCount(1, $this->dispatcher->events);
        self::assertSame(self::T + 120_000, $result->getCursor()->getTimeMs());
    }

    public function testReadsAllPagesUnlessToldToStop(): void
    {
        // A read stops once it has 500 new events, at the end of a Keycloak page (100).
        for ($i = 0; $i < 2_500; ++$i) {
            $this->store->add('e' . $i, self::T + $i);
        }

        $catchUp = $this->catchUp(new KeycloakEventFeed($this->store, 0));

        $first = $catchUp->run('demo', EventFeedCursor::fromTheStart(), 1);
        self::assertSame(1, $first->getPages());
        self::assertSame(1, $this->cursors->saves);
        self::assertCount(500, $this->dispatcher->events);

        $second = $catchUp->run('demo', $first->getCursor(), 2);
        self::assertSame(2, $second->getPages());
        self::assertSame(3, $this->cursors->saves);
        self::assertGreaterThanOrEqual(1_500, count($this->dispatcher->events));
        self::assertLessThan(2_500, count($this->dispatcher->events));

        $catchUp->run('demo', $second->getCursor());
        self::assertCount(2_500, $this->dispatcher->events);
        self::assertGreaterThan(4, $this->cursors->saves);
    }

    public function testKeepsOneCursorPerRealm(): void
    {
        $this->catchUp()->run('other', EventFeedCursor::since(new DateTimeImmutable()));

        self::assertArrayHasKey('other', $this->cursors->cursors);
        self::assertArrayNotHasKey('demo', $this->cursors->cursors);
    }

    public function testRefusesANegativePageLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->catchUp()->run('demo', EventFeedCursor::fromTheStart(), -1);
    }

    public function testAnOlderKeycloakIsReportedAsUnsupported(): void
    {
        $this->store->failure = new KeycloakTransportException(new KeycloakErrorContext('GET', '/x', 400));

        $this->expectException(EventFeedUnsupportedException::class);
        $this->catchUp()->run('demo', EventFeedCursor::fromTheStart());
    }

    private function catchUp(?KeycloakEventFeed $feed = null): EventsCatchUp
    {
        return new EventsCatchUp($feed ?? new KeycloakEventFeed($this->store), $this->cursors, $this->handler);
    }
}
