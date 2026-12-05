<?php

namespace App\Services\Events;

use App\Models\CompanyEvent;
use App\Models\CompanyEventRegistration;
use Illuminate\Support\Collection;

/**
 * How many people have signed up, day by day, and how often each extra question was answered. Read-only, and made for a
 * list: the taken seats of any number of events are worked out with one or two queries, not one for each event.
 *
 * A sign-up counts on every day it chose (`days`); a row from before that column (null) counts on every day. An event
 * of one day is just its number of sign-ups, and for those no row is read at all.
 */
final class EventSeats
{
    /**
     * @param  iterable<CompanyEvent>  $events
     * @return array<int, list<int>> for each event id, the number of sign-ups of each day (day 1 first)
     */
    public static function takenByDay(iterable $events): array
    {
        $events = Collection::make($events)->values();

        if ($events->isEmpty()) {
            return [];
        }

        $totals = CompanyEventRegistration::query()
            ->whereIn('company_event_id', $events->pluck('id')->all())
            ->selectRaw('company_event_id, count(*) as total')
            ->groupBy('company_event_id')
            ->pluck('total', 'company_event_id');

        $several = $events->filter(fn (CompanyEvent $event): bool => $event->dayCount() > 1)->pluck('id')->all();
        $chosen = $several === []
            ? Collection::make()
            : CompanyEventRegistration::query()->whereIn('company_event_id', $several)->get(['company_event_id', 'days'])->groupBy('company_event_id');

        $taken = [];

        foreach ($events as $event) {
            $days = $event->dayCount();

            if ($days === 1) {
                $taken[$event->id] = [(int) ($totals[$event->id] ?? 0)];

                continue;
            }

            $counts = self::countDays($chosen->get($event->id, []), $days);

            $taken[$event->id] = $counts;
        }

        return $taken;
    }

    /**
     * The sign-ups of each day of an event that runs this many days, from the sign-ups themselves.
     *
     * @param  iterable<CompanyEventRegistration>  $registrations
     * @return list<int> day 1 first
     */
    public static function countDays(iterable $registrations, int $days): array
    {
        $counts = array_fill(0, max(1, $days), 0);

        foreach ($registrations as $registration) {
            $chosen = $registration->days;

            foreach (array_keys($counts) as $index) {
                if ($chosen === null || in_array($index + 1, (array) $chosen, true)) {
                    $counts[$index]++;
                }
            }
        }

        return $counts;
    }

    /**
     * How many sign-ups of an event answered each of its questions (active or retired), by key. An answer counts when it
     * is there: a question left empty, or a box left unticked, is not stored and is not counted.
     *
     * @return array<string, int>
     */
    public static function answerCounts(CompanyEvent $event): array
    {
        $counts = [];

        foreach ($event->registrations()->whereNotNull('answers')->get(['id', 'answers']) as $registration) {
            foreach (array_keys((array) $registration->answers) as $key) {
                $counts[(string) $key] = ($counts[(string) $key] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
