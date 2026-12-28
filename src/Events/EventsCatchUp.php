<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Event\EventFeedUnsupportedException;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEventFeed;
use InvalidArgumentException;

/**
 * Reads the events Keycloak stored for a realm since the saved cursor and handles them (keycloak-cluster ADR 0015).
 * The cursor is saved only once a page's events are handled: a crash replays them, it does not lose them.
 */
final readonly class EventsCatchUp
{
    public function __construct(
        private KeycloakEventFeed $feed,
        private CatchUpCursorStoreInterface $cursors,
        private KeycloakEventHandler $handler,
    ) {}

    /**
     * Null when none is stored: the first run, or its store was emptied.
     */
    public function storedCursor(string $realm): ?EventFeedCursor
    {
        return $this->cursors->load($realm);
    }

    /**
     * @param int $maxPages stop after this many reads; 0 reads all
     *
     * @throws EventFeedUnsupportedException when the realm does not store events
     */
    public function run(string $realm, EventFeedCursor $from, int $maxPages = 0): CatchUpResult
    {
        if ($maxPages < 0) {
            throw new InvalidArgumentException('The page limit cannot be negative.');
        }

        $cursor = $from;
        $dispatched = 0;
        $duplicates = 0;
        $pages = 0;
        do {
            $page = $this->feed->read($realm, $cursor);
            foreach ($page->getEvents() as $event) {
                $this->handler->handle($event) === EventHandling::Dispatched ? ++$dispatched : ++$duplicates;
            }

            $cursor = $page->getCursor();
            $this->cursors->save($realm, $cursor);
            ++$pages;
        } while ($page->hasMore() && ($maxPages === 0 || $pages < $maxPages));

        return new CatchUpResult($dispatched, $duplicates, $pages, $cursor);
    }
}
