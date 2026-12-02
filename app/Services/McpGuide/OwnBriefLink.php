<?php

namespace App\Services\McpGuide;

use App\Models\Agent;
use App\Models\BriefLink;
use App\Models\User;

/**
 * A person's own Buyers & Sellers Link, as the guide for agents and team leaders (AgentKnowledge, topic "links") tells
 * it: whether they have one yet, its address and whether it works. It is here, outside app/Mcp, because a query does
 * not belong in a tool (the fence test reads app/Mcp for them).
 *
 * It only READS. A link is made by its owner opening the Buyers & Sellers Link page of the website (the page's own
 * request, BriefLinkController::myLink); asking the guide about it never makes one, and there is deliberately no way
 * to here: no create, no update, not even a touch. A person who has none is told so.
 *
 * Which link is theirs is found the way the page finds it: the one made for their account, else the one made for
 * their agent row before links had owners. Only the two columns the answer needs are read. The link's internal code
 * (what the public forms post to) is never read.
 */
final class OwnBriefLink
{
    /**
     * @return array{slug: string, active: bool}|null null when this person has no link yet
     */
    public static function of(User $user): ?array
    {
        $link = BriefLink::query()->where('user_id', $user->id)->first(['slug', 'is_active']);

        if ($link === null) {
            $agentId = Agent::query()->where('user_id', $user->id)->value('id');
            $link = $agentId === null ? null : BriefLink::query()->where('agent_id', $agentId)->first(['slug', 'is_active']);
        }

        return $link === null ? null : ['slug' => (string) $link->slug, 'active' => (bool) $link->is_active];
    }
}
