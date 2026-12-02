<?php

namespace App\Services\McpListings;

use App\Mcp\Support\McpRole;

/**
 * Whose listings a call may read, fixed by the server before the reader is asked anything: the agents whose listings
 * these are, and who is asking. An agent's scope is their own agent id; a team leader's is the members of a team they
 * lead (or one of them). Nothing a caller sends can widen it: the reader only ever asks for listings of these agents.
 */
final class ListingScope
{
    /**
     * @param  list<int>  $agentIds  the agents whose listings may be read
     * @param  int|null  $viewerAgentId  the asking person's own agent id (their own listings get an edit link)
     * @param  int|null  $teamId  the team asked about, for a team leader; null for a person's own listings
     */
    public function __construct(
        public readonly array $agentIds,
        public readonly McpRole $role,
        public readonly ?int $viewerAgentId,
        public readonly ?int $teamId = null,
    ) {}

    /** Whether this is a team's listings (each row then names its agent). */
    public function forTeam(): bool
    {
        return $this->teamId !== null;
    }
}
