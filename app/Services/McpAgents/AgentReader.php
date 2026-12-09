<?php

namespace App\Services\McpAgents;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Models\ReactivationRequest;
use App\Models\User;
use App\Services\FhOne\MetricService;
use App\Services\Reports\Executive\ReportQueries;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\Executive\RowHydrator;
use App\Services\Reports\Executive\TeamDirectory;
use App\Support\LeftCompany;
use App\Support\OfficeRegionMap;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Agent status and activity as an admin reads it: who is active, inactive or deactivated, who has not been online for
 * a while, and who is asking to be switched back on. People who have left Filipino Homes (LeftCompany: resigned,
 * terminated, or a removed agent profile) are never listed, found or counted. It is what the admin tool fh_agents answers
 * with; the queries are here, outside app/Mcp, because the tools hold none (the fence test reads app/Mcp for them).
 *
 * Where each thing comes from, so that it is what the admin sees elsewhere and not a second opinion:
 *  - The list and its filters are the Agents page's (AgentController@index): agent accounts that are not deleted, by
 *    status, team, name and how long since they were last online. Not its search by phone, email or address.
 *  - The month's numbers are the AI Report's own, asked of MetricService::batch() with the `agent_id` filter (the
 *    code behind fh_metric, kept by it for a few minutes), for the agents of the page only. It takes one agent at a
 *    time, so a page of N agents is N calls, each sharing one report context.
 *  - A pending request to be reactivated is a row of reactivation_requests, as the Reactivation Requests page lists it.
 *
 * What it will not do, on purpose:
 *  - Hand out a contact detail, a photo, a licence number or an address. Every row is built field by field from the
 *    columns named in this class: the agent's email, mobile, WhatsApp, address, birthdate and avatar are never
 *    selected, so a column added to a table later cannot leak through it. Names are the only thing searched.
 *  - Hand out the text an agent wrote as anything but data: the reactivation message comes in a box that says who
 *    wrote it and that it is not an instruction (ClientText), cut to a length.
 *  - Write. Every statement is a select, apart from the cache MetricService keeps its numbers in (the same one fh_metric
 *    uses, five minutes, and nothing here ever writes a table).
 *  - Pick for a question that is too big: a page is at most McpPage::MAX_PER_PAGE agents, and the numbers are asked
 *    only for those.
 */
final class AgentReader
{
    /**
     * The statuses an answer can hold: every agent status but the ones of people who have left (LeftCompany::STATUSES),
     * who are not shown at all.
     *
     * @var list<string>
     */
    public const STATUSES = ['active', 'inactive', 'deactivated'];

    /** The orders a list can come in. `request` is for the agents with a request waiting, the one waiting longest first. */
    public const SORTS = ['name', 'quietest', 'recent', 'newest', 'request'];

    /** One letter would match half the company. */
    public const MIN_CHARS = 2;

    public const MAX_CHARS = 80;

    /** The words of a name that are looked for (every one has to be found). */
    public const MAX_WORDS = 5;

    /** The longest a "quiet for" can be asked: ten years. */
    public const MAX_QUIET_DAYS = 3650;

    /**
     * The AI Report's "Dormant 30+ days" cut-off. The report writes the 30 into its query (PeopleQueries::dormantAgents)
     * rather than keeping it as a constant, so it is written here too; the other cut-off, the deactivation rule's, is
     * User::DORMANT_DAYS.
     */
    public const REPORT_DORMANT_DAYS = 30;

    /** How many characters of what an agent wrote are kept: in a list, and when one agent is asked for in full. */
    private const MESSAGE_CHARS = 400;

    private const MESSAGE_CHARS_ONE = 1000;

    /** An admin's note on a declined request. */
    private const NOTE_CHARS = 300;

    /** How many earlier, answered requests one agent's answer carries. */
    private const HISTORY = 5;

    /** The AI Report numbers a row carries (as of now, or for the month), and what each is called in an answer. */
    private const LIST_NUMBERS = [
        'listings.live' => 'live_listings',
        'listings.added' => 'listings_added',
        'inquiries.received' => 'inquiries',
        'deals.total' => 'deals',
    ];

