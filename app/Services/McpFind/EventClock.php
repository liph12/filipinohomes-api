<?php

namespace App\Services\McpFind;

use App\Models\CompanyEvent;
use App\Services\Reports\Executive\ReportRange;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * When a company event is, as the people it is for read it. An event is stored in UTC and edited as a wall
 * clock in its own time zone (CompanyEvent), so 9:00 in the morning at the venue is what an answer has to say,
 * not the hour that happens to be stored. Both admin tools that name an event (fh_find and fh_today) say it
 * this way, which is why it is one place.
 */
final class EventClock
{
    /** The moment as ISO-8601 in the event's own zone, or null when there is none (an event with no end). */
    public static function iso(CompanyEvent $event, ?Carbon $moment): ?string
    {
        return $moment?->copy()->setTimezone(self::zone((string) $event->timezone))->toIso8601String();
    }

    /** The event's zone; Manila's when it names one PHP does not know (the company's own, and the default). */
    private static function zone(string $name): string
    {
        try {
            Carbon::now($name);

            return $name;
        } catch (Throwable) {
            return ReportRange::TZ;
        }
    }
}
