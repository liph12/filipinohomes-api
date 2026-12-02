<?php

namespace App\Services\AiActions;

use App\Models\Agent;

/**
 * An agent as a status change needs to know them, read once (AgentStatusReader::facts): who they are, the status they
 * have, whether they are in the deleted view of the Agents page, whether they are an admin (whom a status does not switch
 * off), and, when "deactivated" is not allowed for them yet, why.
 */
final class AgentStatusFacts
{
    public function __construct(
        public readonly Agent $agent,
        public readonly string $name,
        public readonly string $status,
        public readonly bool $removed,
        public readonly bool $isAdmin,
        public readonly ?string $deactivationBlock,
    ) {}

    public function id(): int
    {
        return (int) $this->agent->id;
    }

    public function userId(): ?int
    {
        return $this->agent->user_id === null ? null : (int) $this->agent->user_id;
    }
}
