<?php

namespace App\Mcp\Tools\Write;

use App\Mcp\Support\McpActor;
use App\Services\Events\CompanyEventWriter;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Creating a company event, like the dashboard's New event form. An admin's and an agent's differ only in name. */
abstract class CreateEventTool extends FhWriteTool
{
    protected function changesExisting(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->max(160)->required()->description('Event title.'),
            'place' => $schema->string()->max(255)->required()->description('Place / venue.'),
            'starts_at' => $schema->string()->required()->description('Starts, Manila time, YYYY-MM-DDTHH:MM (e.g. 2026-12-05T18:00).'),
            'ends_at' => $schema->string()->description('Ends (optional), Manila time, YYYY-MM-DDTHH:MM. Not before the start.'),
            'description' => $schema->string()->max(5000)->description('Description (optional).'),
            'is_public' => $schema->boolean()->default(true)->description('Show this event on the public site (default yes).'),
            'registration_open' => $schema->boolean()->default(true)->description('Accept registrations on its public page (default yes).'),
            'capacity' => $schema->integer()->min(1)->max(100000)->description('Seats (optional; leave out for unlimited).'),
        ];
    }

    protected function rules(): array
    {
        return array_diff_key(CompanyEventWriter::rules(creating: true), ['timezone' => true]);
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $event = $this->writer()->create($input, $actor->user->id, self::AUDIT_SOURCE);

        return ['created' => true, 'event' => $this->describe($event)];
    }
}
