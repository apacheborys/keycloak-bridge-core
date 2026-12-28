<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;

/** Where the catch-up (EventsCatchUp) keeps its place between runs. It must survive deploys. */
interface CatchUpCursorStoreInterface
{
    public function load(string $realm): ?EventFeedCursor;

    public function save(string $realm, EventFeedCursor $cursor): void;
}