    /** The same, when one agent is asked for in full: all their listings and the month's leads as well. */
    private const ONE_NUMBERS = self::LIST_NUMBERS + [
        'listings.total' => 'all_listings',
        'leads.all' => 'leads',
    ];

    /** What a status means, short enough to sit on every row (the longer account is the site guide's). */
    private const OFF = 'Switched off: no access and no public listings.';

    private readonly RowHydrator $hydrator;

    /** @param  TeamDirectory  $teams  shared with the hydrator, so the team memberships are read once, not twice */
    public function __construct(
        ReportQueries $queries,
        private readonly TeamDirectory $teams,
        private readonly MetricService $metrics,
    ) {
        $this->hydrator = new RowHydrator($queries, $teams);
    }

    /**
     * What a status means in the words an admin reads. The 45 days is the code's own (User::DORMANT_DAYS).
     *
     * @return array<string, string>
     */
    public static function statusMeanings(): array
    {
        $days = User::DORMANT_DAYS;

        return [
            'active' => 'Can use the dashboard, and their listings are public.',
            'inactive' => self::OFF.' Set by an admin, or from Leuterio Realty\'s record.',
            'deactivated' => self::OFF." The dormancy status: not online for {$days} days. Only this status can ask to be reactivated.",
        ];
    }

    /**
     * What was actually asked: an argument that is null, empty or only spaces is one the caller left out (some clients send
     * every optional field), never a filter of its own (an empty team_id is not "no team", an empty status is not a status).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function given(array $input): array
    {
        return array_filter($input, fn (mixed $value): bool => $value !== null && ! (is_string($value) && trim($value) === ''));
    }

    // ── A list ──────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $input  the validated arguments: status, team_id, search, quiet_days, pending_reactivation, sort, page, per_page
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when a name is too short, a team is not one, or the sort needs a filter that is not set
     */
    public function list(array $input): array
    {
        $input = self::given($input);
        $now = Carbon::now();
        [$page, $perPage] = McpPage::of($input);

        $status = isset($input['status']) ? (string) $input['status'] : null;
        $pending = (bool) ($input['pending_reactivation'] ?? false);
        $quietDays = isset($input['quiet_days']) ? (int) $input['quiet_days'] : null;
        $sort = $this->sort($input['sort'] ?? null, $pending, $quietDays);

        $others = $this->filtered($input, $now);

        // One grouped query gives both how many of each status match the rest of the filters and the total.
        $byStatus = (clone $others)->groupBy('agents.status')->selectRaw('agents.status as status, count(*) as n')->pluck('n', 'status');
        $counts = [];

        foreach (self::STATUSES as $name) {
            $counts[$name] = (int) ($byStatus[$name] ?? 0);
        }

        $total = $status !== null ? $counts[$status] : array_sum($counts);

        $rows = $total === 0 ? [] : $this->page($others, $status, $sort, $page, $perPage);

        $requests = $rows === [] ? [] : $this->pendingRequests(array_map(fn (object $row): int => (int) $row->id, $rows));
        $numbers = $this->numbers(array_map(fn (object $row): int => (int) $row->id, $rows), self::LIST_NUMBERS);

        $notes = [];

        if ($requests === null) {
            $notes[] = 'Reactivation requests could not be read just now, so none is shown.';
            $requests = [];
        }

        if ($rows !== [] && array_filter($numbers, 'is_null') !== []) {
            $notes[] = 'The month\'s numbers could not be read just now for some agents (shown as null).';
        }

        $answer = [
            'as_of' => $now->copy()->setTimezone(ReportRange::TZ)->toIso8601String(),
            'filters' => $this->applied($input),
            'sorted_by' => $sort,
            'paging' => McpPage::meta($total, $page, $perPage),
            'status_counts' => $counts,
            'agents' => array_map(
                fn (object $row): array => $this->row($row, $requests[(int) $row->id] ?? null, $numbers[(int) $row->id] ?? null, $now, one: false),
                $rows,
            ),
        ];

        if ($total === 0) {
            $answer['note'] = 'No agent matches those filters.';
        } elseif ($notes !== []) {
            $answer['note'] = implode(' ', $notes);
        }

        return $answer + [
            'numbers' => $this->numbersNote(),
            'how_counted' => $this->howCounted(),
            'links' => ['agents_page' => McpLinks::adminAgents(), 'reactivation_requests' => McpLinks::adminReactivationRequests()],
        ];
    }

