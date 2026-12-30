<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Events;

/**
 * A lock taken by one run. It releases only itself: after its TTL expired, a lock taken by the next run stays.
 */
interface JobLeaseInterface
{
    public function release(): void;
}
