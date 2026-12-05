<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\Asks;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\McpTeams;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpListingQuality\ListingQualityReader;
use App\Services\McpListingQuality\QualityScope;
use App\Support\OfficeRegionMap;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/**
 * Listing quality and SEO checks over the listings of the person asking: how many fail each check, which listings fail
 * one, and one listing in full with what to do about every check it fails. Read-only, and held to the hardest rules of
 * the server: no contact detail, photo address, street address or map pin is read into an answer, and a description is
 * only a length.
 *
 * Whose listings is the server's to say, never an argument's: the policy forces an agent to their own agent id, holds a
 * team leader to the teams they lead (a team that is not theirs, or an agent who is not in it, is refused), and lets an
 * admin narrow the company by office region, team or agent. A listing outside that scope answers like one that does not
 * exist. The queries are ListingQualityReader's (a query does not belong under app/Mcp). The tool is listed only while
 * the "Leads and inquiries" switch lets the person's role in.
 */
abstract class ListingQualityTool extends ReportTool
{
    /** The records are behind the "Leads and inquiries" switch (for an agent only when it is Everyone). */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::Records, $role);
    }

    /** What a person may use depends on who they are, so a client that has not signed in is shown none of it. */
    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    protected function mishap(): string
    {
        return 'Something went wrong on our side, and nothing was changed. A very large scope can take too long to count: ask for a smaller one (an office region, a team, one agent, or one check). If it keeps happening, tell the FH team.';
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        $arguments = [
            'listing_id' => $schema->integer()->min(1)->description('One listing in full: every check passed or failed, what to do about each failed one and where on the website. Leave out for the counts, or give check for a list.'),
            'check' => $schema->string()->enum(ListingQualityReader::checkKeys())->description('The listings that fail this one check, a page at a time: '.$this->checkList().'. Leave out for how many fail each check.'),
        ];

        $role = $this->policy()->role();

        if ($role === McpRole::Admin) {
            $arguments += [
                'office_region' => $schema->string()->enum([...OfficeRegionMap::REGIONS, 'unassigned'])->description('Only the listings of agents in this FH office region (unassigned: agents with none).'),
                'team_id' => $schema->integer()->min(1)->description('Only the listings of agents counted in this team (a team id; fh_find finds a team by name).'),
                'agent_id' => $schema->integer()->min(1)->description('Only this agent\'s listings (fh_find or fh_agents gives the id).'),
            ];
        } elseif ($role === McpRole::TeamLeader) {
            $arguments += [
                'team_id' => $schema->integer()->min(1)->description('The team, when you lead more than one (team_roster lists them).'),
                'agent_id' => $schema->integer()->min(1)->description('Only this member\'s listings (team_roster lists the members and their ids).'),
            ];
        }

        return $arguments + [
            'sort' => $schema->string()->enum(ListingQualityReader::SORTS)->description('With check: worst (default: the listings that fail the most checks first) or newest.'),
            'page' => $schema->integer()->min(1)->max(McpPage::MAX_PAGE)->default(1)->description('With check: page number, from 1.'),
            'per_page' => $schema->integer()->min(1)->max(McpPage::MAX_PER_PAGE)->default(McpPage::DEFAULT_PER_PAGE)->description('With check: rows on a page, up to '.McpPage::MAX_PER_PAGE.' (default '.McpPage::DEFAULT_PER_PAGE.').'),
        ];
    }

    protected function rules(): array
    {
        $role = $this->policy()->role();

        return [
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'check' => ['nullable', Rule::in(ListingQualityReader::checkKeys())],
            'sort' => ['nullable', Rule::in(ListingQualityReader::SORTS)],
            ...($role === McpRole::Admin ? [
                'office_region' => ['nullable', Rule::in([...OfficeRegionMap::REGIONS, 'unassigned'])],
                'team_id' => ['nullable', 'integer', 'min:1'],
                'agent_id' => ['nullable', 'integer', 'min:1'],
            ] : []),
            // 0 is a team nobody leads: it is refused by the policy with the others, not as a mistake in the number.
            ...($role === McpRole::TeamLeader ? ['team_id' => ['nullable', 'integer', 'min:0'], 'agent_id' => ['nullable', 'integer', 'min:1']] : []),
            ...McpPage::rules(),
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        $input = ListingQualityReader::given($input);

        $reader = app(ListingQualityReader::class);

        if (isset($input['listing_id'])) {
            // An admin's filters narrow the counts and the lists; one listing is asked for by its id, whoever's it is.
            $scope = $this->policy()->role() === McpRole::Admin ? $reader->adminScope(null, null, null) : $this->scope($input, $actor);

            return $reader->one($scope, (int) $input['listing_id']);
        }

        $scope = $this->scope($input, $actor);

        if (isset($input['check'])) {
            [$page, $perPage] = McpPage::of($input);

            return $reader->page($scope, (string) $input['check'], (string) ($input['sort'] ?? ListingQualityReader::DEFAULT_SORT), $page, $perPage);
        }

        return $reader->summary($scope);
    }

    /**
     * What is only for a list, or only for the counts, is not used for the other, and the answer says so, so that nobody
     * reads a listing as if it had been filtered.
     *
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    protected function ignored(array $sent, array $input): array
    {
        // An argument that is empty or only spaces is one the caller left out.
        $asked = ListingQualityReader::given($input);
        $given = fn (string $name): bool => isset($asked[$name]);

        if ($given('listing_id')) {
            // A team leader's team and member still hold a listing to the team; an admin's filters do not apply to one listing.
            $unused = array_values(array_filter(['check', 'sort', 'page', 'per_page', ...($this->policy()->role() === McpRole::Admin ? ['office_region', 'team_id', 'agent_id'] : [])], $given));

            return $unused === [] ? [] : [implode(', ', $unused).' only narrow or page the counts and lists, so '.(count($unused) === 1 ? 'it was' : 'they were').' not used for one listing.'];
        }

        if (! $given('check')) {
            $unused = array_values(array_filter(['sort', 'page', 'per_page'], $given));

            return $unused === [] ? [] : [implode(', ', $unused).(count($unused) === 1 ? ' only applies' : ' only apply').' to a list: give check to get one.'];
        }

        return [];
    }

    /**
     * Whose listings, as the server fixes it: an agent's own, a team the leader leads (every ask held to the policy: a team
     * that is not theirs, or an agent who is not in it, is refused), or an admin's company narrowed as asked.
     *
     * @param  array<string, mixed>  $input
     */
    private function scope(array $input, McpActor $actor): QualityScope
    {
        // Only the filters the policy decides about: the rest of the input is this tool's own.
        $held = Asks::filters(array_intersect_key($input, array_flip(['team_id', 'agent_id', 'office_region'])), $this->policy(), $actor);
        $role = $this->policy()->role();

        if ($role === McpRole::Admin) {
            return app(ListingQualityReader::class)->adminScope(
                isset($held['office_region']) ? (string) $held['office_region'] : null,
                isset($held['team_id']) ? (int) $held['team_id'] : null,
                isset($held['agent_id']) ? (int) $held['agent_id'] : null,
            );
        }

        if ($role === McpRole::Agent) {
            // The policy forced the caller's own agent id, after whatever was sent.
            return new QualityScope([(int) $held['agent_id']], $actor->role, $actor->agentId, null, null, true);
        }

        $teamId = (int) $held['team_id'];
        $agentId = isset($held['agent_id']) ? (int) $held['agent_id'] : null;

        return new QualityScope($agentId !== null ? [$agentId] : McpTeams::members($teamId), $actor->role, $actor->agentId, $teamId, null, false, $agentId);
    }

    /** Every check's key and what it says, for the schema. */
    private function checkList(): string
    {
        $parts = [];

        foreach (ListingQualityReader::checkLabels() as $key => $label) {
            $parts[] = "{$key} ({$label})";
        }

        return implode('; ', $parts);
    }
}
