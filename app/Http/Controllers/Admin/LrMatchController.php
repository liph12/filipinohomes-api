<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Team;
use App\Services\LeuterioreRealty\LrApiService;
use App\Services\LeuterioreRealty\LrTeamReconciler;
use App\Support\LrEmailAvailability;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Admin: "LR Match" (Agents & Teams) — what Leuterio Realty says about each agent's team, against what Filipino Homes has.
 *
 * Everything here reads what the hourly status sync RECORDED (LrTeamReconciler never asks LR), so the page is quick and never
 * eats the 60-requests-a-minute budget real sign-ins share. The only calls to LR are the explicit address check in
 * lrEmail(). Applying a difference is compare-and-swap: the page sends what it showed, and anything that moved since is
 * skipped, not forced. Admin role only, see routes/api.php.
 *
 * Before the migration (2026_12_13_000006) summary() answers `ready: false` with the tiles it can still give, and the
 * rest of the actions answer 503 with a plain message.
 */
class LrMatchController extends Controller
{
    /** The most differences one request may apply: a person confirms what they can see on a page. */
    public const MAX_APPLY = 25;

    /**
     * A reconciler that has not remembered anything: it reads the roster once per request and keeps it for that request
     * only, but a route can hold on to its controller between requests (tests, a long-running server), and a remembered
     * roster from an earlier request would show a difference that was already applied.
     */
    private function reconciler(): LrTeamReconciler
    {
        $reconciler = app(LrTeamReconciler::class);
        $reconciler->forget();

        return $reconciler;
    }

    /** GET /admin/lr-match/summary */
    public function summary(): JsonResponse
    {
        $reconciler = $this->reconciler();

        $ready = $reconciler->ready();

        return response()->json([
            'ready' => $ready,
            'tiles' => $reconciler->tiles(),
            'outcomes' => $ready ? $reconciler->counts() : (object) [],
            'duplicate_names' => $ready ? $reconciler->duplicateTeamNames() : [],
            'last_checked_at' => $this->lastChecked(),
        ]);
    }

    /** GET /admin/lr-match/differences?outcome=&q=&held=&page=&per_page= */
    public function differences(Request $request): JsonResponse
    {
        $reconciler = $this->reconciler();

        $v = $request->validate([
            // One outcome, or several separated by commas.
            'outcome' => ['sometimes', 'nullable', 'string', 'max:200', function (string $attribute, mixed $value, \Closure $fail) {
                foreach (array_filter(explode(',', (string) $value)) as $outcome) {
                    if (! in_array($outcome, LrTeamReconciler::OUTCOMES, true)) {
                        $fail("'{$outcome}' is not an outcome.");
                    }
                }
            }],
            'q' => 'sometimes|nullable|string|max:100',
            'held' => 'sometimes|nullable|boolean',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:5|max:50',
        ]);

        if (! $reconciler->ready()) {
            return response()->json(['ready' => false, 'data' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'last_page' => 1]);
        }

        $filters = [
            'outcome' => isset($v['outcome']) && $v['outcome'] !== '' ? array_values(array_filter(explode(',', $v['outcome']))) : null,
            'q' => $v['q'] ?? null,
            'held' => array_key_exists('held', $v) ? $v['held'] : null,
        ];

        return response()->json(['ready' => true] + $reconciler->differences($filters, (int) ($v['page'] ?? 1), (int) ($v['per_page'] ?? 25)));
    }

