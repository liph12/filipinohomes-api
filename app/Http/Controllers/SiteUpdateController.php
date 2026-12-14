<?php

namespace App\Http\Controllers;

use App\Models\SiteUpdate;
use App\Support\Impersonation;
use App\Support\RolePreview;
use App\Support\SiteUpdateAudience;
use App\Support\SiteUpdatePresenter;
use App\Support\SiteUpdateSchema;
use App\Support\SiteUpdateTeam;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "What's new", the reader's side: the feed an agent (or a secretary, or an admin reading the entries meant for admins)
 * sees, and what they do with it.
 *
 * Every entry is found through SiteUpdate::scopeVisibleTo(): published, its time come, its audience matching what this
 * reader holds. Anything else is a 404, never a 403, so an entry that is a draft or admin-only cannot be told apart from
 * one that does not exist. Never a 401 either: the website signs a person out on one.
 *
 * Reads answer an empty page until migration 2026_12_14_000001 has run; writes answer 503 with a plain message.
 *
 * An admin signed in as the agent (impersonation) reads but never records: "seen" would be stamped for the agent.
 */
class SiteUpdateController extends Controller
{
    /** How many entries the dashboard's one cheap call looks at. */
    private const SUMMARY_WINDOW = 60;

    /** The most pages the pop-up shows at once; the rest wait in the feed. */
    private const POPUP_MAX = 5;

    /** GET /updates/summary — unread count, the pop-up's entries, the latest three, the "New" tags. One query, no cache. */
    public function summary(Request $request): JsonResponse
    {
        $empty = ['ready' => SiteUpdateSchema::ready(), 'unread' => 0, 'popup' => [], 'latest' => [], 'feature_keys' => [], 'is_team_leader' => false];

        if (! $empty['ready']) {
            return response()->json($empty);
        }

        $user = $request->user();
        $keys = $this->keys($request);
        if ($keys === []) {
            return response()->json($empty);
        }

        $rows = $this->readerQuery($request, $keys)
            ->where('site_updates.published_at', '>=', now()->subDays(SiteUpdate::UNREAD_DAYS))
            ->orderByDesc('site_updates.published_at')
            ->orderByDesc('site_updates.id')
            ->limit(self::SUMMARY_WINDOW)
            ->get();

        // Only what the account could have seen: an update older than the account is not "unread" for a new agent.
        $joined = $user->created_at;
        $unread = $rows->filter(fn (SiteUpdate $u) => $u->my_seen_at === null
            && ($joined === null || $u->published_at >= $joined));

        $popup = Impersonation::isImpersonated($user)
            ? collect()
            : $unread->filter(fn (SiteUpdate $u) => $u->show_popup)->take(self::POPUP_MAX)->values();
        $latest = $rows->take(3)->values();

        (new EloquentCollection($popup->concat($latest)->unique('id')->all()))->load('images');

        $newCutoff = now()->subDays(SiteUpdate::NEW_TAG_DAYS);

        return response()->json([
            'ready' => true,
            'unread' => $unread->count(),
            'popup' => $popup->map(fn (SiteUpdate $u) => $this->present($u))->all(),
            'latest' => $latest->map(fn (SiteUpdate $u) => $this->present($u))->all(),
            'feature_keys' => $rows
                ->filter(fn (SiteUpdate $u) => $u->feature_key !== null && $u->feature_key !== '' && $u->published_at >= $newCutoff)
                ->pluck('feature_key')->unique()->values()->all(),
            'is_team_leader' => in_array('team_leader', $keys, true),
        ]);
    }

