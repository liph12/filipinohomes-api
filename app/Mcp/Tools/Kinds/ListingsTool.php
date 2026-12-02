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
use App\Services\McpListings\ListingScope;
use App\Services\McpListings\ListingsService;
use App\Services\McpListings\MyListingsReader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/**
 * The listings of the person asking, or of the team they lead, led by what needs attention: flagged, sent back for
 * review, an Authority to Sell ending or expired, an inquiry nobody has answered. Read-only, and held to the hardest
 * rules of the server: no contact detail, photo, file, street address or map pin is read into an answer; what an
 * agent or an auditor wrote comes back boxed as data.
 *
 * Whose listings is the server's to say, never an argument's: the policy forces an agent to their own agent id, and
 * holds a team leader to the teams they lead (a team that is not theirs, or an agent who is not in it, is refused).
 * A listing outside that scope answers like one that does not exist. The queries are MyListingsReader's (a query does
 * not belong under app/Mcp). The tool is listed only while the "Leads and inquiries" switch lets the person's role in.
 */
abstract class ListingsTool extends ReportTool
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

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        $arguments = [
            'listing_id' => $schema->integer()->min(1)->description('One listing in full (the audit notes, the Authority to Sell and its days left, its inquiries). Leave out to list.'),
            'needs' => $schema->string()->enum(MyListingsReader::NEEDS)->description('Which listings: attention (default: flagged, waiting to be audited again, an Authority to Sell ending within 30 days or expired, or an inquiry nobody answered; all when a search is given), flagged, sent_back (Pending Re-audit), not_audited, ats_expiring (ending within 30 days or expired), unanswered_inquiries, or all.'),
            'status' => $schema->string()->enum(MyListingsReader::STATUSES)->description('Only listings with this status.'),
            'visibility' => $schema->string()->enum(MyListingsReader::VISIBILITIES)->description('Only public or only private listings.'),
            'category' => $schema->string()->enum(ListingsService::CATEGORIES)->description('Only this category.'),
            'search' => $schema->string()->max(MyListingsReader::SEARCH_MAX)->description('Part of a listing\'s title or its code (such as CEB-12345).'),
        ];

        if ($this->forTeam()) {
            $arguments += [
                'team_id' => $schema->integer()->min(1)->description('The team, when you lead more than one (team_roster lists them).'),
                'agent_id' => $schema->integer()->min(1)->description('Only this member\'s listings (team_roster lists the members and their ids).'),
            ];
        }

        return $arguments + [
            'page' => $schema->integer()->min(1)->max(McpPage::MAX_PAGE)->default(1)->description('Page number, from 1.'),
            'per_page' => $schema->integer()->min(1)->max(McpPage::MAX_PER_PAGE)->default(McpPage::DEFAULT_PER_PAGE)->description('Rows on a page, up to '.McpPage::MAX_PER_PAGE.' (default '.McpPage::DEFAULT_PER_PAGE.').'),
        ];
    }

    protected function rules(): array
    {
        return [
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'needs' => ['nullable', Rule::in(MyListingsReader::NEEDS)],
            'status' => ['nullable', Rule::in(MyListingsReader::STATUSES)],
            'visibility' => ['nullable', Rule::in(MyListingsReader::VISIBILITIES)],
            'category' => ['nullable', Rule::in(ListingsService::CATEGORIES)],
            'search' => ['nullable', 'string', 'max:'.MyListingsReader::SEARCH_MAX],
            // 0 is a team nobody leads: it is refused by the policy with the others, not as a mistake in the number.
            ...($this->forTeam() ? ['team_id' => ['nullable', 'integer', 'min:0'], 'agent_id' => ['nullable', 'integer', 'min:1']] : []),
            ...McpPage::rules(),
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        $input = array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null);

        $reader = app(MyListingsReader::class);
        $scope = $this->scope($input, $actor);

        if (isset($input['listing_id'])) {
            return $reader->one($scope, (int) $input['listing_id']);
        }

        [$page, $perPage] = McpPage::of($input);

        return $reader->page(
            $scope,
            (string) ($input['needs'] ?? (isset($input['search']) ? 'all' : MyListingsReader::DEFAULT_NEEDS)),
            isset($input['status']) ? (string) $input['status'] : null,
            isset($input['visibility']) ? (string) $input['visibility'] : null,
            isset($input['category']) ? (string) $input['category'] : null,
            isset($input['search']) ? (string) $input['search'] : null,
            $page,
            $perPage,
        );
    }

    /**
     * The filters of one listing are not used when asking for one listing, and the answer says so, so that nobody reads
     * a listing as if it had been filtered.
     *
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    protected function ignored(array $sent, array $input): array
    {
        $given = fn (string $name): bool => ($input[$name] ?? null) !== null && $input[$name] !== '';

        if (! $given('listing_id')) {
            return [];
        }

        $unused = array_values(array_filter(['needs', 'status', 'visibility', 'category', 'search', 'page', 'per_page'], $given));

        return $unused === [] ? [] : [implode(', ', $unused).' only narrow or page a list, so they were not used for one listing.'];
    }

    /**
     * Whose listings, as the server fixes it: an agent's own, or a team the leader leads (every ask held to the
     * policy: a team that is not theirs, or an agent who is not in it, is refused).
     *
     * @param  array<string, mixed>  $input
     */
    private function scope(array $input, McpActor $actor): ListingScope
    {
        // Only the two ids the policy decides about: the rest of the input is this tool's own filters.
        $held = Asks::filters(array_intersect_key($input, ['team_id' => 1, 'agent_id' => 1]), $this->policy(), $actor);

        $teamId = isset($held['team_id']) ? (int) $held['team_id'] : null;
        $agentIds = isset($held['agent_id'])
            ? [(int) $held['agent_id']]
            : ($teamId !== null ? McpTeams::members($teamId) : []);

        return new ListingScope($agentIds, $actor->role, $actor->agentId, $teamId);
    }

    /** Whether this is the team leader's tool: the policy that lets a person name a team. */
    private function forTeam(): bool
    {
        return in_array('team_id', $this->policy()->filters(), true);
    }
}
