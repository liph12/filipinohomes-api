<?php

namespace App\Services\Events;

use App\Mcp\Support\ClientText;
use App\Models\CompanyEvent;

/**
 * What Claude is told of an event's days, video and sign-up questions: the wording the events tools and the answers of
 * the event tools share, so the same event reads the same wherever it comes up. Read-only.
 *
 * It is worded for what the server's output keeps: seat numbers come as "Day 1: 63 seats" text, never as a bare list of
 * numbers; a video as the provider it is on, never the link (a link is for the person's browser); the sign-up questions as
 * a list of what each is, never keyed by the question's key, since a key can be made of a word the output filter
 * removes where it finds it as a name (phone, email, token).
 */
final class EventSummary
{
    /** The most choices of a dropdown that are listed (the rest are counted). */
    private const CHOICES_LISTED = 10;

    /**
     * One line for each day of an event that runs more than one: when it starts (the event's own clock) and its seats,
     * and how many signed up when that is known. Nothing for an event of one day: its start and seats are in the event itself.
     *
     * @param  list<int>|null  $taken  the sign-ups of each day (day 1 first)
     * @return list<string>
     */
    public static function days(CompanyEvent $event, ?array $taken = null): array
    {
        if ($event->dayCount() === 1) {
            return [];
        }

        $tz = $event->timezone ?: 'Asia/Manila';
        $lines = [];

        foreach (range(1, $event->dayCount()) as $day) {
            $seats = $event->seatLimit($day);
            $line = 'Day '.$day.': '.$event->dayStart($day)?->clone()->setTimezone($tz)->format('Y-m-d H:i').', '.($seats === null ? 'no seat limit' : $seats.($seats === 1 ? ' seat' : ' seats'));

            if ($taken !== null) {
                $line .= ', '.(int) ($taken[$day - 1] ?? 0).' signed up';
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /** The video as the provider it is on ("a YouTube video"), null when there is none. */
    public static function video(CompanyEvent $event): ?string
    {
        $url = EventVideo::clean($event->video_url);

        return $url === null ? null : 'a '.(EventVideo::provider($url) ?? 'video').' video';
    }

    public static function venuePinned(CompanyEvent $event): bool
    {
        return $event->place_lat !== null && $event->place_lng !== null;
    }

    /**
     * The sign-up questions after name, email and mobile number, in a box that says they were written by an agent (a
     * question's name and choices are text somebody typed). The `key` is what a change sends back to keep the question
     * and its answers when it renames it. Null when the form asks nothing more.
     *
     * @return array{note: string, questions: list<array<string, mixed>>}|null
     */
    public static function questions(CompanyEvent $event): ?array
    {
        $fields = RegistrationFields::stored($event->registration_fields);

        if ($fields === []) {
            return null;
        }

        return [
            'note' => ClientText::note('an agent'),
            'questions' => array_map(function (array $field): array {
                $choices = $field['options'] ?? [];

                return array_filter([
                    'key' => $field['key'],
                    'label' => ClientText::fence($field['label'], RegistrationFields::MAX_LABEL, 'an agent')['text'] ?? '',
                    'kind' => RegistrationFields::TYPE_NAMES[$field['type']],
                    'required' => $field['required'],
                    'choices' => array_map(fn (string $choice): string => ClientText::fence($choice, RegistrationFields::MAX_OPTION, 'an agent')['text'] ?? '', array_slice($choices, 0, self::CHOICES_LISTED)),
                    'more_choices' => max(0, count($choices) - self::CHOICES_LISTED),
                ], fn (mixed $value): bool => $value !== [] && $value !== 0);
            }, $fields),
        ];
    }
}
