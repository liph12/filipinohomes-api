<?php

namespace App\Services\Inquiry;

use App\Models\User;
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
    public const FILTERS = ['stale', 'inactive_agent', 'no_reply', 'agent_unavailable', 'all_unanswered', 'reassigned'];

    /** @return array{inactive_days: int, reply_hours: int} */
    public function thresholds(): array
    {
        return [
            'inactive_days' => max(1, (int) config('inquiries.stale.inactive_days', 14)),
            'reply_hours' => max(1, (int) config('inquiries.stale.reply_hours', 24)),
        ];
    }

    /**
     * The regions a person may read: null = all (an admin), a list for a secretary, and a refusal (403) for anyone else or a
     * secretary with no region.
     *
     * @return list<string>|null
     */
    public function regionsFor(User $actor): ?array
    {
        if ($actor->role?->name === 'admin') {
            return null;
        }

        abort_unless($actor->isSecretary(), 403);

        $regions = $actor->secretaryRegions();
        abort_if($regions === [], 403);

        return $regions;
    }

    // ── The queue ───────────────────────────────────────────────────────────

    /**
     * Every approved listing inquiry in scope, with the people joined and no column chosen (see select()).
     *
     * @param  list<string>|null  $regions  null = every region
     */
    private function common(?array $regions, ?string $region = null): Builder
    {
        $q = DB::table('conversations as c')
            ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->leftJoin('listings as l', 'l.id', '=', 'ch.type_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'ch.user_id')
            ->leftJoin('users as au', 'au.id', '=', 'c.agent_user_id')
            // The agent's newest profile row, so two rows for one account never double a line.
            ->leftJoin('agents as a', 'a.id', '=', DB::raw('(SELECT MAX(ax.id) FROM agents ax WHERE ax.user_id = c.agent_user_id)'))
            ->where('ch.type', 'listing')
            ->whereNull('ch.deleted_at')
            ->whereNull('c.deleted_at')
            ->where('c.status', 'accepted')
            ->whereNotNull('c.agent_user_id')
            ->whereColumn('ch.user_id', '!=', 'c.agent_user_id');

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
            ->where('m.automated', false));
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

    private function applyFilter(Builder $q, string $filter): Builder
    {
        if ($filter === 'reassigned') {
            // Whoever answered since, the point is the hand-over.
            return $q->whereExists(fn ($r) => $r->select(DB::raw(1))->from('inquiry_reassignments as ir')->whereColumn('ir.conversation_id', 'c.id'));
        }

        $this->unanswered($q);

        return match ($filter) {
            'inactive_agent' => $q->whereRaw(...$this->inactiveSql()),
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
     * Counts for the filter chips, with the same region and search as the list.
     *
     * @param  list<string>|null  $regions
     * @return array<string, int>
     */
    public function counts(?array $regions, ?string $region, ?string $search): array
    {
        $out = [];

        foreach (self::FILTERS as $filter) {
            $out[$filter] = (int) $this->applyFilter($this->applySearch($this->common($regions, $region), $search), $filter)
                ->count(DB::raw('DISTINCT c.id'));
        }

        return $out;
    }

    public function paginate(?array $regions, string $filter, ?string $region, ?string $search, int $perPage = 25): LengthAwarePaginator
    {
        $filter = in_array($filter, self::FILTERS, true) ? $filter : 'stale';

        $page = $this->applyFilter($this->applySearch($this->common($regions, $region), $search), $filter)
            ->select($this->columns())
            // The ones that have waited longest first.
            ->orderByRaw('COALESCE(c.reassigned_at, c.reviewed_at, c.created_at) ASC')
            ->orderBy('c.id')
            ->paginate($perPage);

        $teams = $this->teamsFor($page->getCollection()->pluck('agent_id')->filter()->unique()->values()->all());
        $thresholds = $this->thresholds();
        $page->getCollection()->transform(fn ($r) => $this->row($r, $teams, $thresholds));

        return $page;
    }

    /** @return list<mixed> */
    private function columns(): array
    {
        return [
            'c.id as conversation_id', 'c.chat_id', 'c.created_at', 'c.reviewed_at', 'c.reassigned_at',
            DB::raw('COALESCE(c.reassigned_at, c.reviewed_at, c.created_at) as waiting_since'),
            'cu.name as client_name', 'cu.avatar as client_avatar',
            'au.id as agent_user_id', 'au.name as agent_name', 'au.avatar as agent_avatar', 'au.last_online_at as agent_last_online_at',
            'a.id as agent_id', 'a.first_name as agent_first_name', 'a.last_name as agent_last_name', 'a.status as agent_status', 'a.deleted_at as agent_deleted_at', 'a.region as agent_region',
            DB::raw('(SELECT MAX(ll.logged_in_at) FROM login_logs ll WHERE ll.user_id = c.agent_user_id) as agent_last_login_at'),
            'l.name as listing_name', 'l.code as listing_code', 'l.price as listing_price', 'l.featured_photo as listing_photo',
            DB::raw('(SELECT m2.body FROM messages m2 WHERE m2.conversation_id = c.id AND m2.user_id = ch.user_id AND m2.automated = 0 ORDER BY m2.id ASC LIMIT 1) as first_client_message'),
            DB::raw('(SELECT COUNT(*) FROM inquiry_reassignments ir WHERE ir.conversation_id = c.id) as reassign_count'),
        ];
    }

    /**
     * The reasons an inquiry is stale, from the raw columns of one row.
     *
     * @param  array{inactive_days: int, reply_hours: int}  $thresholds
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
     * @param  array<int, string>  $teams
     * @param  array{inactive_days: int, reply_hours: int}  $thresholds
     */
    private function row(object $r, array $teams, array $thresholds): array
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
            'client' => ['name' => $r->client_name, 'avatar' => $r->client_avatar],
            'agent' => [
                'user_id' => $r->agent_user_id !== null ? (int) $r->agent_user_id : null,
                'name' => $agentName,
                'avatar' => $r->agent_avatar,
                'status' => $r->agent_deleted_at !== null ? 'removed' : $r->agent_status,
                'region' => $r->agent_region,
                'region_label' => $r->agent_region ? OfficeRegionMap::label($r->agent_region) : null,
                'last_seen_at' => $lastSeen === [] ? null : max(array_map(fn ($t) => Carbon::parse($t), $lastSeen))->toIso8601String(),
                'team' => $teams[(int) $r->agent_id] ?? null,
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

    /**
     * @param  list<int>  $agentIds
     * @return array<int, string> the first active team's name, by agent id
     */
    private function teamsFor(array $agentIds): array
    {
        if ($agentIds === []) {
            return [];
        }

        return DB::table('team_agents as ta')
            ->join('teams as t', 't.id', '=', 'ta.team_id')
            ->whereIn('ta.agent_id', $agentIds)
            ->where('ta.status', 'active')
            ->orderBy('ta.id')
            ->get(['ta.agent_id', 't.name'])
            ->unique('agent_id')
            ->mapWithKeys(fn ($m) => [(int) $m->agent_id => (string) $m->name])
            ->all();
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
     * @param  list<string>|null  $regions
     */
    public function find(?array $regions, int $conversationId): ?object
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
     * @param  list<string>|null  $regions
     */
    public function detail(?array $regions, int $conversationId): ?array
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
            ->get(['m.id', 'm.user_id', 'm.body', 'm.status', 'm.automated', 'm.created_at', 'u.name as sender_name'])
            ->map(fn ($m) => [
                'id' => (int) $m->id,
                'from' => $client && (int) $m->user_id === (int) $client->id ? 'client' : ((bool) $m->automated ? 'assistant' : 'agent'),
                'sender' => $m->sender_name,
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

        $teams = $this->teamsFor($row->agent_id !== null ? [(int) $row->agent_id] : []);
        $summary = $this->row($row, $teams, $this->thresholds());

        return $summary + [
            'client_contact' => $client ? ['name' => $client->name, 'email' => $client->email, 'mobile' => $client->mobile_no] : null,
            'agent_contact' => $agent ? ['mobile' => $agent->mobile_no, 'whatsapp' => $agent->whats_app_no] : null,
            'messages' => $messages,
            'history' => $history,
            // Handing it over needs it still to be waiting for an answer.
            'can_reassign' => $this->stillOpen($regions, $conversationId),
        ];
    }

    /** Still approved, still unanswered, still stale: the three things a reassignment re-checks under its lock. */
    public function stillOpen(?array $regions, int $conversationId): bool
    {
        return $this->applyFilter($this->common($regions)->where('c.id', $conversationId), 'stale')->exists();
    }

    // ── Who it can go to ────────────────────────────────────────────────────

    /**
     * The agents an inquiry may be handed to: active, signed in within the stale window, in the person's regions (an admin:
     * any region), never the client and never the agent who has it. Those in the same region as that agent come first.
     *
     * @param  list<string>|null  $regions
     * @return list<array<string, mixed>>
     */
    public function candidates(?array $regions, object $row, ?string $search, int $limit = 30): array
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

        $people = $q
            ->orderByRaw('CASE WHEN a.region = ? THEN 0 ELSE 1 END', [$sameRegion])
            ->orderByDesc('u.last_online_at')
            ->limit($limit)
            ->get([
                'u.id as user_id', 'u.name', 'u.avatar', 'u.last_online_at', 'a.id as agent_id', 'a.first_name', 'a.last_name', 'a.region',
                'a.median_first_response_seconds',
                DB::raw("(SELECT COUNT(*) FROM conversations cx WHERE cx.agent_user_id = u.id AND cx.status = 'accepted' AND cx.deleted_at IS NULL) as open_conversations"),
            ]);

        $teams = $this->teamsFor($people->pluck('agent_id')->all());

        return $people->map(fn ($p) => [
            'user_id' => (int) $p->user_id,
            'name' => trim(trim((string) $p->first_name).' '.trim((string) $p->last_name)) ?: $p->name,
            'avatar' => $p->avatar,
            'region' => $p->region,
            'region_label' => $p->region ? OfficeRegionMap::label($p->region) : null,
            'same_region' => $p->region !== null && $p->region === $sameRegion,
            'last_seen_at' => $p->last_online_at ? Carbon::parse($p->last_online_at)->toIso8601String() : null,
            'team' => $teams[(int) $p->agent_id] ?? null,
            'open_inquiries' => (int) $p->open_conversations,
            'median_first_reply_minutes' => $p->median_first_response_seconds !== null ? (int) round($p->median_first_response_seconds / 60) : null,
        ])->all();
    }

    /**
     * The eligible agents as a query on users (u) and their agent row (a). One definition, used to list them AND to re-check
     * the one chosen under the lock.
     *
     * @param  list<string>|null  $regions
     */
    public function candidateQuery(?array $regions, int $currentAgentUserId, int $chatId): Builder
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

        if ($regions !== null) {
            $q->whereIn('a.region', $regions === [] ? [''] : $regions);
        }

        return $q;
    }
}
