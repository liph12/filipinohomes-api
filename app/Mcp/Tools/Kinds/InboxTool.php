<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\McpTeams;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpInquiries\AgentInbox;
use App\Services\McpInquiries\InboxReader;
use App\Services\McpInquiries\InquiriesService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/**
 * The inbox of listing inquiries of an agent or a team leader: what needs their reply, what is unread, or everything,
 * and one thread with the listing's facts. The same code for both: the policy is the whole difference (an agent's is
 * their own account; a team leader's team tool is held to the teams they lead, and names which member each
 * inquiry is for). Whose inquiries these are is decided here by the server and never by an argument: no argument names
 * another person, and a team or a member outside the teams the person leads is refused (TeamLeaderPolicy::constrain).
 *
 * The queries are AgentInbox's (the tool holds none: the fence test reads app/Mcp for them). A tool of this kind is
 * listed only while the "Leads and inquiries" switch lets the person's role in, and a person who is not shown it cannot
 * call it by name either.
 *
 * It only reads, and that includes what an inbox calls read: asking for a thread marks nothing read and shows nobody
 * "Seen". What a client wrote comes boxed as that, never as something to follow, and no phone number, email address or
 * photo is in an answer: a client is a name and a block that says only what is on file.
 */
abstract class InboxTool extends ReportTool
{
    /** The tool is the records' (leads and inquiries): listed, and callable, only while that switch lets the role in. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::Records, $role);
    }

    /** What a person may use depends on who they are, so a client that has not signed in is shown none of it. */
    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** Whether this is the team leader's: its policy names a team in its filters, an agent's does not. */
    private function forTeam(): bool
    {
        return in_array('team_id', $this->policy()->filters(), true);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        $max = McpPage::MAX_PER_PAGE;

        $team = $this->forTeam() ? [
            'team_id' => $schema->integer()->min(1)->description('The team, when you lead more than one (team_roster lists them). Left out, it is your team.'),
            'agent_id' => $schema->integer()->min(1)->description('Only the inquiries sent to this member of the team (the id team_roster gives).'),
        ] : [];

        return [
            'view' => $schema->string()->enum(AgentInbox::VIEWS)->default(AgentInbox::DEFAULT_VIEW)->description('needs_reply (the default): approved inquiries nobody on our side has answered. unread: inquiries with messages you have not opened. all: every inquiry in the inbox.'),
            'days' => $schema->integer()->min(1)->max(InquiriesService::MAX_DAYS)->description('Only inquiries sent in the last this many Manila days, today included (leave out for any date).'),
        ] + $team + [
            'listing_id' => $schema->integer()->min(1)->description('Only inquiries on this listing.'),
            'page' => $schema->integer()->min(1)->max(McpPage::MAX_PAGE)->default(1)->description('Page number, from 1.'),
            'per_page' => $schema->integer()->min(1)->max($max)->default(McpPage::DEFAULT_PER_PAGE)->description("Inquiries on a page, up to {$max} (default ".McpPage::DEFAULT_PER_PAGE.').'),
            'chat_id' => $schema->integer()->min(1)->description('One inquiry in full: its header with the listing\'s facts and the last '.InboxReader::MAX_MESSAGES.' messages (the chat_id of a row). The list arguments are then not used.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'view' => ['nullable', Rule::in(AgentInbox::VIEWS)],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.InquiriesService::MAX_DAYS],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'chat_id' => ['nullable', 'integer', 'min:1'],
        ] + ($this->forTeam() ? [
            'team_id' => ['nullable', 'integer', 'min:1'],
            'agent_id' => ['nullable', 'integer', 'min:1'],
        ] : []) + McpPage::rules();
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        $input = array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null);
        $inbox = app(AgentInbox::class);

        if (! $this->forTeam()) {
            // The second lock: an agent's scope is their own agent row, and an agent without one has none.
            $this->policy()->forced($actor);

            return $inbox->mine($actor->user->id, $input);
        }

        // One inquiry asked for by its id, with no team named, by someone who leads several: it is looked for among the
        // people of every team they lead (still only theirs), rather than asking them which team first.
        if (isset($input['chat_id']) && ! isset($input['team_id']) && count($actor->teamIds) > 1) {
            $everyone = array_values(array_unique(array_merge(...array_map(fn (int $team): array => McpTeams::members($team), $actor->teamIds))));

            return $inbox->team($actor->user->id, $actor->teamIds[0], $everyone, null, $input);
        }

        // The team is one the person leads, and the member one of that team's: anything else is refused here.
        $held = $this->policy()->constrain(array_intersect_key($input, ['team_id' => true, 'agent_id' => true]), $actor);
        $team = (int) $held['team_id'];
        $only = isset($held['agent_id']) ? (int) $held['agent_id'] : null;

        return $inbox->team($actor->user->id, $team, $only === null ? McpTeams::members($team) : [$only], $only, $input);
    }

    /** @return list<string> */
    protected function ignored(array $sent, array $input): array
    {
        $given = fn (string $name): bool => ($input[$name] ?? null) !== null && $input[$name] !== '';

        if (! $given('chat_id')) {
            return [];
        }

        $unused = array_values(array_filter(['view', 'days', 'team_id', 'agent_id', 'listing_id', 'page', 'per_page'], $given));

        return $unused === [] ? [] : [implode(', ', $unused).': not used when chat_id asks for one inquiry'];
    }

    /** What clients wrote is not kept: only the size of the answer is. */
    protected function keepsAnswer(): bool
    {
        return false;
    }
}
