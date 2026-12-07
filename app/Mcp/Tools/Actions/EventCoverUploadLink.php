<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Models\User;
use App\Services\AiActions\EventPreparer;
use App\Services\Events\CompanyEventWriter;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * A one-time address for the cover photo of an event that is not public yet, for when the person attached the photo in the
 * Claude app: the tool cannot take the file (tools take text), but Claude's code-execution sandbox holds it and can send it
 * there (EventCoverUploadController). The tool itself changes nothing; the address does, once, for this event only.
 *
 * Only for an event that is not public (one that was just saved): putting a photo on a public event is a change
 * people see, and those are made on the website. The photo of a public event is changed in the event's editor.
 * For anyone who may edit the event: an admin any event, an agent or team leader their own (EventPreparer decides).
 */
#[Name('event_cover_upload_link')]
#[Title('Filipino Homes: a one-time upload address for the cover photo of an event that is not public yet')]
#[Description('A fallback only: use event_cover_photo (the box in the chat) first, and this only when the person says the box did not appear AND they attached the photo in this chat. For an event that is not public yet (one you just saved): gives a one-time address (15 minutes, one photo, this event only) to send the image file to from your code-execution sandbox, with a POST multipart/form-data request and the file in the field "photo" (JPG, PNG or WebP, at most 15 MB). It replaces the event\'s photo (an event has one). Most sandboxes cannot reach the address: after one failed try, stop and give the person the add_cover_photo link, which opens the event in their dashboard to upload it. Never print the address for the person to share.')]
final class EventCoverUploadLink extends ActionTool
{
    /** Unused: open() below lets in anyone who may have changes; the preparer then decides which event. */
    protected function audience(): McpRole
    {
        return McpRole::Agent;
    }

    protected function open(User $user, McpRole $role): bool
    {
        return CapabilitySwitch::allows(Capability::Actions, $role);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->required()->description('The event\'s id (from the events tool, or the answer that saved it). It has to be one that is not public yet.'),
        ];
    }

    protected function rules(): array
    {
        return ['event_id' => 'required|integer|min:1'];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $given = app(EventPreparer::class)->coverUploadLink($actor, (int) $input['event_id']);

        return [
            'event_id' => $given['event_id'],
            'upload_url' => $given['upload_url'],
            'expires_in_minutes' => CompanyEventWriter::UPLOAD_MINUTES,
            'how' => 'POST multipart/form-data with the image file in the field "photo". In Python: requests.post(upload_url, files={"photo": open(path, "rb")}, timeout=120). A 201 means it is saved; any other answer has a "message" saying why.',
            'if_it_does_not_work' => 'Give the person the add_cover_photo link: '.$given['editor_link'],
        ];
    }
}
