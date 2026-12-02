<?php

namespace App\Mcp\Tools\Write;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Models\User;
use App\Services\Events\CompanyEventWriter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * A one-time address for an event's cover photo, for when the person attached the photo in the Claude app: the
 * tool cannot take the file (tools take text), but Claude's code-execution sandbox holds it and can send it there
 * (EventCoverUploadController). The tool itself changes nothing; the address does, once, for this event only.
 * For anyone who may edit the event: an admin any event, an agent or team leader their own.
 */
#[Name('event_cover_upload_link')]
#[Title('Filipino Homes: a one-time upload address for an event\'s cover photo')]
#[Description('When the person attached the cover photo in this chat: gives a one-time address (15 minutes, one photo, this event only) to send the image file to from your code-execution sandbox, with a POST multipart/form-data request and the file in the field "photo" (JPG, PNG or WebP, at most 15 MB). It replaces the event\'s photo (an event has one). If you cannot run code, cannot find the attached file, or cannot reach the address, do not keep trying: give the person the add_cover_photo link instead, which opens the event in their dashboard to upload it. Never print the address for the person to share.')]
final class EventCoverUploadLink extends FhWriteTool
{
    protected function changesExisting(): bool
    {
        return true;
    }

    /** Unused: open() below lets in anyone who may edit an event; manageable() then decides which. */
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }

    protected function open(User $user, McpRole $role): bool
    {
        return (bool) config('fhmcp.event_writes');
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->required()->description('The event\'s id (from the events tool, or the answer that created it).'),
        ];
    }

    protected function rules(): array
    {
        return ['event_id' => 'required|integer|min:1'];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $event = $this->manageable((int) $input['event_id'], $actor);

        return [
            'event_id' => $event->id,
            'upload_url' => $this->writer()->coverUploadUrl($event, (int) $actor->user->id),
            'expires_in_minutes' => CompanyEventWriter::UPLOAD_MINUTES,
            'how' => 'POST multipart/form-data with the image file in the field "photo". In Python: requests.post(upload_url, files={"photo": open(path, "rb")}, timeout=120). A 201 means it is saved; any other answer has a "message" saying why.',
            'if_it_does_not_work' => 'Give the person the add_cover_photo link: '.McpLinks::eventPhotos($actor->role, (int) $event->id),
        ];
    }
}
