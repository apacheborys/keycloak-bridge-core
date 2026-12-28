<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

use Override;
use Psr\EventDispatcher\EventDispatcherInterface;

final readonly class Psr14EventSink implements EventSinkInterface
{
    public function __construct(private EventDispatcherInterface $dispatcher) {}

    #[Override]
    public function dispatch(object $event): void
    {
        $this->dispatcher->dispatch($event);
    }
}