    /**
     * POST /admin/lr-match/apply  {items: [{agent_id, outcome, expect: {fh_team_id, lr_team_name, lr_is_leader}}]}
     *
     * Each item is its own locked transaction; one that is no longer what the page showed, or that cannot be done, is
     * skipped with its reason and the rest still go.
     */
    public function apply(Request $request): JsonResponse
    {
        $reconciler = $this->reconciler();

        $v = $request->validate([
            'items' => 'required|array|min:1|max:'.self::MAX_APPLY,
            'items.*.agent_id' => 'required|integer',
            'items.*.outcome' => ['required', 'string', Rule::in(LrTeamReconciler::APPLICABLE)],
            'items.*.expect' => 'sometimes|nullable|array',
            'items.*.expect.fh_team_id' => 'sometimes|nullable|integer',
            'items.*.expect.lr_team_name' => 'sometimes|nullable|string|max:191',
            'items.*.expect.lr_is_leader' => 'sometimes|nullable|boolean',
        ]);

        if (! $reconciler->ready()) {
            return $this->waiting();
        }

        $applied = [];
        $skipped = [];

        foreach ($v['items'] as $item) {
            $agentId = (int) $item['agent_id'];

            try {
                $result = $reconciler->apply($agentId, $item['outcome'], $item['expect'] ?? null, $request->user(), LrTeamReconciler::SOURCE);
            } catch (Throwable $e) {
                // One agent failing (a deadlock, a constraint) never stops the rest of the page.
                Log::warning('LR Match: could not apply a difference', ['agent_id' => $agentId, 'error' => substr($e->getMessage(), 0, 300)]);
                $skipped[] = ['agent_id' => $agentId, 'reason' => 'error'];

                continue;
            }

            if ($result['applied']) {
                $applied[] = $agentId;
            } else {
                $skipped[] = ['agent_id' => $agentId, 'reason' => (string) $result['reason']];
            }
        }

        $reconciler->forget();

        return response()->json([
            'applied' => $applied,
            'skipped' => $skipped,
            'message' => count($applied) === 0
                ? 'Nothing was applied.'
                : count($applied).' applied'.($skipped !== [] ? ', '.count($skipped).' skipped.' : '.'),
        ]);
    }

    /** GET /admin/lr-match/unknown-teams — the teams LR names that FH lacks, most agents first. */
    public function unknownTeams(): JsonResponse
    {
        $reconciler = $this->reconciler();

        if (! $reconciler->ready()) {
            return response()->json(['ready' => false, 'data' => []]);
        }

        return response()->json(['ready' => true, 'data' => $reconciler->unknownTeams()]);
    }

