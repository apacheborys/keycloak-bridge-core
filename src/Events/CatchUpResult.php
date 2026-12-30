<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;

final readonly class CatchUpResult
{
    public function __construct(
        private int $dispatched,
        private int $duplicates,
        private int $pages,
        private EventFeedCursor $cursor,
    ) {}

    public function getDispatched(): int
    {
        return $this->dispatched;
    }

    public function getDuplicates(): int
    {
        return $this->duplicates;
    }

    public function getPages(): int
    {
        return $this->pages;
    }

    public function getCursor(): EventFeedCursor
    {
        return $this->cursor;
    }

    /**
     * @return array{dispatched: int, duplicates: int, pages: int}
     */
    public function toCounts(): array
    {
        return ['dispatched' => $this->dispatched, 'duplicates' => $this->duplicates, 'pages' => $this->pages];
    }
}
