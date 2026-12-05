<?php

namespace App\Services\McpListingQuality;

use App\Mcp\Support\McpRole;

/**
 * Whose listings a quality call may read, fixed by the server before the reader is asked anything: an agent's scope is
 * their own agent id, a team leader's is the members of a team they lead (or one of them), and an admin's is the whole
 * company, narrowed on request to an office region, a team or one agent. Nothing a caller sends can widen it: the
 * reader only ever asks for listings of these agents.
 */
final class QualityScope
{
    /**
     * @param  list<int>|null  $agentIds  the agents whose listings may be read; null is every agent (the company, or an office region)
     * @param  int|null  $viewerAgentId  the asking person's own agent id (their own listings get an edit link)
     * @param  int|null  $teamId  the team asked about (a team leader's team, or an admin's filter)
     * @param  string|null  $officeRegion  an office region key or "unassigned" (an admin's filter)
     * @param  bool  $own  the person's own listings, whatever their role (an agent's, or a team leader's as an agent)
     * @param  int|null  $agentId  the one agent asked about, when one was named
     */
    public function __construct(
        public readonly ?array $agentIds,
        public readonly McpRole $role,
        public readonly ?int $viewerAgentId = null,
        public readonly ?int $teamId = null,
        public readonly ?string $officeRegion = null,
        public readonly bool $own = false,
        public readonly ?int $agentId = null,
    ) {}

    /** Whether each row names its agent: everything but a person's own listings. */
    public function namesAgents(): bool
    {
        return ! $this->own;
    }

    /** Whether this is a team leader's view of their team. */
    public function forTeamLeader(): bool
    {
        return ! $this->own && $this->role === McpRole::TeamLeader;
    }
}