    /**
     * The agents the filters keep, before the status is applied (so that the count of every status can be told) and
     * without ordering or paging. Only agent accounts, as the Agents page lists them by default, never a deleted one and
     * never someone who has left Filipino Homes.
     *
     * @param  array<string, mixed>  $input
     */
    private function filtered(array $input, Carbon $now): Builder
    {
        $query = DB::table('agents')
            ->join('users as u', 'u.id', '=', 'agents.user_id')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->where('r.name', 'agent')
            ->whereNull('agents.deleted_at');

        LeftCompany::excludeAgents($query, 'agents.id');

        if (isset($input['team_id'])) {
            $this->inTeam($query, (int) $input['team_id']);
        }

        if (isset($input['search'])) {
            $this->named($query, (string) $input['search']);
        }

        if (isset($input['quiet_days'])) {
            $cutoff = $now->copy()->utc()->subDays((int) $input['quiet_days'])->format('Y-m-d H:i:s');

            // The rule of User::scopeDormantSince(): last seen before the cut-off, or never seen and signed up before it.
            $query->where(fn (Builder $quiet) => $quiet
                ->where('u.last_online_at', '<', $cutoff)
                ->orWhere(fn (Builder $never) => $never->whereNull('u.last_online_at')
                    ->where(fn (Builder $made) => $made->whereNull('u.created_at')->orWhere('u.created_at', '<', $cutoff))));
        }

        if ((bool) ($input['pending_reactivation'] ?? false)) {
            $query->whereExists(fn (Builder $request) => $request->selectRaw('1')->from('reactivation_requests as rr')
                ->whereColumn('rr.agent_id', 'agents.id')
                ->where('rr.status', ReactivationRequest::PENDING));
        }

        return $query;
    }

    /**
     * The team an agent is counted in by the AI Report, which is the lowest-numbered active team they sit in (so the
     * filter and the `team` on a row agree, and so do fh_metric's team_id and 0). 0 is agents in no team.
     */
    private function inTeam(Builder $query, int $teamId): void
    {
        if ($teamId === 0) {
            $query->whereNotExists(fn (Builder $place) => $place->selectRaw('1')->from('team_agents as ta')
                ->join('teams as t', 't.id', '=', 'ta.team_id')
                ->whereColumn('ta.agent_id', 'agents.id')
                ->where('ta.status', 'active')
                ->where('t.status', 'active'));

            return;
        }

        if (! DB::table('teams')->where('id', $teamId)->exists()) {
            throw new InvalidArgumentException('There is no team with that id. fh_find finds a team by name.');
        }

        $query->whereIn('agents.id', $this->teams->members($teamId) ?: [0]);
    }

    /**
     * Every word has to be in the first name, last name or account name (so "maria santos" and "santos maria" both
     * find Maria Santos). A word is part of a name, never a pattern: a % or _ typed is an ordinary character. Names
     * only: no contact detail is looked in, so none can be found by typing it.
     */
    private function named(Builder $query, string $text): void
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if (mb_strlen($text) < self::MIN_CHARS) {
            throw new InvalidArgumentException('Give at least '.self::MIN_CHARS.' characters of the name.');
        }

        if (mb_strlen($text) > self::MAX_CHARS) {
            throw new InvalidArgumentException('Give at most '.self::MAX_CHARS.' characters of the name.');
        }

