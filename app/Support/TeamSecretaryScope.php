<?php

namespace App\Support;

/**
 * What one team secretary may see: their team and its agents, read fresh from the database for this request.
 * Agents are the team's active members whose profile has not been removed.
 */
final class TeamSecretaryScope
{
    /**
     * @param  list<int>  $agentIds  agents.id of every member
     * @param  list<int>  $agentUserIds  users.id of the same members
     */
    public function __construct(
        public readonly int $secretaryUserId,
        public readonly int $teamId,
        public readonly string $teamName,
        public readonly array $agentIds,
        public readonly array $agentUserIds,
    ) {
    }

    public function hasAgent(int $agentId): bool
    {
        return in_array($agentId, $this->agentIds, true);
    }

    public function hasAgentUser(int $userId): bool
    {
        return in_array($userId, $this->agentUserIds, true);
    }
}
