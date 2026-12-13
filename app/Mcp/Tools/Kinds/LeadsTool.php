<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpLeads\LeadReader;
use App\Services\McpMyLeads\MyLeadReader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/**
 * The buyer and seller leads of the person who asks: the briefs sent through their own Buyers & Sellers Link, hottest
 * first, or one of them in full, each with where to open it on their own page of the website.
 *
 * The reading is MyLeadReader's (a query, which does not belong under app/Mcp). This is the tool around it: for an
 * agent and for a team leader (who is an agent too, and sees their own), and only while the "Leads and inquiries"
 * switch lets the role in. Whose leads they are is the server's, not the caller's: the account and the agent row of the
 * person asking, and nothing in the arguments can name anyone else, so a lead of someone else answers exactly like one
 * that does not exist.
 *
 * It never returns a contact detail: not the phone number, not the email address, not the street, not the map pin
 * and not a photo. What it says of how to reach the client is what is on file and the best time they gave; the link
 * opens the lead where the agent sees the rest. What a client wrote comes back boxed as data.
 */
abstract class LeadsTool extends ReportTool
{
    /** The agent's own leads, listed only while the switch allows it for the person's role. */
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
        $max = McpPage::MAX_PER_PAGE;

        return [
            'lead_id' => $schema->integer()->min(1)->description('One of your leads in full, by its number (every other filter is then left out).'),
            'kind' => $schema->string()->enum(MyLeadReader::KINDS)->description('Only buyer leads or only seller leads.'),
            'days' => $schema->integer()->min(1)->max(MyLeadReader::MAX_DAYS)->description('How many Manila days back, today included: 1 is today, 14 (the default) is today and the thirteen days before. Up to '.MyLeadReader::MAX_DAYS.'.'),
            'grade' => $schema->string()->enum(LeadReader::grades())->description('Buyers only, your Buyers & Sellers Links page\'s grade: priority (hot), qualified (warm), nurture or info.'),
            'page' => $schema->integer()->min(1)->max(McpPage::MAX_PAGE)->default(1)->description('Page number, from 1.'),
            'per_page' => $schema->integer()->min(1)->max($max)->default(McpPage::DEFAULT_PER_PAGE)->description("Leads on a page, up to {$max} (default ".McpPage::DEFAULT_PER_PAGE.').'),
        ];
    }

    protected function rules(): array
    {
        return [
            'lead_id' => ['nullable', 'integer', 'min:1'],
            'kind' => ['nullable', Rule::in(MyLeadReader::KINDS)],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.MyLeadReader::MAX_DAYS],
            'grade' => ['nullable', Rule::in(LeadReader::grades())],
        ] + McpPage::rules();
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $reader = app(MyLeadReader::class);
        $userId = (int) $actor->user->id;

        // An argument a client sends empty is one it did not give.
        $input = array_filter($input, fn (mixed $value): bool => $value !== null && $value !== '');

        if (isset($input['lead_id'])) {
            $answer = $reader->one($userId, $actor->agentId, (int) $input['lead_id']);
            $left = array_keys(array_intersect_key($input, array_flip(['kind', 'days', 'grade'])));

            return $left === [] ? $answer : ['note' => 'One lead was asked for, so '.implode(', ', $left).' was not used.'] + $answer;
        }

        [$page, $perPage] = McpPage::of($input);

        return $reader->leads($userId, $actor->agentId, $input, $page, $perPage);
    }

    /** Clients' names and words are not kept: only the size of the answer is. */
    protected function keepsAnswer(): bool
    {
        return false;
    }
}