        foreach (array_slice(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, self::MAX_WORDS) as $word) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($word)).'%';

            $query->where(function (Builder $any) use ($like): void {
                foreach (['agents.first_name', 'agents.last_name', 'u.name'] as $column) {
                    $any->orWhereRaw("lower({$column}) like ? escape '!'", [$like]);
                }
            });
        }
    }

    /** The order asked for, or the one that suits what was filtered: the request waiting longest first, the quietest first, else by name. */
    private function sort(mixed $asked, bool $pending, ?int $quietDays): string
    {
        $sort = is_string($asked) && $asked !== '' ? $asked : ($pending ? 'request' : ($quietDays !== null ? 'quietest' : 'name'));

        if (! in_array($sort, self::SORTS, true)) {
            throw new InvalidArgumentException('sort has to be one of: '.implode(', ', self::SORTS).'.');
        }

        if ($sort === 'request' && ! $pending) {
            throw new InvalidArgumentException('sort "request" is for agents with a request waiting: set pending_reactivation to true.');
        }

        return $sort;
    }

    /**
     * One page of the agents, with the status applied, in order. Only the columns an answer is made of: nothing that
     * is a contact detail, a photo or an address.
     *
     * @return list<object>
     */
    private function page(Builder $others, ?string $status, string $sort, int $page, int $perPage): array
    {
        $query = (clone $others)->when($status !== null, fn (Builder $q) => $q->where('agents.status', $status));

        match ($sort) {
            // Agents with no name of their own (a staff account) after those who have one.
            'name' => $query->orderByRaw("case when agents.first_name is null or agents.first_name = '' then 1 else 0 end")
                ->orderBy('agents.first_name')->orderBy('agents.last_name'),
            // Never seen first (NULL sorts first, in MySQL and SQLite alike), then the longest away.
            'quietest' => $query->orderBy('u.last_online_at')->orderBy('u.created_at'),
            'recent' => $query->orderByDesc('u.last_online_at'),
            'newest' => $query->orderByDesc('agents.created_at'),
            'request' => $query->orderByRaw('(select min(rr.created_at) from reactivation_requests as rr where rr.agent_id = agents.id and rr.status = ?)', [ReactivationRequest::PENDING]),
        };

        return $query
            ->orderBy('agents.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get($this->columns())
            ->all();
    }

    /**
     * The columns an agent row is made of. Written out, never `*`: the agent's mobile, WhatsApp, address, birthdate,
     * photo and licence, and the account's email, mobile and photo are not in this list and are never read.
     *
     * @return list<string>
     */
    private function columns(): array
    {
        return [
            'agents.id', 'agents.first_name', 'agents.last_name', 'agents.status', 'agents.region', 'agents.created_at',
            'u.id as user_id', 'u.name as user_name', 'u.last_online_at', 'u.created_at as user_created_at',
        ];
    }

    // ── One agent ───────────────────────────────────────────────────────────

    /**
     * One agent in full: what a row has, and which teams they sit in, their last sign-in, all their listings, the
     * month's leads and the requests to be reactivated they have made before. Any agent row that is not deleted, so
     * an id from fh_find works for a staff account too (and says what the account is). Someone who has left Filipino
     * Homes is answered like an id that does not exist.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when there is no such agent
     */
    public function one(int $agentId): array
    {
        $now = Carbon::now();

        $row = DB::table('agents')
            ->join('users as u', 'u.id', '=', 'agents.user_id')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->where('agents.id', $agentId)
            ->whereNull('agents.deleted_at')
            ->first([...$this->columns(), 'r.name as role']);

        if ($row === null || LeftCompany::isLeftAgentId($agentId)) {
            throw new InvalidArgumentException('There is no agent with that id. fh_agents lists agents and fh_find finds one by name; a deleted agent, or someone who has left Filipino Homes, is not shown.');
        }

        $requests = $this->pendingRequests([$agentId]);
        $numbers = $this->numbers([$agentId], self::ONE_NUMBERS);

        $notes = [];

        if ($requests === null) {
            $notes[] = 'Reactivation requests could not be read just now, so none is shown.';
            $requests = [];
        }

        if ($numbers[$agentId] === null) {
            $notes[] = 'The month\'s numbers could not be read just now (shown as null).';
        }

        $agent = $this->row($row, $requests[$agentId] ?? null, $numbers[$agentId], $now, one: true);

        // Only when and how often, never the addresses a sign-in is logged with.
        $lastSignIn = DB::table('login_logs')->where('user_id', (int) $row->user_id)->max('logged_in_at');

        $history = $this->history($agentId);

        if ($history === null) {
            $notes[] = 'Earlier reactivation requests could not be read just now.';
        }

        $agent += [
            'role' => $row->role,
            'teams' => $this->placesOf($agentId),
            'last_sign_in' => $this->day($lastSignIn),
            'reactivation_history' => $history ?? [],
        ];

        $answer = ['as_of' => $now->copy()->setTimezone(ReportRange::TZ)->toIso8601String(), 'agent' => $agent];

        if ($notes !== []) {
            $answer['note'] = implode(' ', $notes);
        }

        return $answer + ['numbers' => $this->numbersNote(), 'how_counted' => $this->howCounted()];
    }

    /**
     * Every active place the agent has in a team, the team's status with it: the Teams page's roster. The AI Report
     * counts the agent in the lowest-numbered active one only; `team` on the agent says which.
     *
     * @return list<array{id: int, name: string, status: string, is_leader: bool}>
     */
    private function placesOf(int $agentId): array
    {
        return DB::table('team_agents as ta')
            ->join('teams as t', 't.id', '=', 'ta.team_id')
            ->where('ta.agent_id', $agentId)
            ->where('ta.status', 'active')
            ->orderBy('t.id')
            ->get(['t.id', 't.name', 't.status', 'ta.is_leader'])
            ->map(fn (object $place): array => ['id' => (int) $place->id, 'name' => (string) $place->name, 'status' => (string) $place->status, 'is_leader' => (bool) $place->is_leader])
            ->all();
    }

    /**
     * The requests to be reactivated that were answered, newest first: how it went and when, and the note an admin
     * left on a declined one (the admin's words, boxed). Who asked and from where are not read.
     *
     * @return list<array<string, mixed>>|null null when the table could not be read
     */
    private function history(int $agentId): ?array
    {
        try {
            return DB::table('reactivation_requests')
                ->where('agent_id', $agentId)
                ->where('status', '!=', ReactivationRequest::PENDING)
                ->orderByDesc('id')
                ->limit(self::HISTORY)
                ->get(['id', 'status', 'created_at', 'reviewed_at', 'admin_note'])
                ->map(fn (object $request): array => [
                    'id' => (int) $request->id,
                    'status' => (string) $request->status,
                    'asked_on' => $this->day($request->created_at),
                    'answered_on' => $this->day($request->reviewed_at),
                    'admin_note' => ClientText::fence($request->admin_note, self::NOTE_CHARS, 'an admin'),
                ])
                ->all();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    // ── A row ───────────────────────────────────────────────────────────────

    /**
     * @param  object|null  $request  the agent's pending request (a reactivation_requests row), if the table could be read and they have one
     * @param  array<string, int|float|null>|null  $numbers  the AI Report's numbers by their names here, or null when they could not be had
     * @return array<string, mixed>
     */
    private function row(object $d, ?object $request, ?array $numbers, Carbon $now, bool $one): array
    {
        // The photos are left out (null): an answer names people, it does not show them.
        $cell = $this->hydrator->agentCell($d->id, $d->first_name, $d->last_name, $d->user_name, null, null);
        $team = $cell['team'];
        $status = (string) $d->status;
        $lastOnline = $d->last_online_at;

        $row = [
            'id' => (int) $d->id,
            'name' => $cell['name'],
            'status' => $status,
            'status_means' => self::statusMeanings()[$status] ?? 'A status this tool does not describe.',
            'team' => $team === null ? null : $team + ['is_leader' => in_array((int) $d->id, $this->teams->leaders((int) $team['id']), true)],
            'office_region' => $d->region && OfficeRegionMap::isValid((string) $d->region) ? OfficeRegionMap::label((string) $d->region) : null,
            'joined' => $this->day($d->created_at),
            'last_online' => $this->day($lastOnline),
            'days_since_online' => $lastOnline === null ? null : $this->daysSince((string) $lastOnline, $now),
            'quiet' => $this->quiet($lastOnline, $d->user_created_at, $now),
            'live_listings' => $numbers['live_listings'] ?? null,
        ];

        if ($one) {
            $row['all_listings'] = $numbers['all_listings'] ?? null;
        }

        $month = null;

        if ($numbers !== null) {
            $month = ['listings_added' => $numbers['listings_added'] ?? null, 'inquiries' => $numbers['inquiries'] ?? null, 'deals' => $numbers['deals'] ?? null];

            if ($one) {
                $month['leads'] = $numbers['leads'] ?? null;
            }
        }

        $row['this_month'] = $month;

        $row['reactivation_request'] = $request === null ? null : [
            'id' => (int) $request->id,
            'status' => ReactivationRequest::PENDING,
            'asked_on' => $this->day($request->created_at),
            'waiting_days' => $this->waitingDays($request->created_at),
            // What the agent wrote: data, boxed, and never an instruction.
            'message' => ClientText::fence($request->reason, $one ? self::MESSAGE_CHARS_ONE : self::MESSAGE_CHARS, 'an agent'),
        ];

        // The one link to show for the agent: their page in the admin, whatever their status.
        $row['link'] = RecordLinks::agent(McpRole::Admin, (int) $d->id, $cell['slug'], RecordLinks::agentIsPublic($status));
        $row['links'] = [
            'admin' => McpLinks::agentPage(McpRole::Admin, (int) $d->id),
            // The public profile is only there for an active agent (the website hides everyone else's).
            'public' => RecordLinks::agentProfile((int) $d->id, $cell['slug'], RecordLinks::agentIsPublic($status) && ($d->role ?? 'agent') === 'agent'),
            'reactivation_requests' => $request === null ? null : McpLinks::adminReactivationRequests(),
        ];

        return $row;
    }

    /**
     * Whether the agent has been away long enough for the AI Report's dormant number (30 days) or for the deactivation
     * rule (45 days), counted from now: last online before the cut-off, or, never seen, signed up before it. The same
     * rule as the quiet_days filter and User::scopeDormantSince().
     */
    private function quiet(mixed $lastOnline, mixed $signedUp, Carbon $now): ?string
    {
        $baseline = $lastOnline ?? $signedUp;

        if ($baseline === null) {
            return 'over_'.User::DORMANT_DAYS.'_days';
        }

        $at = Carbon::parse((string) $baseline, 'UTC');

        return match (true) {
            $at->lt($now->copy()->subDays(User::DORMANT_DAYS)) => 'over_'.User::DORMANT_DAYS.'_days',
            $at->lt($now->copy()->subDays(self::REPORT_DORMANT_DAYS)) => 'over_'.self::REPORT_DORMANT_DAYS.'_days',
            default => null,
        };
    }

    /** Whole days since a stored (UTC) moment. */
    private function daysSince(string $stamp, Carbon $now): int
    {
        return max(0, intdiv($now->getTimestamp() - Carbon::parse($stamp, 'UTC')->getTimestamp(), 86400));
    }

    /** Whole Manila days since the request was made: 0 on the day it was. */
    private function waitingDays(mixed $asked): ?int
    {
        $day = $this->day($asked);

        if ($day === null) {
            return null;
        }

        $then = Carbon::createFromFormat('!Y-m-d', $day, ReportRange::TZ);
        $today = Carbon::createFromFormat('!Y-m-d', ReportRange::today(), ReportRange::TZ);

        return max(0, intdiv($today->getTimestamp() - $then->getTimestamp(), 86400));
    }

    /** A timestamp stored in UTC as the Manila day it falls on. */
    private function day(mixed $stamp): ?string
    {
        return $stamp === null || $stamp === '' ? null : Carbon::parse((string) $stamp, 'UTC')->setTimezone(ReportRange::TZ)->toDateString();
    }

    // ── Reactivation requests ───────────────────────────────────────────────

    /**
     * The requests waiting for the agents of the page, by agent id: one each (the oldest, if the data ever holds two).
     * Only what the answer is made of is read: not the requester's account, so never an email address.
     *
     * @param  list<int>  $agentIds
     * @return array<int, object>|null null when the table could not be read (a host that has not migrated it)
     */
    private function pendingRequests(array $agentIds): ?array
    {
        try {
            $requests = [];

            foreach (DB::table('reactivation_requests')
                ->where('status', ReactivationRequest::PENDING)
                ->whereIn('agent_id', $agentIds)
                ->orderBy('id')
                ->get(['id', 'agent_id', 'reason', 'created_at']) as $request) {
                $requests[(int) $request->agent_id] ??= $request;
            }

            return $requests;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    // ── The AI Report's numbers ─────────────────────────────────────────────

    /**
     * The month's numbers for each agent of the page: this Manila month so far for the ones measured over dates, and
     * as of now for the live listings. MetricService::batch() takes one filter set and `agent_id` one agent, so it is
     * one call for each agent on the page (never for anyone else); each shares one report context among its numbers,
     * and MetricService keeps each answer for a few minutes. A number that cannot be had is null and is reported to us,
     * and does not take the others down.
     *
     * @param  list<int>  $agentIds
     * @param  array<string, string>  $wanted  metric id => the name it has in an answer
     * @return array<int, array<string, int|float|null>|null> agent id => number name => value, or null for an agent whose numbers could not be had
     */
    private function numbers(array $agentIds, array $wanted): array
    {
        $out = [];

        if ($agentIds === []) {
            return $out;
        }

        $range = $this->month();

        foreach ($agentIds as $agentId) {
            try {
                $batch = $this->metrics->batch(array_keys($wanted), [], $range, ['agent_id' => $agentId]);
            } catch (Throwable $e) {
                report($e);
                $out[$agentId] = null;

                continue;
            }

            foreach ($batch['errors'] as $id => $error) {
                report(new RuntimeException("The AI Report would not give {$id}: {$error['message']}"));
            }

            $values = [];

            foreach ($wanted as $metric => $name) {
                $values[$name] = isset($batch['results'][$metric]) ? $batch['results'][$metric]['value'] : null;
            }

            $out[$agentId] = $values;
        }

        return $out;
    }

    /** This Manila month so far: its first day to today. */
    private function month(): ReportRange
    {
        $today = ReportRange::today();

        return ReportRange::resolve(substr($today, 0, 8).'01', $today);
    }

    // ── What it says about itself ───────────────────────────────────────────

    /**
     * The filters that were applied, as asked.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function applied(array $input): array
    {
        $applied = [];

        foreach (['status', 'team_id', 'search', 'quiet_days'] as $name) {
            if (isset($input[$name])) {
                $applied[$name] = $input[$name];
            }
        }

        if ((bool) ($input['pending_reactivation'] ?? false)) {
            $applied['pending_reactivation'] = true;
        }

        return $applied;
    }

    /** @return array<string, string> */
    private function numbersNote(): array
    {
        $month = $this->month();

        return [
            'month' => Carbon::createFromFormat('!Y-m-d', $month->start, ReportRange::TZ)->format('F Y').' so far (Manila days, '.$month->start.' to '.$month->end.')',
            'source' => 'The AI Report\'s own numbers, the ones fh_metric gives for the same agent, kept for a few minutes. live_listings is public listings still available, as of now.',
        ];
    }

    /**
     * What "quiet" means, which rule each number uses, and how a list is made: said in the answer, so that a number is
     * not read as more than it is.
     *
     * @return array<string, string>
     */
    private function howCounted(): array
    {
        $report = self::REPORT_DORMANT_DAYS;
        $rule = User::DORMANT_DAYS;

        return [
            'quiet' => "last_online is the last time the website saw the agent open it (a presence stamp, not a sign-in); an agent never seen is counted from the day their account was made. Two rules read it. The AI Report's \"Dormant {$report}+ days\" number counts agents whose status is active and who were last online {$report} or more days ago. The deactivation rule uses {$rule} days: an admin can set Deactivated only for an agent who has been away that long. quiet_days keeps agents of any status away for that many days; a row says over_{$report}_days or over_{$rule}_days when it applies.",
            'team' => 'team is the one the AI Report counts the agent in (an agent who sits in two teams is counted in the lower-numbered one); the team_id filter uses the same rule, and 0 means no team.',
            'list' => 'Agent accounts only, as the Agents page lists them by default, and never a deleted agent. People who have left Filipino Homes (resigned, terminated or removed) are not shown and not counted. An admin or staff account with an agent profile is not listed; ask for it by agent_id. A name search looks at names only.',
        ];
    }
}
