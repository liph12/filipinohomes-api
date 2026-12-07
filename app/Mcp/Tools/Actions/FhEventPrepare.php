<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\McpRole;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('fh_event_prepare')]
#[Title('Filipino Homes: save an event, or prepare a change to one')]
#[Description('Company events, for any event. Without event_id it saves a NEW event at once, not visible to the public yet and not taking sign-ups yet (title, place and starts_at are needed; the person adds its photo and makes it public on the website). A new event made here is a company event: it appears on the Filipino Homes events page. To create a new event, first ask the person, in one or two short messages, for whatever is missing of: the title, the date (with the year), the start time, the venue, how many days it runs (with each day\'s time and seats when more than one), the seats, the description (offer to write it from a few notes), a video link, and whether the sign-up form needs questions beyond name, email and mobile number (for each: its name, its kind, whether it is required, and a dropdown\'s choices). Never make up a date, a seat count or a question. Then repeat the event back, wait for their OK, and save it with ONE call. Then give the person the links from the answer: where to finish the event, and the public address, which people can open once the event is public. With an event_id it prepares a CHANGE to that event, with only the fields to change (the events tool with that event_id shows its days and sign-up questions): nothing changes until the person opens the link in the answer and presses the button on the Filipino Homes website, where they see each field before and after (including making it public and taking sign-ups), so do not ask for a confirmation in the chat. An event an agent made says who made it; where it appears can be changed only while the events tool says agents choose it. Times are wall clocks, YYYY-MM-DDTHH:MM, Manila unless the event has another time zone. It cannot delete an event, add photos to an existing one, pin the venue on the map or show who signed up. At most 10 new events a person a day.')]
final class FhEventPrepare extends EventPrepareTool
{
    protected function audience(): McpRole
    {
        return McpRole::Admin;
    }
}
