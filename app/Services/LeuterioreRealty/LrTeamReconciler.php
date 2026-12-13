<?php

namespace App\Services\LeuterioreRealty;

use App\Models\TeamAgent;
use App\Models\User;
use App\Support\LrTeamSchema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Compares the team Leuterio Realty has each agent on with the team Filipino Homes has them on, and applies a difference
 * when it is told to.
 *
 * It works from what was RECORDED (agents.lr_team_*, written by LrEmploymentRecorder from the hourly status sync and at
 * sign-in). It never asks LR anything, so it is safe to call from a report, a web page or inside a transaction.
 *
 * ─── One set of rules, three callers ────────────────────────────────────────
 *   agents:apply-lr-teams   the report, and the reviewed apply (--force).
 *   the admin "LR Match" page   the same differences, applied one by one or a page at a time.
 *   sign-in (TeamSyncService)   additive only: join, move, and leader when the team has none.
 *
 * ─── Outcomes (one per agent) ───────────────────────────────────────────────
 *   in_sync          nothing to do.
 *   join             LR names a team FH has, and the agent has no membership (or an inactive one on that same team).
 *   move             the agent's one membership is on another team.
 *   leader_on        right team; LR says leader, FH does not, and the team has no leader.
 *   leader_change    as leader_on, but the team has a leader LR says is NOT its leader: a swap.
 *   leader_off       right team; FH says leader, LR does not.
 *   — reported, never applied —
 *   leader_conflict  the team has a leader LR does not contradict (not in LR, not checked, held, or also a leader there).
 *   lr_team_unknown  LR names a team FH does not have.   lr_team_closed  FH has it, but resigned or inactive.
 *   ambiguous_team   several active FH teams answer to that name or LR id.
 *   multi_team       the agent has more than one membership row; which one counts differs between screens.
 *   lr_no_team       LR has the agent on no team, FH has them on one.
 *   held             an admin set this agent's team by hand after LR last changed its mind (see `wanted` for what LR says).
 *   not_in_lr · not_checked · stale   LR does not know the address · never asked, the lookup failed, or the team was not
 *                    recorded yet · the record is older than lr_teams.max_record_age_days.
 *
 * ─── Rules ──────────────────────────────────────────────────────────────────
 * - An FH team is matched by LR's team id when FH has it (teams.lr_team_id), else by name: trimmed, inner spaces collapsed,
 *   lowercased — in PHP, because MySQL's collation already ignores case and SQLite's does not, and a test must not pass on
 *   one and mean something else on the other. Prefixes are never stripped: "LR Realty Masters" and "Realty Masters" are two teams.
 * - An agent's team is their ONE team_agents row, updated in place. Screens disagree about which row counts when there are
 *   several (the first of any status, the first active, the lowest active team id), so adding a second row would leave some
 *   of them showing the old team. More than one row is reported and left to a person.
 * - An admin's choice sticks: agents.team_admin_set_at (stamped by TeamAgentController) holds the agent until LR's own
 *   answer changes afterwards. A rule that re-applied every run would undo the admin's fix and the admin could never win.
 * - A team has one leader. Making someone a leader is only automatic when the team has none; replacing one needs LR to say
 *   the incumbent is not its leader, and is never done at sign-in.
 */
class LrTeamReconciler
{
    public const IN_SYNC = 'in_sync';

    public const JOIN = 'join';

    public const MOVE = 'move';

    public const LEADER_ON = 'leader_on';

    public const LEADER_CHANGE = 'leader_change';

    public const LEADER_OFF = 'leader_off';

    public const LEADER_CONFLICT = 'leader_conflict';

    public const LR_TEAM_UNKNOWN = 'lr_team_unknown';

    public const LR_TEAM_CLOSED = 'lr_team_closed';

    public const AMBIGUOUS_TEAM = 'ambiguous_team';

    public const MULTI_TEAM = 'multi_team';

    public const LR_NO_TEAM = 'lr_no_team';

    public const HELD = 'held';

    public const NOT_IN_LR = 'not_in_lr';

    public const NOT_CHECKED = 'not_checked';

    public const STALE = 'stale';