    /**
     * POST /admin/lr-match/teams  {name, lr_team_id?}                 create an active team with LR's name
     *                             {link_team_id, lr_team_id}          link an FH team to LR's id
     *
     * A team is never renamed here: a name is how people know it, and "LR calls it X" is not a reason to change it. Linking
     * by LR id is how a team FH names differently is matched.
     */
    public function team(Request $request): JsonResponse
    {
        $reconciler = $this->reconciler();

        $v = $request->validate([
            'name' => 'required_without:link_team_id|nullable|string|max:191',
            'lr_team_id' => 'sometimes|nullable|integer|min:1',
            'link_team_id' => 'sometimes|nullable|integer|exists:teams,id',
        ]);

        if (! $reconciler->ready()) {
            return $this->waiting();
        }

        $lrTeamId = isset($v['lr_team_id']) ? (int) $v['lr_team_id'] : null;

        if ($lrTeamId !== null && Team::query()->where('lr_team_id', $lrTeamId)->where('id', '!=', (int) ($v['link_team_id'] ?? 0))->exists()) {
            return response()->json(['message' => 'Another team is already linked to that Leuterio Realty team.'], 422);
        }

        if (! empty($v['link_team_id'])) {
            if ($lrTeamId === null) {
                return response()->json(['message' => 'Leuterio Realty sent no team number for this one, so it cannot be linked. Rename the team in Teams, or create a new one.'], 422);
            }

            $team = Team::query()->findOrFail((int) $v['link_team_id']);
            $team->auditSource = 'lr_match_team';
            $team->auditDescription = "LR Match: {$team->name} linked to Leuterio Realty team {$lrTeamId}";
            $team->update(['lr_team_id' => $lrTeamId]);
        } else {
            // One line, single spaces: the way LR's name was recorded, so the new team is found by that name next time.
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) $v['name']));

            if ($name === '') {
                return response()->json(['message' => 'Give the team a name.'], 422);
            }

            $normalised = LrTeamReconciler::normalize($name);
            $clash = DB::table('teams')->where('status', 'active')->get(['id', 'name'])
                ->first(fn (object $t) => LrTeamReconciler::normalize($t->name) === $normalised);

            if ($clash !== null) {
                return response()->json(['message' => "An active team called \"{$clash->name}\" already exists. Link it instead of creating another."], 422);
            }

            $team = new Team(['name' => $name, 'status' => 'active', 'lr_team_id' => $lrTeamId]);
            $team->auditSource = 'lr_match_team';
            $team->auditDescription = "LR Match: team {$name} created from Leuterio Realty";
            $team->save();
        }

        $reconciler->forget();

        return response()->json([
            'team' => ['id' => (int) $team->id, 'name' => $team->name, 'status' => $team->status, 'lr_team_id' => $team->lr_team_id],
            // Agents LR puts on it who can now be matched: they show up as joins or moves on the Differences tab.
            'agents_waiting' => $reconciler->all()
                ->filter(fn (array $row) => in_array($row['outcome'], [LrTeamReconciler::JOIN, LrTeamReconciler::MOVE], true)
                    && (int) ($row['target']['id'] ?? 0) === (int) $team->id)
                ->count(),
        ], 201);
    }

    /** GET /admin/lr-match/not-found?q=&page= — agents LR does not know by their address, those with the most listings first. */
    public function notFound(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => 'sometimes|nullable|string|max:100',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:5|max:50',
        ]);

        if (! Schema::hasColumn('agents', 'lr_employment_lookup')) {
            return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 25, 'total' => 0]]);
        }

        $listings = DB::table('listings')->selectRaw('agent_id, COUNT(*) as c')->where('visibility', 'public')->whereNull('deleted_at')->groupBy('agent_id');

        $query = DB::table('agents as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->leftJoinSub($listings, 'lc', 'lc.agent_id', '=', 'a.id')
            ->where('r.name', 'agent')
            ->where('a.status', 'active')
            ->whereNull('a.deleted_at')
            ->where('a.lr_employment_lookup', LrApiService::LOOKUP_NOT_FOUND);

        $q = trim((string) ($v['q'] ?? ''));
        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(fn ($w) => $w->where('u.name', 'like', $like)->orWhere('u.email', 'like', $like)
                ->orWhere('a.first_name', 'like', $like)->orWhere('a.last_name', 'like', $like));
        }

        $page = $query
            ->select([
                'a.id as agent_id', 'a.first_name', 'a.last_name', 'u.name as user_name', 'u.email', 'a.lr_email',
                'u.last_online_at', 'a.lr_employment_checked_at', DB::raw('COALESCE(lc.c, 0) as listings'),
            ])
            ->orderByDesc('listings')
            ->orderBy('a.id')
            ->paginate((int) ($v['per_page'] ?? 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (object $r) => [
                'agent_id' => (int) $r->agent_id,
                'name' => trim(trim((string) $r->first_name).' '.trim((string) $r->last_name)) ?: (string) $r->user_name,
                'email' => $r->email,
                'lr_email' => $r->lr_email,
                'listings' => (int) $r->listings,
                'last_online_at' => $r->last_online_at ? Carbon::parse($r->last_online_at)->toIso8601String() : null,
                'checked_at' => $r->lr_employment_checked_at ? Carbon::parse($r->lr_employment_checked_at)->toIso8601String() : null,
            ])->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * POST /admin/lr-match/agents/{agent}/lr-email  {lr_email, confirm}
     *
     * confirm = false: asks LR about that exact address and says what it found (the name and team LR has) and whether the
     * address is free, writing nothing. confirm = true: asks again (the answer may have changed since) and links it, only
     * when LR confirmed that address AND nobody else holds it. The agent's recorded LR answer is reset so the next sync
     * asks about the new address. The address is a sign-in identifier, so it is never linked on a guess.
     */
    public function lrEmail(Request $request, Agent $agent): JsonResponse
    {
        $reconciler = $this->reconciler();

        $v = $request->validate([
            'lr_email' => 'required|string|email|max:191',
            'confirm' => 'sometimes|boolean',
        ]);

        $email = strtolower(trim($v['lr_email']));
        $confirm = (bool) ($v['confirm'] ?? false);

        $role = DB::table('users as u')->join('roles as r', 'r.id', '=', 'u.role_id')->where('u.id', $agent->user_id)->value('r.name');
        if ($role !== 'agent') {
            return response()->json(['message' => 'Only agents are matched to Leuterio Realty here.'], 422);
        }

        // Free? Asked first: it costs nothing, and an address someone holds needs no 2-12 second call to LR.
        $problem = LrEmailAvailability::problem($email, $agent);
        if ($problem !== null) {
            return $confirm
                ? response()->json(['message' => $problem], 422)
                : response()->json(['found' => null, 'available' => false, 'reason' => $problem]);
        }

        $lookup = app(LrApiService::class)->lookupAgentStatus($email);

        if ($lookup['result'] === LrApiService::LOOKUP_ERROR) {
            return response()->json(['message' => 'Leuterio Realty did not answer. Try again in a minute.'], 503);
        }

        $found = $lookup['result'] === LrApiService::LOOKUP_FOUND;

        if (! $confirm) {
            return response()->json([
                'found' => $found,
                'available' => true,
                'lr_name' => $found ? $lookup['name'] : null,
                'status' => $found ? $lookup['status'] : null,
                'team' => $found ? $lookup['team'] : null,
            ]);
        }

        if (! $found) {
            return response()->json(['message' => 'Leuterio Realty does not know that address, so it was not linked.'], 422);
        }

        $reset = ['lr_email' => $email, 'lr_employment_lookup' => null, 'lr_employment_status' => null, 'lr_employment_checked_at' => null];

        // The team LR had on record belonged to the old lookup: drop it so the next sync fills it for this address.
        if ($reconciler->ready()) {
            $reset += ['lr_team_id' => null, 'lr_team_name' => null, 'lr_is_leader' => null];
        }

        if (\App\Support\LrFireSchema::columnsReady()) {
            $reset += ['lr_fire_certificates' => null, 'lr_role_id' => null];
        }

        $agent->auditSource = 'lr_match_email';
        $agent->auditDescription = 'LR Match: an admin linked a Leuterio Realty email';

        try {
            $agent->forceFill($reset)->save();
        } catch (QueryException) {
            // Somebody claimed it between the check and the write: lr_email is unique.
            return response()->json(['message' => 'This address was just linked to someone else.'], 422);
        }

        $reconciler->forget();

        return response()->json(['agent_id' => (int) $agent->id, 'lr_email' => $agent->lr_email, 'message' => 'Linked. The next sync will read this address.']);
    }

    /** POST /admin/lr-match/agents/{agent}/release — give the agent back to LR: the next report compares them again. */
    public function release(Agent $agent): JsonResponse
    {
        $reconciler = $this->reconciler();

        if (! $reconciler->ready()) {
            return $this->waiting();
        }

        $reconciler->release((int) $agent->id);

        return response()->json(['agent_id' => (int) $agent->id, 'row' => $reconciler->classify((int) $agent->id)]);
    }

    private function waiting(): JsonResponse
    {
        return response()->json(['message' => 'Waiting for a database update. Try again once it has been run.'], 503);
    }

    /** When the status sync last asked LR about anyone (the page's "last sync" line). Never throws. */
    private function lastChecked(): ?string
    {
        try {
            $at = DB::table('agents')->max('lr_employment_checked_at');

            return $at ? Carbon::parse($at)->toIso8601String() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
