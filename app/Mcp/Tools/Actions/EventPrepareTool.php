<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Services\AiActions\EventPreparer;
use App\Services\Events\CompanyEventWriter;
use App\Services\Events\RegistrationFields;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/**
 * Company events through the "Changes" switch: a new event is saved hidden with registration closed, and a change to an
 * event that exists is prepared for the person to confirm on the website. An admin's tool is for any event; an agent's
 * (a team leader's too) is for the events they created. Everything it does is EventPreparer's (outside app/Mcp: it
 * writes), so this only hands over what was asked and tells what came back.
 *
 * The form's fields are named as the dashboard's event form names them, with the same limits (CompanyEventWriter::rules),
 * except the map pin, which only the person sets in the editor. The rules that depend on one another (an end not before
 * the last day, a dropdown with no choices, two questions with one name) are the writer's, and every problem it finds comes
 * back together, numbered, so a call is corrected once.
 */
abstract class EventPrepareTool extends ActionTool
{
    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->description('An existing event\'s id (the events tool lists them): the change is prepared for that event. Left out, a new event is saved.'),
            'title' => $schema->string()->max(160)->description('The event\'s title. Needed for a new event.'),
            'place' => $schema->string()->max(255)->description('The place or venue. Needed for a new event.'),
            'starts_at' => $schema->string()->description('When it starts (its first day), as a wall clock in the event\'s time zone (Manila unless the event has another), YYYY-MM-DDTHH:MM, such as 2026-12-05T18:00. Needed for a new event.'),
            'ends_at' => $schema->string()->nullable()->description('When it ends (the end of its last day), YYYY-MM-DDTHH:MM, not before the start of the last day. null on a change removes the end.'),
            'description' => $schema->string()->max(5000)->nullable()->description('The description. null or an empty text on a change removes it.'),
            'event_days' => $schema->integer()->min(1)->max(7)->description('How many days the event runs, 1 to 7: consecutive days, the first being starts_at. Left out, a new event runs 1 day. On a change, a different number resizes day_times and day_seats.'),
            'day_times' => $schema->array()->max(7)->items($schema->string()->pattern('^([01][0-9]|2[0-3]):[0-5][0-9]$')->nullable())->description('Only for an event of several days: one entry per day, the start time of that day as HH:MM (24-hour), or null for the same time as the first day. The first entry is always null: day 1 starts at starts_at.'),
            'capacity' => $schema->integer()->min(1)->max(100000)->nullable()->description('The number of seats; for an event of several days, the seats of each day unless day_seats gives a day its own. Left out, a new event has no limit; null on a change removes the limit.'),
            'day_seats' => $schema->array()->max(7)->items($schema->integer()->min(1)->max(100000)->nullable())->description('Only for an event of several days: one entry per day, the seats of that day, or null for the event\'s seats (capacity).'),
            'video_url' => $schema->string()->max(500)->nullable()->description('A link to the event\'s video on YouTube, Facebook, Instagram, TikTok, Vimeo or Google Drive, https only. null on a change removes it.'),
            'registration_fields' => $schema->array()->max(RegistrationFields::MAX_FIELDS)->items($schema->object([
                'label' => $schema->string()->max(RegistrationFields::MAX_LABEL)->required()->description('The question, as the person signing up reads it.'),
                'type' => $schema->string()->enum(RegistrationFields::TYPES)->required()->description('text = short text, textarea = long text, email, tel = phone number, number, date, select = dropdown (needs options), checkbox = yes/no.'),
                'required' => $schema->boolean()->description('Whether it must be answered. Default false.'),
                'options' => $schema->array()->max(RegistrationFields::MAX_OPTIONS)->items($schema->string()->max(RegistrationFields::MAX_OPTION))->description('The choices of a dropdown (select only), at least one.'),
                'key' => $schema->string()->max(40)->description('Only for a question the event already has (the events tool with an event_id shows its key): sent back, it keeps the question and its answers when its name changes.'),
            ])->withoutAdditionalProperties())->description('The questions the sign-up form asks after name, email and mobile number (up to 20). On a change it is the WHOLE list the form should have afterwards: a question left out is removed (its answers are kept in the sign-ups). An empty list removes all of them.'),
            'is_public' => $schema->boolean()->description('Only for a change: whether the event is shown on the public site. A new event is always saved hidden.'),
            'registration_open' => $schema->boolean()->description('Only for a change: whether the event accepts registrations on its public page. A new event is always saved with registration closed.'),
        ];
    }

    /**
     * What the tool takes: the fields it offers, and the flags held to true or false here (a "maybe" is not quietly read as no).
     * Everything else is checked once, by the writer, with every other rule of the form, so that the problems of a call (a bad
     * video link and a bad day time and two questions with one name) come back together instead of one set at a time. The map pin
     * and the time zone are not offered, so they are not in the arguments that reach it.
     */
    protected function rules(): array
    {
        $form = CompanyEventWriter::rules(creating: false);
        $flags = ['is_public', 'registration_open'];
        $others = array_diff(array_keys($form), $flags, ['timezone', 'place_lat', 'place_lng', 'place_id']);

        return ['event_id' => ['nullable', 'integer', 'min:1']]
            + array_intersect_key($form, array_flip($flags))
            + array_fill_keys(array_filter($others, fn (string $field): bool => ! str_contains($field, '.')), ['sometimes']);
    }

    /**
     * Every problem at once, as plain sentences: one is said as it is, several as a numbered list, so that what is wrong
     * with a call is fixed in one go. The time format is the mistake a model makes most, so it is said how it is written.
     */
    protected function invalid(ValidationException $e): string
    {
        $problems = [];

        foreach ($e->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $problems[] = $this->told((string) $field, (string) $message);
            }
        }

        $problems = array_values(array_unique($problems));

        if (count($problems) <= 1) {
            return $problems[0] ?? parent::invalid($e);
        }

        return 'There are '.count($problems)." problems, and nothing was saved. Fix all of them and call again:\n".implode("\n", array_map(fn (string $problem, int $index): string => ($index + 1).'. '.$problem, $problems, array_keys($problems)));
    }

    private function told(string $field, string $message): string
    {
        $words = ['starts_at' => 'start', 'ends_at' => 'end'];

        if (isset($words[$field]) && str_contains($message, 'format')) {
            return "The {$words[$field]} time must be written like 2026-12-05T18:00 (year-month-day, a T, then the 24-hour time).";
        }

        return $message;
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $eventId = $input['event_id'] ?? null;
        $fields = array_diff_key($input, ['event_id' => true]);
        $preparer = app(EventPreparer::class);

        if ($eventId === null) {
            $saved = $preparer->saveHidden($actor, $fields);

            return array_filter([
                'status' => 'saved_hidden',
                'event' => $saved['event'],
                'what_happened' => 'The event is saved. It is hidden from the public site and closed to registrations, and only its owner can see it.',
                'still_to_do_on_the_website' => ['Add its photo (an event has one: its cover).', 'Show it on the public site and open registration, when it is ready.'],
                'open_this_link_to_finish' => $saved['open_to_finish'],
                'public_page_once_published' => $saved['public_link'],
                'about_the_public_page' => 'Give the person this address too. The page says "not found" until the event is published on the website.',
                'not_set_yet' => $saved['not_set_yet'],
                'ignored' => $saved['notes'],
            ], fn (mixed $value): bool => $value !== null && $value !== []);
        }

        $prepared = $preparer->propose($actor, (int) $eventId, $fields);
        $preview = $prepared['preview'];

        return $this->waiting($prepared['action'], $preview->summary, array_filter([
            'event' => $prepared['event'],
            // The description and the questions are the person's to read on the website, and a video is told by its provider: the words of each row are EventChangeAction's.
            'changes' => $prepared['told'],
            'what_follows' => $preview->consequences,
            'the_button_says' => $preview->confirmLabel,
            'photos' => 'Photos are added in the event\'s editor: '.McpLinks::eventPhotos($actor->role, (int) $eventId),
        ], fn (mixed $value): bool => $value !== [] && $value !== null));
    }
}