    /** Every outcome, in the order a report lists them. */
    public const OUTCOMES = [
        self::IN_SYNC, self::JOIN, self::MOVE, self::LEADER_ON, self::LEADER_CHANGE, self::LEADER_OFF,
        self::LEADER_CONFLICT, self::LR_TEAM_UNKNOWN, self::LR_TEAM_CLOSED, self::AMBIGUOUS_TEAM, self::MULTI_TEAM,
        self::LR_NO_TEAM, self::HELD, self::NOT_IN_LR, self::NOT_CHECKED, self::STALE,
    ];

    /** What apply() will do. Everything else is a report line. */
    public const APPLICABLE = [self::JOIN, self::MOVE, self::LEADER_ON, self::LEADER_CHANGE, self::LEADER_OFF];

    /** What sign-in may do: nothing that takes a leader's flag away or replaces a leader. */
    public const ADDITIVE = [self::JOIN, self::MOVE, self::LEADER_ON];

    /** The outcomes a person should look at: FH and LR disagree, or something stops them being compared. */
    public const DIFFERENCES = [
        self::JOIN, self::MOVE, self::LEADER_ON, self::LEADER_CHANGE, self::LEADER_OFF, self::LEADER_CONFLICT,
        self::LR_TEAM_UNKNOWN, self::LR_TEAM_CLOSED, self::AMBIGUOUS_TEAM, self::MULTI_TEAM, self::LR_NO_TEAM, self::HELD,
    ];

    /** The audit source of every change made here from a report or the admin page; sign-in passes its own. */
    public const SOURCE = 'lr_team_sync';

    /** @var Collection<int, array<string, mixed>>|null every role=agent agent, classified (one pass a request) */
    private ?Collection $everyone = null;

    /** False until the migration has run (2026_12_13_000006): callers then report "waiting" and change nothing. */
    public function ready(): bool
    {
        return LrTeamSchema::ready();
    }

