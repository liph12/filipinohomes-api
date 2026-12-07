<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Apps\EventCoverApp;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Models\User;
use App\Services\AiActions\EventPreparer;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Shows the "Add cover photo" box in the chat (EventCoverApp) for an event that is not public yet: the person chooses,
 * drops or pastes the photo there and presses "Save as cover" (event_cover_from_app, the box's own call). It is how a
 * photo reaches FH from inside the Claude app: a photo pasted into a chat message never reaches a connector, and
 * Claude's sandbox may not reach FH, but the box runs in the person's own browser and talks through the connector.
 * The tool itself changes nothing. For anyone who may edit the event (EventPreparer decides); a public event's photo is
 * changed in its editor.
 */
#[Name('event_cover_photo')]
#[Title('Filipino Homes: add the cover photo of an event that is not public yet (a box in the chat)')]
#[Description('The FIRST thing to use when a person wants to add or change the cover photo of an event that is not public yet (one you just saved), including when they attached the photo to their message: it shows a box in the chat where they choose, drop or paste the photo and press "Save as cover"; an event has one photo. A photo attached to a chat message cannot reach Filipino Homes by itself, so ask them to put it in the box. Do not try an upload from your code sandbox first: it is usually blocked and only makes the person wait. The photo of an event that is already public is changed in its editor. If the box does not appear for them, give them the editor_link from the answer instead.')]
#[RendersApp(EventCoverApp::class)]
final class EventCoverPhoto extends ActionTool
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
        $box = app(EventPreparer::class)->coverBox($actor, (int) $input['event_id']);

        return $box + [
            'shown' => 'A box to add the cover photo is shown in the chat. Ask the person to choose, drop or paste the photo there and press "Save as cover".',
        ];
    }
}
