<?php

namespace App\Mcp\Tools\Write;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_update_event')]
#[Title('My events: edit one of my events')]
#[Description('Edits one of YOUR company events (ones you created), like the dashboard\'s Edit event form: give its id (from my_events) and only the fields to change — title, place, start, end, description, seats, "show on the public site", "accept registrations". Times are Manila wall clocks, YYYY-MM-DDTHH:MM; send ends_at as null to clear the end, capacity as null for unlimited seats. It cannot delete an event or edit anyone else\'s. Before calling it, tell the person what will change and get their OK.')]
final class MyUpdateEvent extends UpdateEventTool
{
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }
}
