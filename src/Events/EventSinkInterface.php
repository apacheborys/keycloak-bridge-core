<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

/**
 * Where KeycloakEventHandler sends events: a PSR-14 dispatcher, or an adapter's own dispatcher or message bus.
 * An exception thrown here means "not handled": the event is not remembered and is dispatched again on the next
 * delivery.
 */
interface EventSinkInterface
{
    public function dispatch(object $event): void;
}
