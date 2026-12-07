<?php

namespace App\Mcp\Tools\Agent;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Tools\Kinds\EventsTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_events')]
#[Title('My events')]
#[Description('The company events YOU created (not deleted): id, title, place, start and end (Manila), how many days it runs, whether it is shown on the public site and accepting registrations, seats, how many signed up, its video (the provider), how many extra sign-up questions it has, whether it has its cover photo (with the link to add or change it), and its public page (which follows where it appears). Each event says where it appears (appears_on), and the answer opens with your_events_setup: whether the person can add an event yet (they need their own page), their page, and whether they choose where events appear. Upcoming first (an event is over once its end, or with none the start of its last day, is behind us). Each event\'s id is what a change to it is prepared against. With an event_id it opens that one event in full: each day with its start, seats and sign-ups, whether the venue is pinned and the sign-up questions with their keys. Read-only.')]
final class MyEvents extends EventsTool
{
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }
}
