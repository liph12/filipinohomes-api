<?php

namespace App\Mcp\Tools\Write;

use App\Mcp\Support\McpActor;
use App\Services\Events\CompanyEventWriter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;

/** Editing a company event, like the dashboard's Edit event form: an admin any event, anyone else their own. */
abstract class UpdateEventTool extends FhWriteTool
{
    protected function changesExisting(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->required()->description('The event\'s id (the events tool lists them).'),
            'title' => $schema->string()->max(160)->description('New title.'),
            'place' => $schema->string()->max(255)->description('New place / venue.'),
            'starts_at' => $schema->string()->description('New start, Manila time, YYYY-MM-DDTHH:MM.'),
            'ends_at' => $schema->string()->nullable()->description('New end, Manila time, YYYY-MM-DDTHH:MM; null to clear it.'),
            'description' => $schema->string()->max(5000)->nullable()->description('New description; null or "" to clear it.'),
            'is_public' => $schema->boolean()->description('Show this event on the public site.'),
            'registration_open' => $schema->boolean()->description('Accept registrations on its public page.'),
            'capacity' => $schema->integer()->min(1)->max(100000)->nullable()->description('Seats; null for unlimited.'),
            'cover_photo_url' => $schema->string()->max(2048)->description(self::COVER_URL_HELP),
        ];
    }

    protected function rules(): array
    {
        return ['event_id' => 'required|integer|min:1'] + array_diff_key(CompanyEventWriter::rules(creating: false), ['timezone' => true]) + self::coverRules();
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $event = $this->manageable((int) $input['event_id'], $actor);

        $url = $input['cover_photo_url'] ?? null;
        $changes = array_diff_key($input, ['event_id' => true, 'cover_photo_url' => true]);
        if ($changes === [] && ($url === null || trim($url) === '')) {
            throw new InvalidArgumentException('Nothing to change: give at least one field to edit, or a cover_photo_url.');
        }

        if ($changes !== []) {
            $event = $this->writer()->update($event, $changes, self::AUDIT_SOURCE);
        }
        $cover = $this->coverFromLink($event, $url, $actor);

        return ['updated' => true, 'changed' => array_keys($changes)] + $cover + ['event' => $this->describe($event, $actor)];
    }
}
