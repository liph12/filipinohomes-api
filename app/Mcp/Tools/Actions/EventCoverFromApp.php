<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Apps\EventCoverApp;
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
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Ui\Enums\Visibility;

/**
 * Saves the photo the person chose in the "Add cover photo" box (EventCoverApp) as the cover of an event that is not
 * public yet. Called by the box only (visibility "app": the model is not offered it), after the person pressed "Save as
 * cover", with the photo shrunk in their browser and sent as base64. EventPreparer checks the event and hands the photo to
 * the dashboard's writer, which checks and stores it like an upload. The record keeps which fields were sent, never the
 * photo (ActionTool::kept()).
 */
#[Name('event_cover_from_app')]
#[Title('Filipino Homes: save the cover photo chosen in the box')]
#[Description('Used by the "Add cover photo" box only: saves the photo chosen there as the cover of an event that is not public yet.')]
#[RendersApp(EventCoverApp::class, visibility: [Visibility::App])]
final class EventCoverFromApp extends ActionTool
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
            'event_id' => $schema->integer()->min(1)->required()->description('The event\'s id.'),
            'image' => $schema->string()->required()->description('The photo, as base64 (JPEG, PNG or WebP).'),
        ];
    }

    protected function rules(): array
    {
        // Base64 runs about a third larger than the bytes it carries.
        return ['event_id' => 'required|integer|min:1', 'image' => 'required|string|max:'.(int) ceil(CompanyEventWriter::PANEL_MAX_BYTES * 4 / 3 + 64)];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        return ['saved' => true] + app(EventPreparer::class)->coverFromBox($actor, (int) $input['event_id'], (string) $input['image']);
    }
}
