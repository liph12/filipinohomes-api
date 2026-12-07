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
#[Description('The company events (not deleted): id, title, place, start and end (Manila), how many days it runs, whether it is shown on the public site and accepting registrations, seats, how many signed up, its video (the provider), how many extra sign-up questions it has, whether it has its cover photo (with the link to add or change it), and its public page (which follows where it appears). Each event says where it appears (appears_on), and an event an agent made says who made it (made_by). Upcoming first (an event is over once its end, or with none the start of its last day, is behind us). Each event\'s id is what a change to it is prepared against. With an event_id it opens that one event in full: each day with its start, seats and sign-ups, whether the venue is pinned and the sign-up questions with their keys. Read-only.')]
final class FhEvents extends EventsTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }
}
