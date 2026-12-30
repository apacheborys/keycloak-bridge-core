<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub\Job;

use DateTimeImmutable;
use Override;
use Psr\Clock\ClockInterface;

final class FixedClock implements ClockInterface
{
    public function __construct(public DateTimeImmutable $now = new DateTimeImmutable('@1767225600')) {}

    #[Override]
    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
