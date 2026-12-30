<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub\Job;

use Apacheborys\KeycloakBridgeCore\Events\JobLeaseInterface;
use Override;

final readonly class InMemoryJobLease implements JobLeaseInterface
{
    public function __construct(
        private InMemoryJobLock $lock,
        private string $name,
        private int $token,
    ) {}

    #[Override]
    public function release(): void
    {
        $this->lock->releaseIfOwner($this->name, $this->token);
    }
}