    /** GET /updates?page=&per_page=&area=&kind=&unread= */
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:30',
            'area' => 'sometimes|nullable|string|in:'.implode(',', SiteUpdate::AREAS),
            'kind' => 'sometimes|nullable|string|in:'.implode(',', SiteUpdate::KINDS),
            'unread' => 'sometimes|boolean',
        ]);

        $perPage = (int) ($v['per_page'] ?? 15);

        if (! SiteUpdateSchema::ready()) {
            return response()->json(['ready' => false, 'data' => [], 'meta' => ['total' => 0, 'page' => 1, 'per_page' => $perPage, 'last_page' => 1]]);
        }

        $keys = $this->keys($request);
        $query = $this->readerQuery($request, $keys)
            ->with('images')
            ->when(! empty($v['area']), fn (Builder $q) => $q->where('site_updates.area', $v['area']))
            ->when(! empty($v['kind']), fn (Builder $q) => $q->where('site_updates.kind', $v['kind']))
            ->when($request->boolean('unread'), fn (Builder $q) => $q->whereNull('r.seen_at'))
            ->orderByDesc('site_updates.is_pinned')
            ->orderByDesc('site_updates.published_at')
            ->orderByDesc('site_updates.id');

        $page = $query->paginate($perPage);
        $items = collect($page->items());

        $team = in_array('team_leader', $keys, true) ? SiteUpdateTeam::counts((int) $request->user()->id, $items) : null;

        return response()->json([
            'ready' => true,
            'is_team_leader' => $team !== null || SiteUpdateAudience::leads((int) $request->user()->id),
            'data' => $items->map(function (SiteUpdate $u) use ($team) {
                $row = $this->present($u);
                if ($team !== null) {
                    $row['team'] = $team[$u->id] ?? null;
                }

                return $row;
            })->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** POST /updates/seen {ids: []} — the ones the person was just shown. Stamped once, the first time. */
    public function seen(Request $request): JsonResponse
    {
        $v = $request->validate(['ids' => 'required|array|min:1|max:20', 'ids.*' => 'integer']);

        if ($blocked = $this->writeRefusal($request)) {
            return $blocked;
        }

        $ids = $this->readerQuery($request, $this->keys($request))
            ->whereIn('site_updates.id', $v['ids'])
            ->pluck('site_updates.id');

        foreach ($ids as $id) {
            $this->stamp((int) $id, (int) $request->user()->id, []);
        }

        return response()->json(['recorded' => $request->user() && ! Impersonation::isImpersonated($request->user()), 'count' => $ids->count()]);
    }

    /** POST /updates/{id}/got-it */
    public function gotIt(Request $request, int $id): JsonResponse
    {
        return $this->react($request, $id, 'acknowledged_at');
    }

    /** POST /updates/{id}/tried — the "Try it" button was pressed. */
    public function tried(Request $request, int $id): JsonResponse
    {
        return $this->react($request, $id, 'tried_at');
    }

    /** POST /updates/{id}/like — a toggle. */
    public function like(Request $request, int $id): JsonResponse
    {
        if ($blocked = $this->writeRefusal($request)) {
            return $blocked;
        }

        $update = $this->find($request, $id);
        if (! $update) {
            return $this->notFound();
        }

        $userId = (int) $request->user()->id;

        $liked = DB::transaction(function () use ($update, $userId) {
            $this->stamp((int) $update->id, $userId, []);

            $row = DB::table('site_update_receipts')
                ->where('site_update_id', $update->id)->where('user_id', $userId)->lockForUpdate()->first();
            $nowLiked = $row->liked_at === null;

            DB::table('site_update_receipts')
                ->where('site_update_id', $update->id)->where('user_id', $userId)
                ->update(['liked_at' => $nowLiked ? now() : null, 'updated_at' => now()]);

            // Recounted, not incremented: a double tap can never leave the number wrong. A query builder write, so the
            // entry's audit trail is not filled with one row per like.
            DB::table('site_updates')->where('id', $update->id)->update([
                'likes_count' => DB::table('site_update_receipts')->where('site_update_id', $update->id)->whereNotNull('liked_at')->count(),
            ]);

            return $nowLiked;
        });

        return response()->json(['data' => [
            'liked' => $liked,
            'likes_count' => (int) DB::table('site_updates')->where('id', $update->id)->value('likes_count'),
        ]]);
    }

    /** GET /updates/{id}/team?state= — a team leader's own members: who has seen it. */
    public function team(Request $request, int $id): JsonResponse
    {
        $request->validate(['state' => 'sometimes|nullable|in:not_seen,seen,got_it']);

        if (! SiteUpdateSchema::ready()) {
            return $this->notFound();
        }

        $user = $request->user();
        $update = $this->find($request, $id);
        // Not a leader: the same answer as an entry that is not there.
        if (! $update || ! SiteUpdateAudience::leads((int) $user->id)) {
            return $this->notFound();
        }

        return response()->json(['data' => [
            'summary' => SiteUpdateTeam::counts((int) $user->id, collect([$update]))[(int) $update->id],
            'people' => SiteUpdateTeam::people((int) $user->id, $update, $request->query('state')),
        ]]);
    }

    private function react(Request $request, int $id, string $column): JsonResponse
    {
        if ($blocked = $this->writeRefusal($request)) {
            return $blocked;
        }

        $update = $this->find($request, $id);
        if (! $update) {
            return $this->notFound();
        }

        $this->stamp((int) $update->id, (int) $request->user()->id, [$column]);

        $row = DB::table('site_update_receipts')
            ->where('site_update_id', $update->id)->where('user_id', $request->user()->id)->first();

        return response()->json(['data' => ['me' => $this->me($row)]]);
    }

    /**
     * Make sure the person has a receipt, stamp "seen" and any named columns the first time. insertOrIgnore and a
     * guarded update, so two requests at once cannot make two rows or move a stamp.
     *
     * @param  list<string>  $columns
     */
    private function stamp(int $updateId, int $userId, array $columns): void
    {
        $now = now();
        $where = ['site_update_id' => $updateId, 'user_id' => $userId];

        DB::table('site_update_receipts')->insertOrIgnore($where + ['created_at' => $now, 'updated_at' => $now]);

        foreach (array_merge(['seen_at'], $columns) as $column) {
            DB::table('site_update_receipts')->where($where)->whereNull($column)->update([$column => $now, 'updated_at' => $now]);
        }
    }

    /** @return list<string> */
    private function keys(Request $request): array
    {
        return SiteUpdateAudience::keysFor($request->user(), RolePreview::scopeRole($request));
    }

    /**
     * The entries this reader may see, each with their own receipt joined as r.*.
     *
     * @param  list<string>  $keys
     */
    private function readerQuery(Request $request, array $keys): Builder
    {
        $userId = (int) $request->user()->id;

        return SiteUpdate::query()
            ->visibleTo($keys)
            ->leftJoin('site_update_receipts as r', function ($join) use ($userId) {
                $join->on('r.site_update_id', '=', 'site_updates.id')->where('r.user_id', '=', $userId);
            })
            ->select('site_updates.*', 'r.seen_at as my_seen_at', 'r.acknowledged_at as my_got_it_at', 'r.liked_at as my_liked_at', 'r.tried_at as my_tried_at');
    }

    private function find(Request $request, int $id): ?SiteUpdate
    {
        if (! SiteUpdateSchema::ready()) {
            return null;
        }

        return $this->readerQuery($request, $this->keys($request))->where('site_updates.id', $id)->first();
    }

    private function present(SiteUpdate $update): array
    {
        return SiteUpdatePresenter::forReader($update, [
            'seen' => $update->my_seen_at !== null,
            'got_it' => $update->my_got_it_at !== null,
            'liked' => $update->my_liked_at !== null,
            'tried' => $update->my_tried_at !== null,
        ]);
    }

    private function me(?object $row): array
    {
        return [
            'seen' => $row?->seen_at !== null,
            'got_it' => $row?->acknowledged_at !== null,
            'liked' => $row?->liked_at !== null,
            'tried' => $row?->tried_at !== null,
        ];
    }

    /** The answer for a write that cannot be made (tables missing), or the quiet no-op of an impersonated session. */
    private function writeRefusal(Request $request): ?JsonResponse
    {
        if (! SiteUpdateSchema::ready()) {
            return response()->json(['message' => 'Updates are not ready yet.'], 503);
        }

        if (Impersonation::isImpersonated($request->user())) {
            // Signed in as the agent by an admin: nothing is recorded in the agent's name.
            return response()->json(['recorded' => false, 'count' => 0, 'data' => ['me' => $this->me(null), 'liked' => false, 'likes_count' => 0]]);
        }

        return null;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Update not found.'], 404);
    }
}
