<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

/**
 * What one run of PasswordForwarder::sendPending() did.
 */
final readonly class ForwardRunResult
{
    public function __construct(
        public int $sent = 0,
        public int $gone = 0,
        public int $rejected = 0,
        public int $retrying = 0,
        public int $givenUp = 0,
        public int $superseded = 0,
    ) {}

    /**
     * @return array<string, int> for JobRunner's status
     */
    public function toCounts(): array
    {
        return [
            'sent' => $this->sent,
            'gone' => $this->gone,
            'rejected' => $this->rejected,
            'retrying' => $this->retrying,
            'given_up' => $this->givenUp,
            'superseded' => $this->superseded,
        ];
    }
}
