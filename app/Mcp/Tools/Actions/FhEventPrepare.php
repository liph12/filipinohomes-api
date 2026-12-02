<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\McpRole;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('fh_event_prepare')]
#[Title('Filipino Homes: save an event, or prepare a change to one')]
#[Description('Company events, for any event. Without event_id it saves a NEW event at once, hidden from the public site and closed to registrations (title, place and starts_at are needed; the person adds its photo and publishes it on the website). With an event_id it prepares a CHANGE to that event, with only the fields to change: nothing changes until the person opens the link in the answer and presses the button on the Filipino Homes website, where they see each field before and after (including showing it on the public site and accepting registrations). Times are wall clocks, YYYY-MM-DDTHH:MM, Manila unless the event has another time zone. It cannot delete an event, add photos to an existing one or show who signed up. At most 10 new events a person a day.')]
final class FhEventPrepare extends EventPrepareTool
{
    protected function audience(): McpRole
    {
        return McpRole::Admin;
    }
}
