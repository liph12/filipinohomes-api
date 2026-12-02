<?php

namespace App\Mcp\Tools\Write;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_create_event')]
#[Title('My events: create an event')]
#[Description('Creates a company event, exactly like the dashboard\'s New event form: title, place and start are required; end, description, seats, "show on the public site" (default yes) and "accept registrations" (default yes) are optional. Times are Manila wall clocks, YYYY-MM-DDTHH:MM. Before calling it, repeat the details to the person and get their OK. Also ask for a cover photo, which can be done two ways: a public https link straight to the image (send it as cover_photo_url), or, when the photo is only on their device, the add_cover_photo link from the answer, which opens the event in their dashboard to upload it (a photo pasted in the chat cannot be sent to this tool). It is yours: you can edit it later; only an admin can delete it.')]
final class MyCreateEvent extends CreateEventTool
{
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }
}
