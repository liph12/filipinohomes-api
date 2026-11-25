<?php

namespace App\Services\ListingDrafts;

use App\Mcp\Support\McpRole;
use App\Models\Agent;
use App\Models\McpConnection;
use App\Models\User;
use App\Services\McpOAuth\OAuthClients;

/**
 * Who a prepared listing can belong to: whoever the website lets create a listing, which is an active agent
 * (a team leader is one) or an admin, and in both cases someone with an agent row, because the listing the
 * draft becomes is made under it.
 */
final class DraftOwner
{
    /** The agent row a prepared listing is kept under for this person, or null when they cannot have one. */
    public static function agent(User $user): ?Agent
    {
        $agent = $user->agent;

        if ($agent === null) {
            return null;
        }

        return match ($user->role?->name) {
            'admin' => $agent,
            'agent' => $agent->status === 'active' ? $agent : null,
            default => null,
        };
    }

    /**
     * Whether the tools are open to this person right now: the switch allows their role, they can own one, and the AI
     * asking is Claude (or no AI at all: a key, or the website's own status).
     */
    public static function mayPrepare(User $user, McpRole $role): bool
    {
        return DraftSwitch::allows($role) && self::agent($user) !== null && self::askedByClaude();
    }

    /**
     * Prepared listings are Claude's until ChatGPT has a decision of its own: a person who signed in through another AI
     * is not offered them. The connection is the one AuthenticateMcpKey put on this request, if there is one.
     */
    private static function askedByClaude(): bool
    {
        $connection = request()->attributes->get('mcp.connection');

        return ! $connection instanceof McpConnection || OAuthClients::providerOf($connection->client_id) === OAuthClients::PROVIDER_CLAUDE;
    }
}
