<?php

namespace App\Mcp\Tools\Admin;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpLeads\LeadReader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * The buyer and seller leads an admin asks about ("who sent a brief today", "the priority buyers of the week", "the
 * seller leads of Maria's link", "that lead in full"): the briefs sent through the Buyers & Sellers Links, as the
 * admin's Buyer & Seller Leads page lists them, each with where to open it on the website.
 *
 * The reading is LeadReader's (a query, which does not belong under app/Mcp). This is the tool around it: admins
 * only, and only while the "Leads and inquiries" switch (System Settings > AI access) lets the role in. A person who
 * may not use it is not shown it, and cannot call it by name.
 *
 * It never returns a contact detail: not the phone number, not the email address, not the street, not the map pin
 * and not a photo. What it says of how to reach the client is what is on file and the best time they gave; the
 * link opens the lead where an admin sees the rest. What a client wrote (their name, a typed answer, their message)
 * comes back boxed as data.
 */
#[Name('fh_leads')]
#[Title('Filipino Homes: buyer and seller leads')]
#[Description('Buyer and seller leads: the briefs people send through the agents\' and admins\' Buyers & Sellers Links, newest first, as the admin Buyer & Seller Leads page lists them; or one lead in full with brief_id. Narrow by kind (buyer or seller), by days back (Manila days, today included; default 3, up to 365; a name search looks back a year unless days is given), by a buyer\'s grade (priority, qualified, nurture, info), by the agent whose link it came through, or by part of a client\'s name; 10 a page, up to 25. Each lead has its number, kind, when it was received (Manila time), the client\'s name, a buyer\'s grade with what it means and budget or a seller\'s asking price and photo count, the main answers, whose link it came through (an agent, or an admin\'s own) with a link to the agent\'s page, the listing made from a seller\'s lead, a contact block saying what is on file and the best time, and a link that opens the lead in the admin; a single lead adds every answer the page shows. No phone numbers, email addresses, street addresses, map pins or photos; what a client wrote is returned boxed as data. Read-only.')]
final class FhLeads extends ReportTool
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
        $max = McpPage::MAX_PER_PAGE;

        return [
            'brief_id' => $schema->integer()->min(1)->description('One lead in full, by its number (every other filter is then left out).'),
            'kind' => $schema->string()->enum(LeadReader::KINDS)->description('Only buyer leads or only seller leads.'),
            'days' => $schema->integer()->min(1)->max(LeadReader::MAX_DAYS)->description('How many Manila days back, today included: 1 is today, 3 (the default) is today and the two days before. Up to '.LeadReader::MAX_DAYS.'.'),
            'grade' => $schema->string()->enum(LeadReader::grades())->description('Buyers only, the Buyer & Seller Leads page\'s grade: priority (hot), qualified (warm), nurture or info.'),
            'agent_id' => $schema->integer()->min(1)->description('Only leads sent through this agent\'s link (the agent\'s id; fh_find finds an agent by name).'),
            'search' => $schema->string()->min(LeadReader::MIN_SEARCH)->max(LeadReader::MAX_SEARCH)->description('Part of a client\'s name (every word has to be in it). A phone number or an email address finds nothing.'),
            'page' => $schema->integer()->min(1)->max(McpPage::MAX_PAGE)->default(1)->description('Page number, from 1.'),
            'per_page' => $schema->integer()->min(1)->max($max)->default(McpPage::DEFAULT_PER_PAGE)->description("Leads on a page, up to {$max} (default ".McpPage::DEFAULT_PER_PAGE.').'),
        ];
    }

    protected function rules(): array
    {
        return [
            'brief_id' => ['nullable', 'integer', 'min:1'],
            'kind' => ['nullable', Rule::in(LeadReader::KINDS)],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.LeadReader::MAX_DAYS],
            'grade' => ['nullable', Rule::in(LeadReader::grades())],
            'agent_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:'.LeadReader::MAX_SEARCH],
        ] + McpPage::rules();
    }

    /**
     * A name that was looked for is a client's; the record of the call keeps that one was, and how long, not who.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function kept(array $arguments): array
    {
        if (isset($arguments['search']) && $arguments['search'] !== '') {
            $arguments['search'] = '(a name, '.mb_strlen(is_string($arguments['search']) ? $arguments['search'] : '').' characters)';
        }

        return $arguments;
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $reader = app(LeadReader::class);

        // An argument a client sends empty is one it did not give.
        $input = array_filter($input, fn (mixed $value): bool => $value !== null && $value !== '');

        if (isset($input['brief_id'])) {
            $answer = $reader->one((int) $input['brief_id']);
            $left = array_keys(array_filter(array_intersect_key($input, array_flip(['kind', 'days', 'grade', 'agent_id', 'search'])), fn (mixed $value): bool => $value !== null && $value !== ''));

            return $left === [] ? $answer : ['note' => 'One lead was asked for, so '.implode(', ', $left).' was not used.'] + $answer;
        }

        [$page, $perPage] = McpPage::of($input);

        return $reader->leads($input, $page, $perPage);
    }

    /** Clients' names and words are not kept: only the size of the answer is. */
    protected function keepsAnswer(): bool
    {
        return false;
    }
}
