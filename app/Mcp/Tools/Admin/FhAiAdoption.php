<?php

namespace App\Mcp\Tools\Admin;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpAdoption\AiAdoptionReader;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Who has connected Claude to Filipino Homes, for an admin: by team (the default), office or role, or one team's members
 * one by one, those who never connected included. Claude only: Claude Code and ChatGPT are not counted.
 *
 * The reading is AiAdoptionReader's (queries, which do not belong under app/Mcp). This is the tool around it: admins
 * only, and only while the "Leads and inquiries" switch (System Settings > AI access) lets it be listed, like fh_agents,
 * because a team's list names its agents. No contact details. Read-only: connections are ended on the System Settings page.
 */
#[Name('fh_ai_adoption')]
#[Title('Filipino Homes: who connected Claude')]
#[Description('Who has connected Claude (claude.ai and the Claude desktop and phone apps) to their Filipino Homes account, added up by team (the default), office region or role: for each, how many people signed in, how many are still connected and how many had Claude ask something in the last `days` (default 30), with a total. Claude Code and ChatGPT are not counted. A person counts once however many connections they made. Give team_id (from this list, or fh_find) for that team\'s members one by one, those who never connected included, so "who in this team has not used Claude" has an answer; team_id 0 is the people in no team who connected (admins among them). Teams are the ones the AI Report credits agents to. People who have left Filipino Homes are not counted; keys made by an admin are not connections. No contact details. Read-only.')]
final class FhAiAdoption extends ReportTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }

    /** An admin tool, listed only while the switch allows it for the person's role. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::Records, $role);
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
            'group_by' => $schema->string()->enum(AiAdoptionReader::GROUPS)->default('team')->description('How to add people up: team (default), office (office region) or role (admin, team leader or agent, of their newest connection). Not used with team_id.'),
            'days' => $schema->integer()->min(1)->max(AiAdoptionReader::MAX_DAYS)->default(AiAdoptionReader::DEFAULT_DAYS)->description('The window for "used it" and the questions count, in days back from now (default '.AiAdoptionReader::DEFAULT_DAYS.', up to '.AiAdoptionReader::MAX_DAYS.': calls are kept 90 days).'),
            'team_id' => $schema->integer()->min(0)->description('One team\'s members one by one, those who never connected included (a team id from this tool\'s list, or fh_find). 0: the people in no team who connected.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'group_by' => ['nullable', 'string', Rule::in(AiAdoptionReader::GROUPS)],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.AiAdoptionReader::MAX_DAYS],
            'team_id' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /** @param  array<string, mixed>  $sent */
    protected function ignored(array $sent, array $input): array
    {
        return isset($input['team_id'], $input['group_by']) ? ['With team_id the answer is that team\'s members; group_by is not used.'] : [];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        return app(AiAdoptionReader::class)->report($input);
    }
}
