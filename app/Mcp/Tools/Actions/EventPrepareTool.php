<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Services\AiActions\EventPreparer;
use App\Services\AiActions\Kinds\EventChangeAction;
use App\Services\Events\CompanyEventWriter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/**
 * Company events through the "Changes" switch: a new event is saved hidden with registration closed, and a change to an
 * event that exists is prepared for the person to confirm on the website. An admin's tool is for any event; an agent's
 * (a team leader's too) is for the events they created. Everything it does is EventPreparer's (outside app/Mcp: it
 * writes), so this only hands over what was asked and tells what came back.
 *
 * The form's fields are named as the dashboard's event form names them, with the same limits (CompanyEventWriter::rules).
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
            'starts_at' => $schema->string()->description('When it starts, as a wall clock in the event\'s time zone (Manila unless the event has another), YYYY-MM-DDTHH:MM, such as 2026-12-05T18:00. Needed for a new event.'),
            'ends_at' => $schema->string()->nullable()->description('When it ends, YYYY-MM-DDTHH:MM, not before the start. null on a change removes the end.'),
            'description' => $schema->string()->max(5000)->nullable()->description('The description. null or an empty text on a change removes it.'),
            'capacity' => $schema->integer()->min(1)->max(100000)->nullable()->description('The number of seats. Left out, a new event has no limit; null on a change removes the limit.'),
            'is_public' => $schema->boolean()->description('Only for a change: whether the event is shown on the public site. A new event is always saved hidden.'),
            'registration_open' => $schema->boolean()->description('Only for a change: whether the event accepts registrations on its public page. A new event is always saved with registration closed.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'event_id' => ['nullable', 'integer', 'min:1'],
        ] + array_diff_key(CompanyEventWriter::rules(creating: false), ['timezone' => true]);
    }

    /** The form's own messages, with the one a model gets wrong most (the time format) said so it can be fixed. */
    protected function invalid(ValidationException $e): string
    {
        $errors = $e->errors();

        foreach (['starts_at' => 'start', 'ends_at' => 'end'] as $field => $word) {
            if (isset($errors[$field]) && str_contains((string) $errors[$field][0], 'format')) {
                return "The {$word} time must be written like 2026-12-05T18:00 (year-month-day, a T, then the 24-hour time).";
            }
        }

        return parent::invalid($e);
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
                'ignored' => $saved['notes'],
            ], fn (mixed $value): bool => $value !== null && $value !== []);
        }

        $prepared = $preparer->propose($actor, (int) $eventId, $fields);
        $preview = $prepared['preview'];

        return $this->waiting($prepared['action'], $preview->summary, array_filter([
            'event' => $prepared['event'],
            // The description is the person's to read on the website; it is not handed back to the AI.
            'changes' => array_map(fn (array $row): string => $row['label'] === EventChangeAction::FIELDS['description'] ? $row['label'].': changed (the person reads it in full on the website)' : $row['label'].': '.$row['before'].' → '.$row['after'], $preview->changes),
            'what_follows' => $preview->consequences,
            'the_button_says' => $preview->confirmLabel,
            'photos' => 'Photos are added in the event\'s editor: '.McpLinks::eventPhotos($actor->role, (int) $eventId),
        ], fn (mixed $value): bool => $value !== [] && $value !== null));
    }
}
