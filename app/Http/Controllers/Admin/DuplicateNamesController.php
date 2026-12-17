<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\Agent\AgentAdminAudit;
use App\Services\Agent\DuplicateNameFinder;
use App\Services\LeuterioreRealty\LrApiService;
use App\Services\LeuterioreRealty\LrEmploymentRecorder;
use App\Support\LrFireSchema;
use App\Support\NameKey;
use App\Support\SpreadsheetCell;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin "Duplicate Names": accounts that share a first + last name, with what Leuterio Realty says about each address and
 * which one to keep. Merging happens in the existing Configure → Merge drawer; this page only finds, explains and hides.
 * Admin-only (the route group enforces it).
 */
class DuplicateNamesController extends Controller
{
    private const LR_REMAINING_CACHE = 'duplicate_names.lr_remaining';

    /** GET /admin/duplicate-names?q=&status[]=&no_lr_link=&under_fire=&has_listings=&legacy=&view=&sort=&dir=&page=&per_page= */
    public function index(Request $request, DuplicateNameFinder $finder): JsonResponse
    {
        $filters = $this->filters($request);
        $result = $finder->groups($filters);

        $perPage = min(50, max(5, (int) $request->query('per_page', 20)));
        $page = max(1, (int) $request->query('page', 1));
        $groups = array_slice($result['groups'], ($page - 1) * $perPage, $perPage);

        return response()->json([
            'ready' => LrFireSchema::ready(),
            'gate_at' => config('agent_duplicates.lr_gate_at'),
            'last_synced_at' => $this->lastChecked(),
            'groups' => $groups,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total_groups' => $result['total_groups'],
                'total_accounts' => $result['total_accounts'],
                'dismissed_groups' => $result['dismissed_groups'],
                'last_page' => max(1, (int) ceil($result['total_groups'] / $perPage)),
            ],
        ]);
    }

    /** GET /admin/duplicate-names/export — the same filters, one row per account. */
    public function export(Request $request, DuplicateNameFinder $finder): StreamedResponse
    {
        $result = $finder->groups($this->filters($request));
        $number = 0;

        return response()->streamDownload(function () use ($result, &$number) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads ñ and accents as UTF-8
            fputcsv($out, [
                'Group', 'Matched name', 'Name', 'Sign-in email', 'LR email', 'Status', 'LR lookup', 'LR role', 'FIRE certificates',
                'Passes sign-in rule', 'Legacy', 'Listings', 'Last online', 'Created', 'Team', 'Suggested keeper', 'Group dismissed',
            ], ',', '"', '');

            foreach ($result['groups'] as $g) {
                $number++;
                foreach ($g['accounts'] as $a) {
                    fputcsv($out, array_map([SpreadsheetCell::class, 'safe'], [
                        $number, $g['label'], $a['name'], $a['login_email'], $a['lr_email'], $a['status'], $a['lr_lookup'] ?? 'not checked',
                        $a['lr_role_id'], $a['lr_fire_certificates'],
                        $a['qualifies'] === null ? 'unknown' : ($a['qualifies'] ? 'yes' : 'no'),
                        $a['legacy'] ? 'yes' : '', $a['listings'], $a['last_online_at'], $a['created_at'], $a['team'],
                        $a['suggested_keeper'] ? 'yes' : '', $g['dismissed'] ? 'yes' : '',
                    ]), ',', '"', '');
                }
            }
            fclose($out);
        }, 'duplicate-names-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** POST /admin/duplicate-names/dismiss {agent_ids: [2..10], note?} — "these only share a name". */
    public function dismiss(Request $request, DuplicateNameFinder $finder): JsonResponse
    {
        if (! LrFireSchema::ready()) {
            return $this->waiting();
        }

        $data = $request->validate([
            'agent_ids' => ['required', 'array', 'min:2', 'max:10'],
            'agent_ids.*' => ['integer', 'distinct'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $ids = collect($data['agent_ids'])->map(fn ($i) => (int) $i)->sort()->values();
        $agents = Agent::query()->with('user')->whereIn('id', $ids)
            ->whereHas('user', fn ($q) => $q->where('role_id', 2))->get();

        if ($agents->count() !== $ids->count()) {
            return response()->json(['message' => 'One of those accounts no longer exists or is not an agent. Reload the page.'], 422);
        }

        $keys = $agents->map(fn ($a) => $finder->keyOf($a))->unique();
        if ($keys->count() !== 1 || $keys->first() === null) {
            return response()->json(['message' => 'Those accounts do not share one name any more. Reload the page.'], 422);
        }

        $batch = AgentAdminAudit::newBatch();
        $key = (string) $keys->first();
        $actor = $request->user();
        $now = now();

        DB::transaction(function () use ($ids, $key, $batch, $actor, $data, $now) {
            $rows = [];
            for ($i = 0; $i < $ids->count(); $i++) {
                for ($j = $i + 1; $j < $ids->count(); $j++) {
                    $rows[] = [
                        'agent_id' => $ids[$i], 'other_agent_id' => $ids[$j], 'name_key' => $key, 'batch' => $batch,
                        'dismissed_by' => $actor->id, 'note' => $data['note'] ?? null, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }
            DB::table('agent_duplicate_dismissals')->insertOrIgnore($rows);
        });

        foreach ($agents as $agent) {
            AgentAdminAudit::record(
                $actor, 'duplicate_dismissed', $agent, 'marked the same-name accounts as different people',
                [], ['name' => NameKey::label($key), 'agent_ids' => $ids->all(), 'note' => $data['note'] ?? null], $batch,
            );
        }

        return response()->json(['batch' => $batch, 'dismissed' => $ids->count()]);
    }

    /** POST /admin/duplicate-names/restore {batch} — undo one dismiss. */
    public function restore(Request $request): JsonResponse
    {
        if (! LrFireSchema::ready()) {
            return $this->waiting();
        }

        $data = $request->validate(['batch' => ['required', 'uuid']]);
        $rows = DB::table('agent_duplicate_dismissals')->where('batch', $data['batch'])->get();

        if ($rows->isEmpty()) {
            return response()->json(['message' => 'That group was already restored.'], 404);
        }

        DB::table('agent_duplicate_dismissals')->where('batch', $data['batch'])->delete();

        $ids = $rows->pluck('agent_id')->merge($rows->pluck('other_agent_id'))->unique()->values();
        foreach (Agent::query()->with('user')->withTrashed()->whereIn('id', $ids)->get() as $agent) {
            AgentAdminAudit::record(
                $request->user(), 'duplicate_restored', $agent, 'put the same-name accounts back on the Duplicate Names list',
                [], ['name' => NameKey::label((string) $rows->first()->name_key), 'agent_ids' => $ids->all()], $data['batch'],
            );
        }

        return response()->json(['restored' => $ids->count()]);
    }

    /**
     * POST /admin/duplicate-names/check-lr {agent_id, email}: ask LR about ONE address of ONE account, live.
     *
     * One call per request (a hit takes 2-12 s and LR allows 60 a minute per IP, shared with real sign-ins, where a failed
     * call registers a first-time agent as a client). The address must be one the account itself holds, so this cannot be
     * used to look up arbitrary people. The answer is shown either way; it is written down only when it is the address
     * the hourly sync would ask about and no other account holds it as its LR email (in a duplicate group one account's
     * login email is often the other's LR email, and that answer says nothing about the first).
     */
    public function checkLr(Request $request, LrApiService $lr, LrEmploymentRecorder $recorder): JsonResponse
    {
        $data = $request->validate([
            'agent_id' => ['required', 'integer'],
            'email' => ['required', 'email', 'max:191'],
        ]);

        $agent = Agent::query()->with('user')->find((int) $data['agent_id']);
        if (! $agent || ! $agent->user) {
            return response()->json(['message' => 'That account no longer exists.'], 404);
        }

        $email = strtolower(trim($data['email']));
        $lrEmail = strtolower(trim((string) $agent->lr_email));
        $login = strtolower(trim((string) $agent->user->email));
        if ($email !== $lrEmail && $email !== $login) {
            return response()->json(['message' => 'That address does not belong to this account.'], 422);
        }

        $floor = (int) config('lr_status.min_remaining', 20);
        $known = Cache::get(self::LR_REMAINING_CACHE);
        if (is_int($known) && $known < $floor) {
            return response()->json(['message' => 'Leuterio Realty is close to its request limit. Try again in a minute.', 'retry_after' => 60], 429);
        }

        $allowed = RateLimiter::attempt('lr-live-lookup', (int) config('agent_duplicates.live_checks_per_minute', 20), fn () => true, 60);
        if (! $allowed) {
            return response()->json(['message' => 'Too many live checks this minute. Try again shortly.', 'retry_after' => RateLimiter::availableIn('lr-live-lookup')], 429);
        }

        $lookup = $lr->lookupAgentStatus($email);

        if (is_int($lookup['remaining'])) {
            Cache::put(self::LR_REMAINING_CACHE, $lookup['remaining'], 60);
        }

        if ($lookup['result'] === LrApiService::LOOKUP_ERROR) {
            return response()->json(['message' => 'Leuterio Realty did not answer. Nothing was recorded; try again later.', 'result' => 'error'], 503);
        }

        $heldBy = DB::table('agents')->whereRaw('LOWER(lr_email) = ?', [$email])->where('id', '!=', $agent->id)->whereNull('deleted_at')->value('id');
        $recorded = false;
        if ($email === LrEmploymentRecorder::lookupKey($agent->lr_email, $agent->user->email) && $heldBy === null) {
            $recorder->record((int) $agent->id, $lookup);
            $recorded = true;
        }

        $found = $lookup['result'] === LrApiService::LOOKUP_FOUND;

        return response()->json([
            'email' => $email,
            'which' => $email === $lrEmail ? 'lr_email' : 'login_email',
            'result' => $lookup['result'],
            'status' => $found ? $lookup['status'] : null,
            'lr_name' => $found ? $lookup['name'] : null,
            'role_id' => $found ? $lookup['role_id'] : null,
            'fire_certificates' => $found ? $lookup['fire_certificates'] : null,
            'qualifies' => $found && $lookup['role_id'] !== null ? LrApiService::qualifies($lookup['role_id'], $lookup['fire_certificates']) : ($found ? null : false),
            'recorded' => $recorded,
            'held_by_agent_id' => $heldBy ? (int) $heldBy : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $v = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'array', 'max:10'],
            'status.*' => ['string', 'in:'.implode(',', DuplicateNameFinder::STATUS_FILTERS)],
            'view' => ['sometimes', 'nullable', 'in:open,dismissed'],
            'sort' => ['sometimes', 'nullable', 'in:'.implode(',', DuplicateNameFinder::SORTS)],
            'dir' => ['sometimes', 'nullable', 'in:asc,desc'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:5', 'max:50'],
        ]);

        return [
            'q' => $v['q'] ?? null,
            'status' => $v['status'] ?? [],
            'view' => $v['view'] ?? 'open',
            'sort' => $v['sort'] ?? null,
            'dir' => $v['dir'] ?? null,
            'no_lr_link' => $request->boolean('no_lr_link'),
            'under_fire' => $request->boolean('under_fire'),
            'has_listings' => $request->boolean('has_listings'),
            'legacy' => $request->boolean('legacy'),
        ];
    }

    private function waiting(): JsonResponse
    {
        return response()->json(['message' => 'This page is waiting for a database update (two migrations). Ask whoever deploys the API to run them.', 'ready' => false], 503);
    }

    /** When the status sync last asked LR about anyone. Never throws. */
    private function lastChecked(): ?string
    {
        try {
            $at = DB::table('agents')->max('lr_employment_checked_at');

            return $at ? \Illuminate\Support\Carbon::parse($at)->toIso8601String() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
