<?php

namespace App\Services\Inquiry;

use App\Models\User;
use App\Support\TeamSecretaries;
use App\Support\TeamSecretaryScope;
use App\Support\OfficeRegionMap;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stale listing inquiries: approved, nobody on our side has answered (the Unanswered Inquiries rule: a message from anyone but
 * the client that is not the assistant's), and one of
 *
 *   inactive_agent     the agent holding it has not been seen for `inactive_days` (14): no sign-in and no heartbeat
 *   no_reply           it has waited `reply_hours` (24) since it was approved, or last handed over
 *   agent_unavailable  the agent cannot use the dashboard at all (inactive, resigned, deactivated, terminated, removed)
 *
 * An admin reads every region; a secretary only the inquiries whose agent is in one of THEIR regions (User::secretaryRegions()).
 * "The agent" is whoever holds the inquiry now (conversations.agent_user_id), and their region is agents.region.
 */
class StaleInquiryService
{
    /** The first four are what the page offers; the rest stay valid for anything already calling with them. */
    public const FILTERS = ['stale', 'agent_away', 'reassigned', 'inactive_agent', 'no_reply', 'agent_unavailable', 'all_unanswered'];

    /** How old an inquiry's wait may be and still count as "recent". */
    public const AGES = ['recent', 'older', 'all'];

    public const SORTS = ['newest', 'oldest'];

    /** The table's sortable columns (sort_by), each ascending or descending (dir). */
    public const SORT_COLUMNS = ['waiting', 'client', 'listing', 'agent', 'reason', 'status'];

    /** Rows of one agent shown inside the agent's card before "show more". */
    public const GROUP_ROWS = 5;

    /** @return array{inactive_days: int, reply_hours: int, recent_days: int} */
    public function thresholds(): array
    {
        return [
            'inactive_days' => max(1, (int) config('inquiries.stale.inactive_days', 14)),
            // The same wait the agent's own lock uses (InquiryExpiry).
            'reply_hours' => InquiryExpiry::replyHours(),
            'recent_days' => max(1, (int) config('inquiries.stale.recent_days', 30)),
        ];
    }

    /**
     * The regions a person may read: null = all (an admin), a list for a secretary, and a refusal (403) for anyone else or a
     * secretary with no region.
     *
     * @return list<string>|null
     */
    public function regionsFor(User $actor): array|TeamSecretaryScope|null
    {
        if ($actor->role?->name === 'admin') {
            return null;
        }

        abort_unless($actor->isSecretary(), 403);

        // A team secretary is scoped by their team, not by regions: the scope object stands where the region list would.
        // One who may not work right now (switched off, removed, team inactive) has no scope and is refused.
        if ($actor->isTeamSecretary()) {
            $team = $actor->teamSecretaryScope();
            abort_if($team === null, 403);

            return $team;
        }

        $regions = $actor->secretaryRegions();
        abort_if($regions === [], 403);

        return $regions;
    }

    // ── The queue ───────────────────────────────────────────────────────────

    /**
     * Every approved listing inquiry in scope, with the people joined and no column chosen (see select()).
     *
     * @param  list<string>|TeamSecretaryScope|null  $regions  null = every region
     */
    private function common(array|TeamSecretaryScope|null $regions, ?string $region = null): Builder
    {
        $q = DB::table('conversations as c')
            ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->leftJoin('listings as l', 'l.id', '=', 'ch.type_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'ch.user_id')
            ->leftJoin('users as au', 'au.id', '=', 'c.agent_user_id')
            // The agent's newest profile row, so two rows for one account never double a line.
            ->leftJoin('agents as a', 'a.id', '=', DB::raw('(SELECT MAX(ax.id) FROM agents ax WHERE ax.user_id = c.agent_user_id)'))
            // One team per agent (see teamOfAgent), so a team label, a team filter and a team count always agree.
            ->leftJoinSub($this->teamOfAgent(), 'tm', 'tm.agent_id', '=', 'a.id')
            ->leftJoin('teams as tt', 'tt.id', '=', 'tm.team_id')
            ->where('ch.type', 'listing')
            ->whereNull('ch.deleted_at')
            ->whereNull('c.deleted_at')
            ->where('c.status', 'accepted')
            ->whereNotNull('c.agent_user_id')
            ->whereColumn('ch.user_id', '!=', 'c.agent_user_id');

        if ($regions instanceof TeamSecretaryScope) {
            // A team secretary: the inquiries held by the agents of their team (an empty team holds nothing). The region
            // filter does not apply to them.
            $q->whereIn('c.agent_user_id', $regions->agentUserIds === [] ? [0] : $regions->agentUserIds);

            return $q;
        }

        if ($regions !== null) {
            $q->whereIn('a.region', $regions === [] ? [''] : $regions);
        }

        if ($region !== null && $region !== '') {
            // A secretary asking for a region that is not theirs gets nothing, never that region.
            $q->where('a.region', OfficeRegionMap::isValid($region) ? $region : '');
        }

        return $q;
    }

    /** Nobody on our side has answered: the Unanswered Inquiries test. */
    private function unanswered(Builder $q): Builder
    {
        return $q->whereNotExists(fn ($m) => $m->select(DB::raw(1))
            ->from('messages as m')
            ->whereColumn('m.conversation_id', 'c.id')
            ->whereColumn('m.user_id', '!=', 'ch.user_id')
            ->tap(fn ($m) => AgentSideReply::scope($m, 'm')));
    }

    private function inactiveSql(): array
    {
        $cut = Carbon::now()->subDays($this->thresholds()['inactive_days'])->toDateTimeString();

        return [
            '(NOT EXISTS (SELECT 1 FROM login_logs il WHERE il.user_id = c.agent_user_id AND il.logged_in_at >= ?) AND (au.last_online_at IS NULL OR au.last_online_at < ?))',
            [$cut, $cut],
        ];
    }

    private function noReplySql(): array
    {
        $cut = Carbon::now()->subHours($this->thresholds()['reply_hours'])->toDateTimeString();

        return ['(COALESCE(c.reassigned_at, c.reviewed_at, c.created_at) <= ?)', [$cut]];
    }

    private function unavailableSql(): string
    {
        return "(a.id IS NULL OR a.deleted_at IS NOT NULL OR a.status <> 'active')";
    }

    /**
     * The one team an agent is counted under: the lowest id among their active memberships of active teams (the rule of
     * TeamDirectory, used by the AI Report). An agent on two teams is therefore listed, filtered and counted once.
     */
    private function teamOfAgent(): Builder
    {
        return DB::table('team_agents as ta')
            ->join('teams as t', 't.id', '=', 'ta.team_id')
            ->where('ta.status', 'active')
            ->where('t.status', 'active')
            ->groupBy('ta.agent_id')
            ->select('ta.agent_id', DB::raw('MIN(ta.team_id) as team_id'));
    }

    private function waitingSql(): string
    {
        return 'COALESCE(c.reassigned_at, c.reviewed_at, c.created_at)';
    }

    /** recent = waiting at most `recent_days`; older = longer; all = no limit. A hand-over list has no age. */
    private function applyAge(Builder $q, string $age, string $filter): Builder
    {
        if ($filter === 'reassigned' || ! in_array($age, ['recent', 'older'], true)) {
            return $q;
        }

        $cut = Carbon::now()->subDays($this->thresholds()['recent_days'])->toDateTimeString();

        return $age === 'recent' ? $q->whereRaw($this->waitingSql().' > ?', [$cut]) : $q->whereRaw($this->waitingSql().' <= ?', [$cut]);
    }

    /** A team id, or "none" for agents on no active team. */
    private function applyTeam(Builder $q, ?string $team): Builder
    {
        $team = trim((string) $team);

        if ($team === 'none') {
            return $q->whereNull('tm.team_id');
        }

        return ctype_digit($team) && $team !== '' ? $q->where('tm.team_id', (int) $team) : $q;
    }

    /**
     * The queue for the page: scope, search, tab, and (each optional) age, team, one agent.
     *
     * @param  list<string>|TeamSecretaryScope|null  $regions
     * @param  array{filter?: string, region?: ?string, q?: ?string, age?: ?string, team?: ?string, agent?: ?int}  $o
     */
    private function queue(array|TeamSecretaryScope|null $regions, array $o, bool $withTeam = true): Builder
    {
        $filter = in_array($o['filter'] ?? 'stale', self::FILTERS, true) ? $o['filter'] ?? 'stale' : 'stale';
        $q = $this->applyFilter($this->applySearch($this->common($regions, $o['region'] ?? null), $o['q'] ?? null), $filter);
        $q = $this->applyAge($q, (string) ($o['age'] ?? 'all'), $filter);

        if (! empty($o['agent'])) {
            $q->where('c.agent_user_id', (int) $o['agent']);
        }

        return $withTeam ? $this->applyTeam($q, $o['team'] ?? null) : $q;
    }

    private function applyFilter(Builder $q, string $filter): Builder
    {
        if ($filter === 'reassigned') {
            // Whoever answered since, the point is the hand-over.
            return $q->whereExists(fn ($r) => $r->select(DB::raw(1))->from('inquiry_reassignments as ir')->whereColumn('ir.conversation_id', 'c.id'));
        }

        $this->unanswered($q);

        return match ($filter) {
            'inactive_agent' => $q->whereRaw(...$this->inactiveSql()),
            // The agent is not around: not seen for the window, or cannot sign in at all.
            'agent_away' => $q->where(function ($w) {
                $w->whereRaw(...$this->inactiveSql())->orWhereRaw($this->unavailableSql());
            }),
            'no_reply' => $q->whereRaw(...$this->noReplySql()),
            'agent_unavailable' => $q->whereRaw($this->unavailableSql()),
            'all_unanswered' => $q,
            default => $q->where(function ($w) {
                $w->whereRaw(...$this->inactiveSql())
                    ->orWhereRaw(...$this->noReplySql())
                    ->orWhereRaw($this->unavailableSql());
            }),
        };
    }

    private function applySearch(Builder $q, ?string $search): Builder
    {
        $search = trim((string) $search);

        if ($search === '') {
            return $q;
        }

        // "#1350" is the inquiry number (the last number of the chat link).
        if (preg_match('/^#\s*(\d{1,10})$/', $search, $m)) {
            return $q->where('ch.id', (int) $m[1]);
        }

        $like = '%'.$search.'%';

        return $q->where(fn ($w) => $w
            ->where('cu.name', 'like', $like)
            ->orWhere('l.name', 'like', $like)
            ->orWhere('l.code', 'like', $like)
            ->orWhere('au.name', 'like', $like));
    }

    /**
     * The numbers around the list, for the same scope as the list: the tabs (under the chosen age and team), the age buttons
     * (under the chosen tab and team), the teams strip (under the chosen tab and age, ignoring the team itself so it stays a
     * menu), and the summary line (the region only).
     *
     * @param  list<string>|TeamSecretaryScope|null  $regions
     * @param  array<string, mixed>  $o
     * @return array{counts: array<string, int>, ages: array<string, int>, teams: array<string, mixed>, summary: array<string, int>}
     */
    public function facets(array|TeamSecretaryScope|null $regions, array $o): array
    {
        $filter = in_array($o['filter'] ?? 'stale', self::FILTERS, true) ? $o['filter'] ?? 'stale' : 'stale';
        $count = fn (Builder $q) => (int) $q->count(DB::raw('DISTINCT c.id'));

        $counts = [];
        foreach (self::FILTERS as $f) {
            $counts[$f] = $count($this->queue($regions, ['filter' => $f] + $o));
        }

        $ages = [];
        foreach (self::AGES as $age) {
            $ages[$age] = $count($this->queue($regions, ['age' => $age] + $o));
        }

        $rows = $this->queue($regions, $o, withTeam: false)
            ->groupBy('tm.team_id', 'tt.name')
            ->selectRaw('tm.team_id as id, tt.name as name, COUNT(DISTINCT c.id) as c')
            ->get();

        $teams = $rows->filter(fn ($r) => $r->id !== null)->map(fn ($r) => ['id' => (int) $r->id, 'name' => (string) $r->name, 'count' => (int) $r->c])
            ->sortByDesc('count')->values()->all();
        $noTeam = (int) ($rows->first(fn ($r) => $r->id === null)->c ?? 0);

        $scope = ['filter' => 'stale', 'region' => $o['region'] ?? null];
        $all = $this->queue($regions, $scope)->selectRaw('COUNT(DISTINCT c.id) as w, COUNT(DISTINCT c.agent_user_id) as a')->first();

        return [
            'counts' => $counts,
            'ages' => $ages,
            'teams' => ['teams' => $teams, 'no_team' => $noTeam, 'total' => array_sum(array_column($teams, 'count')) + $noTeam],
            'summary' => [
                'waiting' => (int) ($all->w ?? 0),
                'agents' => (int) ($all->a ?? 0),
                'recent' => $count($this->queue($regions, $scope + ['age' => 'recent'])),
            ],
        ];
    }

    /**
     * How many inquiries wait to be reassigned: the page's opening view ("To reassign", the last `recent_days`), the number a
     * secretary sees on the menu and finds again as "To reassign · N" when they open it.
     *
     * @param  list<string>|TeamSecretaryScope|null  $regions  null = every region
     */
    public function toReassignCount(array|TeamSecretaryScope|null $regions): int
    {
        return (int) $this->queue($regions, ['filter' => 'stale', 'age' => 'recent'])->count(DB::raw('DISTINCT c.id'));
    }

    private function applySort(Builder $q, ?string $sort, ?string $by = null, ?string $dir = null): Builder
    {
        if ($by === null || ! in_array($by, self::SORT_COLUMNS, true)) {
            return $q->orderByRaw($this->waitingSql().' '.($sort === 'oldest' ? 'ASC' : 'DESC'))->orderBy('c.id');
        }

        $desc = $dir === 'desc';
        $d = $desc ? 'DESC' : 'ASC';

        if ($by === 'waiting') {
            // The longest wait is the EARLIEST start, so "highest first" orders the start ascending.
            return $q->orderByRaw($this->waitingSql().' '.($desc ? 'ASC' : 'DESC'))->orderBy('c.id');
        }

        if ($by === 'reason') {
            // Worst first when descending: the agent can't sign in, then not seen, then only slow.
            [$inactive, $bindings] = $this->inactiveSql();
            $q->orderByRaw("(CASE WHEN {$this->unavailableSql()} THEN 3 WHEN {$inactive} THEN 2 ELSE 1 END) {$d}", $bindings);
        } elseif ($by === 'status') {
            $q->orderByRaw("(CASE WHEN EXISTS (SELECT 1 FROM messages ms WHERE ms.conversation_id = c.id AND ms.user_id <> ch.user_id AND ".AgentSideReply::sql('ms').") THEN 1 ELSE 0 END) {$d}");
        } else {
            $expr = match ($by) {
                'client' => 'cu.name',
                'listing' => 'l.name',
                default => "COALESCE(NULLIF(TRIM(CONCAT(COALESCE(a.first_name, ''), ' ', COALESCE(a.last_name, ''))), ''), au.name)",
            };
            // Blank names last either way, then A-Z or Z-A.
            $q->orderByRaw("({$expr} IS NULL OR {$expr} = '') ASC")->orderByRaw("{$expr} {$d}");
        }

        return $q->orderByRaw($this->waitingSql().' DESC')->orderBy('c.id');
    }

    /**
     * @param  list<string>|TeamSecretaryScope|null  $regions
     * @param  array<string, mixed>  $o  filter, region, q, age, team, sort, sort_by, dir, agent
     */
    public function paginate(array|TeamSecretaryScope|null $regions, array $o, int $perPage = 25): LengthAwarePaginator
    {
        $page = $this->applySort($this->queue($regions, $o)->select($this->columns()), $o['sort'] ?? 'newest', $o['sort_by'] ?? null, $o['dir'] ?? null)->paginate($perPage);

        $thresholds = $this->thresholds();
        $page->getCollection()->transform(fn ($r) => $this->row($r, $thresholds));

        return $page;
    }

    /**
     * The same queue, grouped by the agent who holds the inquiries: one card per agent with their newest rows. Ordered by the
     * agent's newest (or oldest) wait, ten agents a page. The rest of one agent's rows come from paginate() with ['agent' => id].
     *
     * @param  list<string>|TeamSecretaryScope|null  $regions
     * @param  array<string, mixed>  $o
     */
    public function paginateGroups(array|TeamSecretaryScope|null $regions, array $o, int $perPage = 10): LengthAwarePaginator
    {
        $sort = $o['sort'] ?? 'newest';
        $agg = $sort === 'oldest' ? 'MIN' : 'MAX';

        $page = $this->queue($regions, $o)
            ->groupBy('c.agent_user_id')
            ->selectRaw("c.agent_user_id as agent_user_id, COUNT(DISTINCT c.id) as total, MIN({$this->waitingSql()}) as oldest_since, MAX({$this->waitingSql()}) as newest_since")
            ->orderByRaw("{$agg}({$this->waitingSql()}) ".($sort === 'oldest' ? 'ASC' : 'DESC'))
            ->orderBy('c.agent_user_id')
            ->paginate($perPage);

        $ids = $page->getCollection()->pluck('agent_user_id')->map(fn ($id) => (int) $id)->all();
        $thresholds = $this->thresholds();
        $byAgent = [];

        if ($ids !== []) {
            $rows = $this->applySort($this->queue($regions, $o)->whereIn('c.agent_user_id', $ids)->select($this->columns()), $sort)->get();

            foreach ($rows as $r) {
                $byAgent[(int) $r->agent_user_id][] = $this->row($r, $thresholds);
            }
        }

        $page->getCollection()->transform(function ($g) use ($byAgent) {
            $rows = $byAgent[(int) $g->agent_user_id] ?? [];

            return [
                'agent' => $rows[0]['agent'] ?? ['user_id' => (int) $g->agent_user_id],
                'total' => (int) $g->total,
                'newest_minutes' => (int) Carbon::parse($g->newest_since)->diffInMinutes(now()),
                'oldest_minutes' => (int) Carbon::parse($g->oldest_since)->diffInMinutes(now()),
                'rows' => array_slice($rows, 0, self::GROUP_ROWS),
                'has_more' => (int) $g->total > self::GROUP_ROWS,
            ];
        });

        return $page;
    }

    /** @return list<mixed> */
    private function columns(): array
    {
        return [
            'c.id as conversation_id', 'c.chat_id', 'c.created_at', 'c.reviewed_at', 'c.reassigned_at',
            DB::raw('COALESCE(c.reassigned_at, c.reviewed_at, c.created_at) as waiting_since'),
            'ch.user_id as client_id', 'cu.name as client_name', 'cu.avatar as client_avatar',
            'au.id as agent_user_id', 'au.name as agent_name', 'au.avatar as agent_avatar', 'au.last_online_at as agent_last_online_at',
            'a.id as agent_id', 'a.first_name as agent_first_name', 'a.last_name as agent_last_name', 'a.status as agent_status', 'a.deleted_at as agent_deleted_at', 'a.region as agent_region', 'a.mobile_no as agent_mobile', 'a.whats_app_no as agent_whatsapp',
            'tm.team_id as team_id', 'tt.name as team_name',
            DB::raw('(SELECT MAX(ll.logged_in_at) FROM login_logs ll WHERE ll.user_id = c.agent_user_id) as agent_last_login_at'),
            'l.name as listing_name', 'l.code as listing_code', 'l.price as listing_price', 'l.featured_photo as listing_photo',
            DB::raw('(SELECT m2.body FROM messages m2 WHERE m2.conversation_id = c.id AND m2.user_id = ch.user_id AND m2.automated = 0 ORDER BY m2.id ASC LIMIT 1) as first_client_message'),
            DB::raw('(SELECT COUNT(*) FROM inquiry_reassignments ir WHERE ir.conversation_id = c.id) as reassign_count'),
            // Answered by now (matters on the Reassigned tab: did the new agent reply?).
            DB::raw('(CASE WHEN EXISTS (SELECT 1 FROM messages ma WHERE ma.conversation_id = c.id AND ma.user_id <> ch.user_id AND '.AgentSideReply::sql('ma').') THEN 1 ELSE 0 END) as answered_flag'),
        ];
    }

    /**
     * The reasons an inquiry is stale, from the raw columns of one row.
     *
     * @param  array{inactive_days: int, reply_hours: int, recent_days: int}  $thresholds
     * @return list<string>
     */
    public function reasonsOf(object $r, array $thresholds): array
    {
        $reasons = [];

        $inactiveCut = Carbon::now()->subDays($thresholds['inactive_days']);
        $seen = array_filter([$r->agent_last_login_at ?? null, $r->agent_last_online_at ?? null]);
        $lastSeen = $seen === [] ? null : max(array_map(fn ($t) => Carbon::parse($t), $seen));

        if ($lastSeen === null || $lastSeen->lt($inactiveCut)) {
            $reasons[] = 'inactive_agent';
        }

        if (Carbon::parse($r->waiting_since)->lte(Carbon::now()->subHours($thresholds['reply_hours']))) {
            $reasons[] = 'no_reply';
        }

        if ($r->agent_id === null || $r->agent_deleted_at !== null || $r->agent_status !== 'active') {
            $reasons[] = 'agent_unavailable';
        }

        return $reasons;
    }

    /**
     * @param  array{inactive_days: int, reply_hours: int, recent_days: int}  $thresholds
     */
    private function row(object $r, array $thresholds): array
    {
        $since = Carbon::parse($r->waiting_since);
        $agentName = trim(trim((string) $r->agent_first_name).' '.trim((string) $r->agent_last_name)) ?: $r->agent_name;
        $lastSeen = array_filter([$r->agent_last_login_at, $r->agent_last_online_at]);

        return [
            'conversation_id' => (int) $r->conversation_id,
            'chat_id' => (int) $r->chat_id,
            'waiting_since' => $since->toIso8601String(),
            'waiting_minutes' => (int) $since->diffInMinutes(now()),
            'approved_at' => $r->reviewed_at ? Carbon::parse($r->reviewed_at)->toIso8601String() : null,
            'reassigned_at' => $r->reassigned_at ? Carbon::parse($r->reassigned_at)->toIso8601String() : null,
            'reassign_count' => (int) $r->reassign_count,
            'reasons' => $this->reasonsOf($r, $thresholds),
            'answered' => (bool) $r->answered_flag,
            'client' => ['id' => (int) $r->client_id, 'name' => $r->client_name, 'avatar' => $r->client_avatar],
            'agent' => [
                'user_id' => $r->agent_user_id !== null ? (int) $r->agent_user_id : null,
                'name' => $agentName,
                'avatar' => $r->agent_avatar,
                'status' => $r->agent_deleted_at !== null ? 'removed' : $r->agent_status,
                'region' => $r->agent_region,
                'region_label' => $r->agent_region ? OfficeRegionMap::label($r->agent_region) : null,
                'last_seen_at' => $lastSeen === [] ? null : max(array_map(fn ($t) => Carbon::parse($t), $lastSeen))->toIso8601String(),
                'team' => $r->team_name,
                'team_id' => $r->team_id !== null ? (int) $r->team_id : null,
                'mobile' => $r->agent_mobile,
                'whatsapp' => $r->agent_whatsapp,
            ],
            'listing' => [
                'name' => $r->listing_name,
                'code' => $r->listing_code,
                'price' => is_numeric($r->listing_price) && (float) $r->listing_price > 0 ? (float) $r->listing_price : null,
                'photo' => $this->firstPhoto($r->listing_photo),
            ],
            'first_message' => $r->first_client_message !== null ? Str::limit(trim((string) $r->first_client_message), 220) : null,
        ];
    }

    private function firstPhoto(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        $first = is_array($decoded) ? ($decoded[0] ?? null) : $raw;

        return is_string($first) && str_starts_with($first, 'http') ? $first : null;
    }

    // ── One inquiry ─────────────────────────────────────────────────────────

    /**
     * The inquiry row for one conversation, only when it is in the person's regions AND still waiting for an answer or was
     * handed over by someone (so a secretary can open what they moved). Null otherwise.
     *
     * @param  list<string>|TeamSecretaryScope|null  $regions
     */
    public function find(array|TeamSecretaryScope|null $regions, int $conversationId): ?object
    {
        $base = $this->common($regions)->where('c.id', $conversationId);

        $open = (clone $base);
        $this->unanswered($open);

        $row = $open->select($this->columns())->first();

        if ($row !== null) {
            return $row;
        }

        return $this->applyFilter($base, 'reassigned')->select($this->columns())->first();
    }

    /**
     * The whole chat and the client's contact details, for the drawer. Read-only.
     *
     * @param  list<string>|TeamSecretaryScope|null  $regions
     */
    public function detail(array|TeamSecretaryScope|null $regions, int $conversationId): ?array
    {
        $row = $this->find($regions, $conversationId);

        if ($row === null) {
            return null;
        }

        $client = DB::table('chats as ch')
            ->join('users as cu', 'cu.id', '=', 'ch.user_id')
            ->where('ch.id', $row->chat_id)
            ->first(['cu.id', 'cu.name', 'cu.email', 'cu.mobile_no', 'cu.avatar']);

        $agent = DB::table('agents')->where('id', $row->agent_id)->first(['mobile_no', 'whats_app_no']);

        $messages = DB::table('messages as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.conversation_id', $conversationId)
            ->orderBy('m.id')
            ->get(array_merge(
                ['m.id', 'm.user_id', 'm.body', 'm.status', 'm.automated', 'm.created_at', 'u.name as sender_name'],
                TeamSecretaries::messagesReady() ? ['m.secretary_team_id', DB::raw('(SELECT t.name FROM teams t WHERE t.id = m.secretary_team_id) as secretary_team')] : [],
            ))
            ->map(fn ($m) => [
                'id' => (int) $m->id,
                'from' => $client && (int) $m->user_id === (int) $client->id
                    ? 'client'
                    : (($m->secretary_team_id ?? null) !== null ? 'secretary' : ((bool) $m->automated ? 'assistant' : 'agent')),
                'sender' => $m->sender_name,
                // "Secretary · <team>" under the bubble; null for everyone else.
                'secretary_team' => $m->secretary_team ?? null,
                // A message the sender took back is shown as removed, not read out.
                'body' => in_array($m->status, ['active', 'updated'], true) ? $m->body : null,
                'removed' => ! in_array($m->status, ['active', 'updated'], true),
                'at' => Carbon::parse($m->created_at)->toIso8601String(),
            ])->all();

        $history = DB::table('inquiry_reassignments as ir')
            ->leftJoin('users as f', 'f.id', '=', 'ir.from_agent_user_id')
            ->leftJoin('users as t', 't.id', '=', 'ir.to_agent_user_id')
            ->leftJoin('users as b', 'b.id', '=', 'ir.reassigned_by')
            ->leftJoin('agents as fa', 'fa.id', '=', DB::raw('(SELECT MAX(x.id) FROM agents x WHERE x.user_id = ir.from_agent_user_id)'))
            ->leftJoin('agents as ta', 'ta.id', '=', DB::raw('(SELECT MAX(y.id) FROM agents y WHERE y.user_id = ir.to_agent_user_id)'))
            ->where('ir.conversation_id', $conversationId)
            ->orderBy('ir.id')
            ->get([
                'ir.created_at', 'ir.reason', 'f.name as from_name', 't.name as to_name', 'b.name as by_name',
                'fa.first_name as from_first', 'fa.last_name as from_last', 'ta.first_name as to_first', 'ta.last_name as to_last',
            ])
            ->map(fn ($h) => [
                'at' => Carbon::parse($h->created_at)->toIso8601String(),
                'from' => trim(trim((string) $h->from_first).' '.trim((string) $h->from_last)) ?: $h->from_name,
                'to' => trim(trim((string) $h->to_first).' '.trim((string) $h->to_last)) ?: $h->to_name,
                'by' => $h->by_name,
                'reasons' => array_values(array_filter(explode(',', (string) $h->reason))),
            ])->all();

        $summary = $this->row($row, $this->thresholds());

        return $summary + [
            'client_contact' => $client ? ['name' => $client->name, 'email' => $client->email, 'mobile' => $client->mobile_no] : null,
            'agent_contact' => $agent ? ['mobile' => $agent->mobile_no, 'whatsapp' => $agent->whats_app_no] : null,
            'messages' => $messages,
            'history' => $history,
            // Handing it over needs it still to be waiting for an answer.
            'can_reassign' => $stillOpen = $this->stillOpen($regions, $conversationId),
            // A team secretary may also answer the client, while it is still waiting for an answer.
            'can_reply' => $regions instanceof TeamSecretaryScope && $stillOpen,
        ];
    }

    /** Still approved, still unanswered, still stale: the three things a reassignment re-checks under its lock. */
    public function stillOpen(array|TeamSecretaryScope|null $regions, int $conversationId): bool
    {
        return $this->applyFilter($this->common($regions)->where('c.id', $conversationId), 'stale')->exists();
    }

    // ── Who it can go to ────────────────────────────────────────────────────

    /**
     * The agents an inquiry may be handed to: active, signed in within the stale window, in the person's regions (an admin:
     * any region), never the client and never the agent who has it. Those in the same region as that agent come first.
     *
     * @param  list<string>|TeamSecretaryScope|null  $regions
     * @return list<array<string, mixed>>
     */
    public function candidates(array|TeamSecretaryScope|null $regions, object $row, ?string $search, int $limit = 30): array
    {
        $q = $this->candidateQuery($regions, (int) $row->agent_user_id, $row->chat_id);

        $search = trim((string) $search);
        if ($search !== '') {
            $like = '%'.$search.'%';
            $q->where(fn ($w) => $w->where('u.name', 'like', $like)
                ->orWhere('a.first_name', 'like', $like)
                ->orWhere('a.last_name', 'like', $like));
        }

        $sameRegion = $row->agent_region ?? '';
        $holderTeam = $row->team_id !== null ? (int) $row->team_id : 0;

        // "Waiting on them": inquiries they hold that nobody has answered, which is what makes one agent a better choice than another.
        $waiting = "(SELECT COUNT(*) FROM conversations cx JOIN chats chx ON chx.id = cx.chat_id WHERE cx.agent_user_id = u.id AND cx.status = 'accepted' AND cx.deleted_at IS NULL AND chx.type = 'listing' AND chx.deleted_at IS NULL"
            .' AND NOT EXISTS (SELECT 1 FROM messages mx WHERE mx.conversation_id = cx.id AND mx.user_id <> chx.user_id AND '.AgentSideReply::sql('mx').'))';

        $people = $q
            ->leftJoinSub($this->teamOfAgent(), 'ctm', 'ctm.agent_id', '=', 'a.id')
            ->leftJoin('teams as ctt', 'ctt.id', '=', 'ctm.team_id')
            ->orderByRaw('CASE WHEN ctm.team_id IS NOT NULL AND ctm.team_id = ? THEN 0 ELSE 1 END', [$holderTeam])
            ->orderByRaw('CASE WHEN a.region = ? THEN 0 ELSE 1 END', [$sameRegion])
            ->orderByRaw("{$waiting} ASC")
            // Then the quicker repliers, as a tiebreak only (team, region and load decide first): agents with a measured median over
            // at least three inquiries (what the public "Replies in X" badge needs too), fastest first, then those with no usable figure.
            ->orderByRaw('CASE WHEN a.median_first_response_seconds IS NULL OR COALESCE(a.response_sample_size, 0) < 3 THEN 1 ELSE 0 END ASC')
            ->orderByRaw('CASE WHEN a.median_first_response_seconds IS NULL OR COALESCE(a.response_sample_size, 0) < 3 THEN 0 ELSE a.median_first_response_seconds END ASC')
            ->orderByDesc('u.last_online_at')
            ->limit($limit)
            ->get([
                'u.id as user_id', 'u.name', 'u.avatar', 'u.last_online_at', 'a.id as agent_id', 'a.first_name', 'a.last_name', 'a.region',
                'a.median_first_response_seconds', 'ctm.team_id as team_id', 'ctt.name as team_name',
                DB::raw("(SELECT COUNT(*) FROM conversations cx WHERE cx.agent_user_id = u.id AND cx.status = 'accepted' AND cx.deleted_at IS NULL) as open_conversations"),
                DB::raw("{$waiting} as waiting_now"),
            ]);

        return $people->values()->map(fn ($p, $i) => [
            'user_id' => (int) $p->user_id,
            'name' => trim(trim((string) $p->first_name).' '.trim((string) $p->last_name)) ?: $p->name,
            'avatar' => $p->avatar,
            'region' => $p->region,
            'region_label' => $p->region ? OfficeRegionMap::label($p->region) : null,
            'same_region' => $p->region !== null && $p->region === $sameRegion,
            'same_team' => $holderTeam > 0 && (int) $p->team_id === $holderTeam,
            'last_seen_at' => $p->last_online_at ? Carbon::parse($p->last_online_at)->toIso8601String() : null,
            'team' => $p->team_name,
            'open_inquiries' => (int) $p->open_conversations,
            'waiting' => (int) $p->waiting_now,
            'median_first_reply_minutes' => $p->median_first_response_seconds !== null ? (int) round($p->median_first_response_seconds / 60) : null,
            // The first of an unsearched list is the one to pick: same team, then same region, then the fewest waiting.
            'suggested' => $i === 0 && trim((string) $search) === '',
        ])->all();
    }

    /**
     * The eligible agents as a query on users (u) and their agent row (a). One definition, used to list them AND to re-check
     * the one chosen under the lock.
     *
     * @param  list<string>|TeamSecretaryScope|null  $regions
     */
    public function candidateQuery(array|TeamSecretaryScope|null $regions, int $currentAgentUserId, int $chatId): Builder
    {
        $seenCut = Carbon::now()->subDays($this->thresholds()['inactive_days'])->toDateTimeString();

        $q = DB::table('users as u')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->join('agents as a', 'a.user_id', '=', 'u.id')
            ->where('r.name', 'agent')
            ->where('a.status', 'active')
            ->whereNull('a.deleted_at')
            ->where('u.id', '!=', $currentAgentUserId)
            ->whereNotIn('u.id', DB::table('chats')->where('id', $chatId)->select('user_id'))
            // Seen within the window: a heartbeat, or a sign-in on record.
            ->where(fn ($w) => $w->where('u.last_online_at', '>=', $seenCut)
                ->orWhereExists(fn ($l) => $l->select(DB::raw(1))->from('login_logs as il')->whereColumn('il.user_id', 'u.id')->where('il.logged_in_at', '>=', $seenCut)));

        if ($regions instanceof TeamSecretaryScope) {
            // The same team only: a team secretary hands an inquiry to another agent of their own team.
            $q->whereIn('u.id', $regions->agentUserIds === [] ? [0] : $regions->agentUserIds);
        } elseif ($regions !== null) {
            $q->whereIn('a.region', $regions === [] ? [''] : $regions);
        }

        return $q;
    }
}
