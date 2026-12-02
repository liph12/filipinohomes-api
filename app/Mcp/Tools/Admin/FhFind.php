<?php

namespace App\Mcp\Tools\Admin;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpFind\FindService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * A record by the name an admin gives it: "find the agent Maria Santos", "what is listing CEB-12345", "the Mantra
 * open house". It answers with what identifies the record and where to open it, so that the admin does not have
 * to hunt for it and Claude never has to guess an address (every link is built by McpLinks).
 *
 * The finding is FindService's (a query, which does not belong under app/Mcp). This is the tool around it:
 * admins only, like the company-wide numbers, and only while the "More answers" switch (System Settings > AI
 * access) lets it be listed. A person who may not use it is not shown it, and cannot call it by name.
 *
 * It never returns a contact detail, a photo or an avatar, whatever the record holds.
 */
#[Name('fh_find')]
#[Title('Filipino Homes: find a record')]
#[Description('Finds an agent, a listing, a team or a company event from part of its name (a listing also from its code, like CEB-12345) and returns up to 10 matches, the closest or newest first, each with its id, the facts that identify it (an agent\'s status, team, office region and the day they were last online; a listing\'s code, price, category, type, status, visibility, agent, audit state and Authority to Sell state; a team\'s leader and number of members; an event\'s dates, whether the website shows it and whether registration is open) and links to its page on the website and in the admin. No contact details or photos. Read-only.')]
final class FhFind extends ReportTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }

    /** An admin tool, listed only while the switch allows it for the person's role. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::More, $role);
    }

    /** What a person may use depends on who they are, so a client that has not signed in is shown none of it. */
    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(FindService::KINDS)->required()->description('What to find: an agent, a listing, a team or a company event.'),
            'text' => $schema->string()->min(FindService::MIN_CHARS)->max(FindService::MAX_CHARS)->required()->description('Part of its name or title, or a listing\'s code like CEB-12345 ('.FindService::MIN_CHARS.' to '.FindService::MAX_CHARS.' characters; a listing needs '.FindService::LISTING_MIN_CHARS.' or more).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(FindService::KINDS)],
            'text' => ['required', 'string', 'min:'.FindService::MIN_CHARS, 'max:'.FindService::MAX_CHARS],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        return app(FindService::class)->find((string) $input['kind'], (string) $input['text']);
    }
}
