<?php

namespace App\Mcp\Tools;

use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\McpRole;
use App\Models\User;

/**
 * A tool that reports FH's numbers. It belongs to one role (policy()->role()) and is listed only for
 * that role, and for a role that covers it: a team leader is an agent too. What that role may ask for
 * is the policy's (McpPolicy), so the tools are the same code for an admin, a team leader and an agent.
 */
abstract class ReportTool extends FhTool
{
    abstract protected function policy(): McpPolicy;

    /** A tool may narrow this (parent::open() and something more), never widen it: a report tool is for its role. */
    protected function open(User $user, McpRole $role): bool
    {
        return $role->covers($this->policy()->role());
    }
}
