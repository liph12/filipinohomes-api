<?php

namespace App\Services\AiActions;

/**
 * A reactivation request as a decision on it needs to know it, read once (ReactivationReader::facts): the request and what
 * the agent wrote, and the agent as they are now (their status, whether they are in the deleted view of the Agents page,
 * and no contact detail: only whether the account has an email the approval can go to).
 */
final class ReactivationFacts
{
    public function __construct(
        public readonly int $requestId,
        public readonly string $requestStatus,
        public readonly string $reason,
        public readonly int $agentId,
        public readonly string $agentName,
        /** Null when the agent's row is gone. */
        public readonly ?string $agentStatus,
        public readonly bool $removed,
        public readonly ?int $userId,
    ) {}

    /** Whether nobody has decided it yet. */
    public function isWaiting(): bool
    {
        return $this->requestStatus === 'pending';
    }
}
