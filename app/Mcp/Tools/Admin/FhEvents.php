<?php

namespace App\Mcp\Tools\Admin;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Tools\Kinds\EventsTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('fh_events')]
#[Title('Filipino Homes: company events')]
#[Description('The company events (not deleted): id, title, place, start and end (Manila), whether it is shown on the public site and accepting registrations, seats, how many signed up, whether it has its cover photo (with the link to add or change it), and its public page. Upcoming first. Each event\'s id is what a change to it is prepared against. Read-only.')]
final class FhEvents extends EventsTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }
}
