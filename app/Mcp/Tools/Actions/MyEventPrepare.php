<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\McpRole;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_event_prepare')]
#[Title('My events: save an event, or prepare a change to one of mine')]
#[Description('The person\'s own company events. Without event_id it saves a NEW event at once, hidden from the public site and closed to registrations (title, place and starts_at are needed; the person adds its photo and publishes it on the website). To create a new event, first ask the person, in one or two short messages, for whatever is missing of: the title, the date (with the year), the start time, the venue, how many days it runs (with each day\'s time and seats when more than one), the seats, the description (offer to write it from a few notes), a video link, and whether the sign-up form needs questions beyond name, email and mobile number (for each: its name, its kind, whether it is required, and a dropdown\'s choices). Never make up a date, a seat count or a question. Then repeat the event back, wait for their OK, and save it with ONE call. Then give the person both links from the answer: where to finish the event, and the public page\'s address (it says not found until the event is published). With an event_id of an event THEY created it prepares a CHANGE to it, with only the fields to change (the events tool with that event_id shows its days and sign-up questions): nothing changes until the person opens the link in the answer and presses the button on the Filipino Homes website, where they see each field before and after (including showing it on the public site and accepting registrations), so do not ask for a confirmation in the chat. Someone else\'s event answers as if there were no such event. Times are wall clocks, YYYY-MM-DDTHH:MM, Manila unless the event has another time zone. It cannot delete an event, add photos to an existing one, pin the venue on the map or show who signed up. At most 10 new events a person a day.')]
final class MyEventPrepare extends EventPrepareTool
{
    protected function audience(): McpRole
    {
        return McpRole::Agent;
    }
}