    /** How a team name is compared: trimmed (line breaks too), inner whitespace collapsed, lowercased. */
    public static function normalize(?string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));
    }

    // ── classifying ─────────────────────────────────────────────────────────

    /**
     * Where one agent stands, read fresh from the database (any role: the caller decides whether a non-agent may be acted
     * on). Null when there is no such agent, or the migration has not run.
     *
     * @return array<string, mixed>|null the row described on rowFor()
     */
    public function classify(int $agentId): ?array
    {
        if (! $this->ready()) {
            return null;
        }

        $agent = $this->agents()->where('a.id', $agentId)->first();

        if ($agent === null) {
            return null;
        }

        $context = $this->context([$agentId]);

        return $this->rowFor($agent, $context['memberships'][$agentId] ?? [], $context);
    }

    /**
     * Every agent of role `agent` (removed ones excluded), classified. One pass over the roster: the agents, every
     * membership and every team are read once and compared in memory, never a query per agent. Remembered for the rest of
     * the request; forget() after a change.
     *
     * @return Collection<int, array<string, mixed>> keyed by agent id
     */
    public function all(): Collection
    {
        if ($this->everyone !== null) {
            return $this->everyone;
        }

        if (! $this->ready()) {
            return $this->everyone = collect();
        }

        $agents = $this->agents()->where('r.name', 'agent')->orderBy('a.id')->get();
        $context = $this->context(null, $agents->keyBy('id')->all());

        return $this->everyone = $agents
            ->mapWithKeys(fn (object $agent) => [(int) $agent->id => $this->rowFor($agent, $context['memberships'][(int) $agent->id] ?? [], $context)]);
    }

    /** Drop what all() remembered (after an apply, so the next report is current). */
    public function forget(): void
    {
        $this->everyone = null;
    }

    // ── reports ─────────────────────────────────────────────────────────────

    /**
     * How many agents stand at each outcome, every outcome present (0 when none).
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = array_fill_keys(self::OUTCOMES, 0);

        foreach ($this->all() as $row) {
            $counts[$row['outcome']]++;
        }

        return $counts;
    }

    /**
     * What LR's lookups say across the roster (role `agent`), for the tiles: known to LR, not known, the lookup failed,
     * never asked. Straight from agents.lr_employment_lookup; it needs no team column, so it answers before the migration too.
     *
     * @return array{found: int, not_found: int, error: int, never: int}
     */
    public function tiles(): array
    {
        $byLookup = DB::table('agents as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->where('r.name', 'agent')
            ->whereNull('a.deleted_at')
            ->selectRaw("COALESCE(a.lr_employment_lookup, 'never') as k, COUNT(*) as n")
            ->groupBy('k')
            ->pluck('n', 'k');

        return [
            'found' => (int) ($byLookup[LrApiService::LOOKUP_FOUND] ?? 0),
            'not_found' => (int) ($byLookup[LrApiService::LOOKUP_NOT_FOUND] ?? 0),
            'error' => (int) ($byLookup[LrApiService::LOOKUP_ERROR] ?? 0),
            'never' => (int) ($byLookup['never'] ?? 0),
        ];
    }

    /**
     * The agents whose outcome is one of `outcome` (a key or a list; default: every difference), narrowed by `q` (in the
     * agent's name or email, or either team's name) and `held` (true/false), one page at a time. Applicable outcomes first,
     * then by agent id, so a page is stable between requests.
     *
     * @param  array{outcome?: string|list<string>|null, q?: ?string, held?: ?bool}  $filters
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public function differences(array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $rows = $this->filtered($filters)->values();

        $perPage = max(1, min(200, $perPage));
        $page = max(1, $page);

        return [
            'data' => $rows->forPage($page, $perPage)->values()->all(),
            'total' => $rows->count(),
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => max(1, (int) ceil($rows->count() / $perPage)),
        ];
    }

    /**
     * The same selection as differences(), every row (the command's report and its CSV).
     *
     * @param  array{outcome?: string|list<string>|null, q?: ?string, held?: ?bool}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function filtered(array $filters = []): Collection
    {
        $wanted = $filters['outcome'] ?? null;
        $outcomes = $wanted === null || $wanted === '' || $wanted === []
            ? self::DIFFERENCES
            : array_values(array_intersect(self::OUTCOMES, (array) $wanted));

        $q = self::normalize($filters['q'] ?? '');
        $held = $filters['held'] ?? null;

        $order = array_flip(self::OUTCOMES);

        return $this->all()
            ->filter(function (array $row) use ($outcomes, $q, $held) {
                if (! in_array($row['outcome'], $outcomes, true)) {
                    return false;
                }

                if ($held !== null && $row['held'] !== (bool) $held) {
                    return false;
                }

                if ($q === '') {
                    return true;
                }

                $haystack = self::normalize(implode(' ', [
                    $row['name'], (string) $row['email'], (string) ($row['fh_team']['name'] ?? ''), (string) ($row['lr_team']['name'] ?? ''),
                ]));

                return str_contains($haystack, $q);
            })
            ->sortBy(fn (array $row) => [$order[$row['outcome']], $row['agent_id']])
            ->values();
    }

    /**
     * The teams LR names that FH does not have, with how many agents name each: what to create (or link to an existing FH
     * team under another name) before those agents can be matched. Most agents first.
     *
     * @return list<array{name: string, lr_team_id: ?int, agents: int}>
     */
    public function unknownTeams(): array
    {
        return $this->all()
            ->where('outcome', self::LR_TEAM_UNKNOWN)
            ->groupBy(fn (array $row) => ($row['lr_team']['id'] ?? null) !== null ? 'id:'.$row['lr_team']['id'] : 'name:'.self::normalize($row['lr_team']['name']))
            ->map(fn (Collection $rows) => [
                'name' => (string) $rows->first()['lr_team']['name'],
                'lr_team_id' => $rows->first()['lr_team']['id'],
                'agents' => $rows->count(),
            ])
            ->sortBy([['agents', 'desc'], ['name', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Active FH teams that share a name once it is normalised. An agent LR puts on such a name is "ambiguous" until one of
     * the teams is renamed, closed or linked by LR id.
     *
     * @return list<array{name: string, teams: list<array{id: int, name: string}>}>
     */
    public function duplicateTeamNames(): array
    {
        return DB::table('teams')->where('status', 'active')->orderBy('id')->get(['id', 'name'])
            ->groupBy(fn (object $team) => self::normalize($team->name))
            ->filter(fn (Collection $teams, string $name) => $name !== '' && $teams->count() > 1)
            ->map(fn (Collection $teams, string $name) => [
                'name' => $name,
                'teams' => $teams->map(fn (object $team) => ['id' => (int) $team->id, 'name' => (string) $team->name])->values()->all(),
            ])
            ->values()
            ->all();
    }

    // ── an admin's choice ───────────────────────────────────────────────────

    /**
     * An admin just added, changed or removed this agent's team by hand: hold the agent until LR's answer changes. Straight
     * to the table (no audit row, updated_at untouched: agent pages and sitemaps read it). Never throws.
     */
    public function markAdminSet(int $agentId): void
    {
        $this->stamp($agentId, now());
    }

    /** Give the agent back to LR: the next report compares them again. */
    public function release(int $agentId): void
    {
        $this->stamp($agentId, null);
    }

    private function stamp(int $agentId, ?Carbon $when): void
    {
        if (! $this->ready()) {
            return;
        }

        try {
            DB::table('agents')->where('id', $agentId)->update(['team_admin_set_at' => $when]);
            $this->forget();
        } catch (\Throwable $e) {
            Log::warning('LR team: could not stamp an admin\'s team choice', ['agent_id' => $agentId, 'error' => substr($e->getMessage(), 0, 300)]);
        }
    }

    // ── applying ────────────────────────────────────────────────────────────

    /**
     * Apply ONE agent's difference, if it is still the difference the caller saw.
     *
     * In a transaction with the agent, their membership and the team's leader rows locked, the agent is classified again;
     * anything else than `$expected` (or an `$expect` value that no longer holds) is skipped, never forced. So a report
     * that is hours old, two admins pressing the same row, or an admin moving the agent meanwhile cannot apply a stale
     * decision.
     *
     * Written through the TeamAgent model so each change is audited under `$source`. The CLI must switch
     * `audit.console` on before any model boots (agents:apply-lr-teams does), or the change leaves no audit row.
     *
     * @param  string  $expected  one of APPLICABLE
     * @param  array{fh_team_id?: ?int, lr_team_name?: ?string, lr_is_leader?: ?bool}|null  $expect  what the caller was
     *                                                                                               shown; only the keys given are compared
     * @param  User|null  $actor  who asked (for the log line; the audit row takes the signed-in user by itself)
     * @param  bool  $additive  the sign-in rule: only ADDITIVE outcomes, any role, never a move that takes a leader away
     *                          from the team they lead, and never a switched-off membership switched back on
     * @return array{applied: bool, outcome: ?string, reason: ?string, row: ?array<string, mixed>} reason when skipped:
     *                                                                                             not_ready | not_applicable | not_additive | gone | not_agent | held | changed | leads_current_team | inactive_membership
     */
    public function apply(int $agentId, string $expected, ?array $expect = null, ?User $actor = null, string $source = self::SOURCE, bool $additive = false): array
    {
        if (! $this->ready()) {
            return $this->skipped('not_ready');
        }

        if (! in_array($expected, self::APPLICABLE, true)) {
            return $this->skipped('not_applicable');
        }

        if ($additive && ! in_array($expected, self::ADDITIVE, true)) {
            return $this->skipped('not_additive');
        }

        $result = DB::transaction(function () use ($agentId, $expected, $expect, $source, $additive): array {
            // Lock order: the agent, then their memberships, then the target team's leaders. Every caller goes through here.
            if (DB::table('agents')->where('id', $agentId)->whereNull('deleted_at')->lockForUpdate()->value('id') === null) {
                return $this->skipped('gone');
            }

            DB::table('team_agents')->where('agent_id', $agentId)->lockForUpdate()->get(['id']);

            $row = $this->classify($agentId);

            if ($row === null) {
                return $this->skipped('gone');
            }

            if ($row['outcome'] !== $expected) {
                return $this->skipped($row['outcome'] === self::HELD ? 'held' : 'changed', $row);
            }

            // Promoted to admin or secretary since the report: the roster the report covers is role `agent` only.
            if (! $additive && $row['role'] !== 'agent') {
                return $this->skipped('not_agent', $row);
            }

            if (! $this->stillAsShown($row, $expect)) {
                return $this->skipped('changed', $row);
            }

            if ($additive) {
                // Moving a leader takes their team's leader away: a displacement, so not for sign-in.
                if ($expected === self::MOVE && ($row['fh_team']['is_leader'] ?? false)) {
                    return $this->skipped('leads_current_team', $row);
                }

                // A membership somebody once switched off (before admin choices were stamped, nothing says who or why)
                // is not switched back on by a sign-in; the reviewed apply can.
                if ($row['fh_team'] !== null && $row['fh_team']['membership_status'] !== 'active') {
                    return $this->skipped('inactive_membership', $row);
                }
            }

            return $this->write($row, $source);
        });

        if ($result['applied']) {
            $this->forget();
            Log::info('LR team: applied', [
                'agent_id' => $agentId,
                'outcome' => $expected,
                'source' => $source,
                'by' => $actor?->id,
            ]);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{applied: bool, outcome: ?string, reason: ?string, row: ?array<string, mixed>}
     */
    private function write(array $row, string $source): array
    {
        $agentId = (int) $row['agent_id'];
        $target = $row['target'];
        $name = $row['name'];

        $membership = $row['fh_team'] !== null ? TeamAgent::query()->lockForUpdate()->find($row['fh_team']['row_id']) : null;

        // The team's other active leaders, locked: "one leader per team" is decided on what is there NOW.
        $leaders = TeamAgent::query()
            ->where('team_id', $target['id'])
            ->where('is_leader', true)
            ->where('status', 'active')
            ->where('agent_id', '!=', $agentId)
            ->lockForUpdate()
            ->get();

        $lrLeader = (bool) $row['lr_team']['is_leader'];

        switch ($row['outcome']) {
            case self::JOIN:
            case self::MOVE:
                // Their leader flag follows LR only when that leaves the team with one leader; otherwise they arrive as a
                // member, and the leader question shows up on the next report as its own line.
                $asLeader = $lrLeader && $leaders->isEmpty();
                $from = $row['fh_team']['name'] ?? null;

                $membership ??= new TeamAgent(['agent_id' => $agentId]);
                $membership->fill(['team_id' => $target['id'], 'is_leader' => $asLeader, 'status' => 'active']);
                $this->save($membership, $source, $row['outcome'] === self::MOVE && $from !== null
                    ? "LR team: {$name} moved from {$from} to {$target['name']}".($asLeader ? ' as its leader' : '')
                    : "LR team: {$name} joined {$target['name']}".($asLeader ? ' as its leader' : ''));
                break;

            case self::LEADER_ON:
                if ($membership === null || $leaders->isNotEmpty()) {
                    return $this->skipped('changed', $row);
                }

                $membership->is_leader = true;
                $this->save($membership, $source, "LR team: {$name} now leads {$target['name']}");
                break;

            case self::LEADER_CHANGE:
                // Exactly the incumbent the report named, and nobody else.
                if ($membership === null || $leaders->count() !== 1 || (int) $leaders->first()->agent_id !== (int) ($row['displaces']['agent_id'] ?? 0)) {
                    return $this->skipped('changed', $row);
                }

                $incumbent = $leaders->first();
                $incumbent->is_leader = false;
                $this->save($incumbent, $source, "LR team: {$row['displaces']['name']} no longer leads {$target['name']} (LR names {$name})");

                $membership->is_leader = true;
                $this->save($membership, $source, "LR team: {$name} now leads {$target['name']} in place of {$row['displaces']['name']}");
                break;

            case self::LEADER_OFF:
                if ($membership === null) {
                    return $this->skipped('changed', $row);
                }

                $membership->is_leader = false;
                $this->save($membership, $source, "LR team: {$name} no longer leads {$target['name']}");
                break;
        }

        return ['applied' => true, 'outcome' => $row['outcome'], 'reason' => null, 'row' => $row];
    }

    private function save(TeamAgent $membership, string $source, string $description): void
    {
        $membership->auditSource = $source;
        $membership->auditDescription = mb_substr($description, 0, 480);
        $membership->save();
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $expect
     */
    private function stillAsShown(array $row, ?array $expect): bool
    {
        if ($expect === null) {
            return true;
        }

        if (array_key_exists('fh_team_id', $expect)
            && ($expect['fh_team_id'] === null ? null : (int) $expect['fh_team_id']) !== ($row['fh_team']['id'] ?? null)) {
            return false;
        }

        if (array_key_exists('lr_team_name', $expect)
            && self::normalize((string) $expect['lr_team_name']) !== self::normalize((string) ($row['lr_team']['name'] ?? ''))) {
            return false;
        }

        if (array_key_exists('lr_is_leader', $expect) && $expect['lr_is_leader'] !== null
            && (bool) $expect['lr_is_leader'] !== (bool) ($row['lr_team']['is_leader'] ?? false)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $row
     * @return array{applied: bool, outcome: ?string, reason: ?string, row: ?array<string, mixed>}
     */
    private function skipped(string $reason, ?array $row = null): array
    {
        return ['applied' => false, 'outcome' => $row['outcome'] ?? null, 'reason' => $reason, 'row' => $row];
    }

    // ── the rules ───────────────────────────────────────────────────────────

    /**
     * One agent's row.
     *
     *   agent_id, user_id, name, email (login), role
     *   outcome        one of OUTCOMES
     *   wanted         when outcome is `held`: what LR's answer would otherwise lead to (an APPLICABLE key); else null
     *   fh_team        {id, name, status, is_leader, membership_status, row_id} | null — the membership FH counts
     *   fh_rows        how many team_agents rows the agent has
     *   lr_team        {id, name, is_leader} | null (null until LR's team was recorded; name '' = LR has none)
     *   target         {id, name} | null — the FH team LR's team resolves to
     *   held           an admin set the team by hand after LR last changed
     *   displaces      {agent_id, name} | null — the team's current leader, for leader_change / leader_conflict
     *   checked_at, lr_changed_at, admin_set_at   ISO 8601 | null
     *
     * @param  list<object>  $memberships  the agent's team_agents rows, oldest first
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function rowFor(object $agent, array $memberships, array $context): array
    {
        $agentId = (int) $agent->id;
        $current = $this->currentMembership($memberships, $context['teams']);
        $recorded = $agent->lr_employment_lookup === LrApiService::LOOKUP_FOUND && $agent->lr_team_name !== null;

        $row = [
            'agent_id' => $agentId,
            'user_id' => $agent->user_id !== null ? (int) $agent->user_id : null,
            'name' => trim(trim((string) $agent->first_name).' '.trim((string) $agent->last_name)) ?: (string) ($agent->login_email ?? "Agent #{$agentId}"),
            'email' => $agent->login_email,
            'role' => $agent->role,
            'outcome' => self::IN_SYNC,
            'wanted' => null,
            'fh_team' => $current === null ? null : [
                'id' => (int) $current->team_id,
                'name' => (string) ($context['teams'][(int) $current->team_id]->name ?? "Team #{$current->team_id}"),
                'status' => (string) ($context['teams'][(int) $current->team_id]->status ?? 'unknown'),
                'is_leader' => (bool) $current->is_leader,
                'membership_status' => (string) $current->status,
                'row_id' => (int) $current->id,
            ],
            'fh_rows' => count($memberships),
            'lr_team' => $recorded ? [
                'id' => $agent->lr_team_id !== null ? (int) $agent->lr_team_id : null,
                'name' => (string) $agent->lr_team_name,
                'is_leader' => (bool) $agent->lr_is_leader,
            ] : null,
            'target' => null,
            'held' => $this->isHeld($agent),
            'displaces' => null,
            'checked_at' => $this->iso($agent->lr_employment_checked_at),
            'lr_changed_at' => $this->iso($agent->lr_team_changed_at),
            'admin_set_at' => $this->iso($agent->team_admin_set_at),
        ];

        $verdict = $this->verdict($agent, $memberships, $current, $context, $row);
        $row['target'] = $verdict['target'] ?? null;
        $row['displaces'] = $verdict['displaces'] ?? null;

        // A held agent keeps their team as the admin left it. What LR would otherwise lead to stays visible as `wanted`.
        if ($row['held'] && in_array($verdict['outcome'], self::APPLICABLE, true)) {
            $row['outcome'] = self::HELD;
            $row['wanted'] = $verdict['outcome'];
        } else {
            $row['outcome'] = $verdict['outcome'];
        }

        return $row;
    }

    /**
     * @param  list<object>  $memberships
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $row
     * @return array{outcome: string, target?: array{id: int, name: string}, displaces?: array{agent_id: int, name: string}}
     */
    private function verdict(object $agent, array $memberships, ?object $current, array $context, array $row): array
    {
        if ($agent->lr_employment_lookup === LrApiService::LOOKUP_NOT_FOUND) {
            return ['outcome' => self::NOT_IN_LR];
        }

        // Never asked, the lookup failed (a failure says nothing about the team, so what was recorded is not trusted
        // until LR answers again), or found before the team columns existed.
        if ($row['lr_team'] === null) {
            return ['outcome' => self::NOT_CHECKED];
        }

        if ($this->isStale($agent->lr_employment_checked_at)) {
            return ['outcome' => self::STALE];
        }

        $activeHere = array_values(array_filter($memberships, fn (object $m) => $m->status === 'active'));

        if ($row['lr_team']['name'] === '') {
            return ['outcome' => $activeHere === [] ? self::IN_SYNC : self::LR_NO_TEAM];
        }

        $resolved = $this->resolve($row['lr_team']['id'], $row['lr_team']['name'], $context);

        if ($resolved['team'] === null) {
            return ['outcome' => $resolved['outcome']];
        }

        $target = ['id' => (int) $resolved['team']->id, 'name' => (string) $resolved['team']->name];

        if (count($memberships) > 1) {
            return ['outcome' => self::MULTI_TEAM, 'target' => $target];
        }

        if ($current === null) {
            return ['outcome' => self::JOIN, 'target' => $target];
        }

        if ((int) $current->team_id !== $target['id']) {
            return ['outcome' => self::MOVE, 'target' => $target];
        }

        if ($current->status !== 'active') {
            return ['outcome' => self::JOIN, 'target' => $target];
        }

        $fhLeader = (bool) $current->is_leader;
        $lrLeader = $row['lr_team']['is_leader'];

        if ($fhLeader === $lrLeader) {
            return ['outcome' => self::IN_SYNC, 'target' => $target];
        }

        if (! $lrLeader) {
            return ['outcome' => self::LEADER_OFF, 'target' => $target];
        }

        $others = array_values(array_filter($context['leaders'][$target['id']] ?? [], fn (int $id) => $id !== (int) $agent->id));

        if ($others === []) {
            return ['outcome' => self::LEADER_ON, 'target' => $target];
        }

        $incumbent = $this->person($others[0], $context);
        $displaces = ['agent_id' => $others[0], 'name' => $incumbent['name']];

        // A swap only when there is ONE incumbent and LR itself says they do not lead this team. LR being silent about
        // them (not found, not checked, stale) is not "not a leader": most agents are not in LR under their address.
        $swap = count($others) === 1
            && $incumbent['record'] !== null
            && ! $this->isHeld($incumbent['record'])
            && $this->lrSaysNotLeaderOf($incumbent['record'], $target['id'], $context);

        return ['outcome' => $swap ? self::LEADER_CHANGE : self::LEADER_CONFLICT, 'target' => $target, 'displaces' => $displaces];
    }

    /**
     * The FH team LR's team is: by LR's id when an FH team carries it, else by normalised name. One active team answers →
     * that team. None active but a closed one → closed. Several active → ambiguous. Nothing → unknown.
     *
     * @param  array<string, mixed>  $context
     * @return array{team: ?object, outcome: ?string}
     */
    private function resolve(?int $lrTeamId, string $lrTeamName, array $context): array
    {
        $candidates = $lrTeamId !== null ? ($context['byLrId'][$lrTeamId] ?? []) : [];

        if ($candidates === []) {
            $candidates = $context['byName'][self::normalize($lrTeamName)] ?? [];
        }

        if ($candidates === []) {
            return ['team' => null, 'outcome' => self::LR_TEAM_UNKNOWN];
        }

        $active = array_values(array_filter($candidates, fn (object $team) => $team->status === 'active'));

        return match (count($active)) {
            0 => ['team' => null, 'outcome' => self::LR_TEAM_CLOSED],
            1 => ['team' => $active[0], 'outcome' => null],
            default => ['team' => null, 'outcome' => self::AMBIGUOUS_TEAM],
        };
    }

    /** LR knows this person (a fresh, found record with a team answer) and does not have them leading `$teamId`. */
    private function lrSaysNotLeaderOf(object $record, int $teamId, array $context): bool
    {
        if ($record->lr_employment_lookup !== LrApiService::LOOKUP_FOUND || $record->lr_team_name === null || $this->isStale($record->lr_employment_checked_at)) {
            return false;
        }

        if (! (bool) $record->lr_is_leader || (string) $record->lr_team_name === '') {
            return true;
        }

        // A leader in LR, but of which team? Only "certainly another one" counts.
        $theirs = $this->resolve($record->lr_team_id !== null ? (int) $record->lr_team_id : null, (string) $record->lr_team_name, $context);

        return $theirs['team'] !== null && (int) $theirs['team']->id !== $teamId;
    }

    /**
     * The membership FH counts for an agent with one row: that row. With several, the report shows the one the reports
     * count (the lowest active team id among active memberships), else the oldest row; nothing is applied either way.
     *
     * @param  list<object>  $memberships
     * @param  array<int, object>  $teams
     */
    private function currentMembership(array $memberships, array $teams): ?object
    {
        if ($memberships === []) {
            return null;
        }

        if (count($memberships) === 1) {
            return $memberships[0];
        }

        $counted = array_values(array_filter($memberships, fn (object $m) => $m->status === 'active' && ($teams[(int) $m->team_id]->status ?? null) === 'active'));
        usort($counted, fn (object $a, object $b) => (int) $a->team_id <=> (int) $b->team_id);

        return $counted[0] ?? $memberships[0];
    }

    /** An admin set the team by hand after LR last changed its answer — or at all, when LR's answer has never changed. */
    private function isHeld(object $agent): bool
    {
        if (($agent->team_admin_set_at ?? null) === null) {
            return false;
        }

        return ($agent->lr_team_changed_at ?? null) === null
            || Carbon::parse($agent->team_admin_set_at)->gt(Carbon::parse($agent->lr_team_changed_at));
    }

    private function isStale(?string $checkedAt): bool
    {
        return $checkedAt === null
            || Carbon::parse($checkedAt)->lt(now()->subDays(max(1, (int) config('lr_teams.max_record_age_days', 8))));
    }

    private function iso(?string $at): ?string
    {
        return $at === null ? null : Carbon::parse($at)->toIso8601String();
    }

    // ── reading ─────────────────────────────────────────────────────────────

    /** Agents with their login email and role; removed agents excluded. */
    private function agents(): Builder
    {
        return DB::table('agents as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->whereNull('a.deleted_at')
            ->select([
                'a.id', 'a.user_id', 'a.first_name', 'a.last_name',
                'a.lr_employment_lookup', 'a.lr_employment_checked_at',
                'a.lr_team_id', 'a.lr_team_name', 'a.lr_is_leader', 'a.lr_team_changed_at', 'a.team_admin_set_at',
                'u.email as login_email', 'r.name as role',
            ]);
    }

    /**
     * What a classification reads besides the agent: every team (indexed by id, by LR id and by normalised name), every
     * team's active leaders, and the memberships of the agents concerned (all of them when `$agentIds` is null).
     *
     * @param  list<int>|null  $agentIds
     * @param  array<int, object>  $records  agent records already loaded, so an incumbent leader is not read twice
     * @return array<string, mixed>
     */
    private function context(?array $agentIds, array $records = []): array
    {
        $teams = [];
        $byLrId = [];
        $byName = [];

        foreach (DB::table('teams')->orderBy('id')->get(['id', 'name', 'status', 'lr_team_id']) as $team) {
            $teams[(int) $team->id] = $team;

            if ($team->lr_team_id !== null) {
                $byLrId[(int) $team->lr_team_id][] = $team;
            }

            $byName[self::normalize($team->name)][] = $team;
        }

        $leaders = [];

        foreach (DB::table('team_agents')->where('is_leader', true)->where('status', 'active')->orderBy('id')->get(['team_id', 'agent_id']) as $leader) {
            $leaders[(int) $leader->team_id][] = (int) $leader->agent_id;
        }

        $memberships = [];
        $rows = DB::table('team_agents')
            ->when($agentIds !== null, fn ($q) => $q->whereIn('agent_id', $agentIds))
            ->whereNotNull('agent_id')
            ->orderBy('id')
            ->get(['id', 'team_id', 'agent_id', 'is_leader', 'status']);

        foreach ($rows as $membership) {
            $memberships[(int) $membership->agent_id][] = $membership;
        }

        // ArrayObject, so an incumbent looked up while classifying one agent is remembered for the next.
        return compact('teams', 'byLrId', 'byName', 'leaders', 'memberships') + ['records' => new \ArrayObject($records)];
    }

    /**
     * A team's current leader, as far as LR's record of THEM goes.
     *
     * @param  array<string, mixed>  $context
     * @return array{name: string, record: ?object}
     */
    private function person(int $agentId, array $context): array
    {
        if (! isset($context['records'][$agentId])) {
            $context['records'][$agentId] = $this->agents()->where('a.id', $agentId)->first() ?? false;
        }

        $record = $context['records'][$agentId] ?: null;

        return [
            'name' => $record === null
                ? "Agent #{$agentId}"
                : (trim(trim((string) $record->first_name).' '.trim((string) $record->last_name)) ?: (string) ($record->login_email ?? "Agent #{$agentId}")),
            'record' => $record,
        ];
    }
}
