<?php

namespace App\Mcp\Tools\Write;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('fh_create_event')]
#[Title('Filipino Homes: create a company event')]
#[Description('Creates a company event, exactly like the dashboard\'s New event form: title, place and start are required; end, description, seats, "show on the public site" (default yes) and "accept registrations" (default yes) are optional. Times are Manila wall clocks, YYYY-MM-DDTHH:MM. Before calling it, repeat the details to the person and get their OK. Photos are added in the dashboard afterwards.')]
final class FhCreateEvent extends CreateEventTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }
}
