<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SiteUpdate;
use App\Models\SiteUpdateImage;
use App\Services\SiteUpdateImageService;
use App\Support\SiteUpdatePresenter;
use App\Support\SiteUpdateSchema;
use App\Support\SiteUpdateStats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin: the "Updates" page. Every entry (drafts, archived, admin-only ones), its pictures, who has seen it and what they
 * did. Admin role only, see routes/api.php.
 *
 * Before migration 2026_12_14_000001 the list answers `ready: false` and every write answers 503 with a plain message.
 *
 * A note on text: the whole API strips tags from every string BEFORE validation (StripHtmlTags), so a "<" followed by a
 * letter eats the text after it and nothing here can see it happened. The editor refuses such text in the browser, and
 * `updates:import` refuses it in a bundle.
 */
class SiteUpdateAdminController extends Controller
{
    /** A path inside the dashboard: never an outside link, never "//host", never a backslash. */
    public const TRY_PATH = '#^/(agent|admin|secretary)(/[A-Za-z0-9\-_/]*)?(\?[A-Za-z0-9\-_=&%]*)?$#';

    public function __construct(private readonly SiteUpdateImageService $images) {}

    /** GET /admin/updates?status=&kind=&area=&audience=&q=&page=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(SiteUpdate::STATUSES)],
            'kind' => ['sometimes', 'nullable', Rule::in(SiteUpdate::KINDS)],
            'area' => ['sometimes', 'nullable', Rule::in(SiteUpdate::AREAS)],
            'audience' => ['sometimes', 'nullable', Rule::in(SiteUpdate::AUDIENCES)],
            'q' => 'sometimes|nullable|string|max:100',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:5|max:50',
        ]);

        $perPage = (int) ($v['per_page'] ?? 20);

        if (! SiteUpdateSchema::ready()) {
            return response()->json(['ready' => false, 'data' => [], 'counts' => (object) [], 'meta' => ['total' => 0, 'page' => 1, 'per_page' => $perPage, 'last_page' => 1]]);
        }

        $query = SiteUpdate::query()->with('images');

        if (! empty($v['status'])) {
            $query->where('status', $v['status']);
        }
        if (! empty($v['kind'])) {
            $query->where('kind', $v['kind']);
        }
        if (! empty($v['area'])) {
            $query->where('area', $v['area']);
        }
        if (! empty($v['audience'])) {
            $query->whereJsonContains('audience', $v['audience']);
        }
        if (! empty($v['q'])) {
            $like = '%'.addcslashes(trim($v['q']), '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('title', 'like', $like)->orWhere('summary', 'like', $like)->orWhere('internal_notes', 'like', $like));
        }

        $page = $query->orderByDesc('is_pinned')->orderByRaw('COALESCE(published_at, created_at) DESC')->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'ready' => true,
            'data' => collect($page->items())->map(fn (SiteUpdate $u) => $this->withStats($u))->all(),
            // The tabs' numbers, over everything and not only this page.
            'counts' => SiteUpdate::query()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** GET /admin/updates/{id} */
    public function show(int $id): JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $update = SiteUpdate::query()->with('images')->find($id);

        return $update ? response()->json(['data' => $this->withStats($update)]) : $this->notFound();
    }

    /** POST /admin/updates — always a draft: publishing is its own step. */
    public function store(Request $request): JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $data = $this->validated($request);
        $update = new SiteUpdate($data);
        $update->status = SiteUpdate::STATUS_DRAFT;
        $update->created_by = $request->user()->id;
        $update->updated_by = $request->user()->id;
        $update->auditSource = 'admin_updates';
        $update->save();

        return response()->json(['data' => $this->withStats($update->load('images'))], 201);
    }

    /** PUT /admin/updates/{id} — the content. Status changes go through publish / unpublish / archive. */
    public function update(Request $request, int $id): JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $update = SiteUpdate::query()->find($id);
        if (! $update) {
            return $this->notFound();
        }

        $update->fill($this->validated($request));
        $update->updated_by = $request->user()->id;
        $update->auditSource = 'admin_updates';
        $update->save();

        return response()->json(['data' => $this->withStats($update->load('images'))]);
    }

    /**
     * POST /admin/updates/{id}/publish {published_at?}
     * Publishing stamps the time ONCE: publishing again after an unpublish keeps the first time, so nobody gets the same
     * entry as "new" a second time. A time in the future schedules it; until then no reader can see it.
     */
    public function publish(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['published_at' => 'sometimes|nullable|date']);

        return $this->transition($request, $id, function (SiteUpdate $u) use ($v) {
            $u->status = SiteUpdate::STATUS_PUBLISHED;
            if ($u->published_at === null) {
                $u->published_at = ! empty($v['published_at']) ? Carbon::parse($v['published_at']) : now();
            }
            $u->auditDescription = 'Published: '.$u->title;
        });
    }

    /** POST /admin/updates/{id}/unpublish — back to a draft; nobody sees it, the receipts stay. */
    public function unpublish(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, function (SiteUpdate $u) {
            $u->status = SiteUpdate::STATUS_DRAFT;
            $u->auditDescription = 'Unpublished: '.$u->title;
        });
    }

    /** POST /admin/updates/{id}/archive — out of the feed, kept in the admin record. */
    public function archive(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, function (SiteUpdate $u) {
            $u->status = SiteUpdate::STATUS_ARCHIVED;
            $u->auditDescription = 'Archived: '.$u->title;
        });
    }

    /** DELETE /admin/updates/{id} — a soft delete: the row and its receipts stay for the record. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $update = SiteUpdate::query()->find($id);
        if (! $update) {
            return $this->notFound();
        }

        $update->auditSource = 'admin_updates';
        $update->delete();

        return response()->json(['data' => true]);
    }

    // ── Pictures ────────────────────────────────────────────────────────────

    /** POST /admin/updates/{id}/images — one file per request (progress per file, no post_max_size cliffs). */
    public function storeImage(Request $request, int $id): JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $data = $request->validate([
            'photo' => 'required|file|mimes:jpeg,jpg,png,webp|max:15360',
            'kind' => ['sometimes', Rule::in(SiteUpdateImage::KINDS)],
            'admin_only' => 'sometimes|boolean',
            // A desktop screenshot keeps more width than a phone one.
            'wide' => 'sometimes|boolean',
            'alt' => 'sometimes|nullable|string|max:300',
            'caption' => 'sometimes|nullable|string|max:300',
        ], ['photo.max' => 'Each picture must be 15MB or smaller.']);

        $update = SiteUpdate::query()->find($id);
        if (! $update) {
            return $this->notFound();
        }

        try {
            $image = $this->images->store($update, $request->file('photo'), [
                'kind' => $data['kind'] ?? null,
                'admin_only' => $request->boolean('admin_only'),
                'wide' => $request->boolean('wide'),
                'alt' => $data['alt'] ?? null,
                'caption' => $data['caption'] ?? null,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->withStats($update->load('images')), 'image_id' => (int) $image->id], 201);
    }

    /** PUT /admin/updates/images/{image} — alt text, caption, kind, who sees it. */
    public function updateImage(Request $request, int $image): JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $data = $request->validate([
            'kind' => ['sometimes', Rule::in(SiteUpdateImage::KINDS)],
            'admin_only' => 'sometimes|boolean',
            'alt' => 'sometimes|nullable|string|max:300',
            'caption' => 'sometimes|nullable|string|max:300',
        ]);

        $row = SiteUpdateImage::query()->find($image);
        if (! $row) {
            return $this->notFound();
        }

        $row->fill($data)->save();

        return response()->json(['data' => $this->withStats(SiteUpdate::query()->with('images')->findOrFail($row->site_update_id))]);
    }

    /** DELETE /admin/updates/images/{image} — the row goes; the file stays on S3 (the gallery convention). */
    public function destroyImage(int $image): JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $row = SiteUpdateImage::query()->find($image);
        if (! $row) {
            return $this->notFound();
        }

        $row->delete();

        return response()->json(['data' => true]);
    }

    /** POST /admin/updates/{id}/images/reorder {ids: []} — the order the pictures are shown in. */
    public function reorderImages(Request $request, int $id): JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $v = $request->validate(['ids' => 'required|array|min:1|max:50', 'ids.*' => 'integer']);

        $update = SiteUpdate::query()->find($id);
        if (! $update) {
            return $this->notFound();
        }

        DB::transaction(function () use ($v, $update) {
            foreach (array_values($v['ids']) as $position => $imageId) {
                SiteUpdateImage::query()->where('site_update_id', $update->id)->whereKey($imageId)->update(['sort_order' => $position + 1]);
            }
        });

        return response()->json(['data' => $this->withStats($update->load('images'))]);
    }

    // ── Who saw it ──────────────────────────────────────────────────────────

    /** GET /admin/updates/{id}/people?state=&team_id=&q=&page=&per_page= */
    public function people(Request $request, int $id): JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $v = $this->peopleFilters($request);
        $update = SiteUpdate::query()->find($id);
        if (! $update) {
            return $this->notFound();
        }

        $perPage = (int) ($v['per_page'] ?? 25);
        $page = SiteUpdateStats::people($update, $v['state'] ?? null, $v['q'] ?? null, $this->teamAgentIds($v['team_id'] ?? null))->paginate($perPage);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => [
                'user_id' => (int) $r->user_id,
                'name' => $r->name,
                'email' => $r->email,
                'role' => $r->role,
                'seen_at' => $this->iso($r->seen_at),
                'got_it_at' => $this->iso($r->got_it_at),
                'liked_at' => $this->iso($r->liked_at),
                'tried_at' => $this->iso($r->tried_at),
            ])->all(),
            'stats' => SiteUpdateStats::for($update),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** GET /admin/updates/{id}/people/export?state=&team_id=&q= — CSV of the same list. */
    public function export(Request $request, int $id): StreamedResponse|JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $v = $this->peopleFilters($request);
        $update = SiteUpdate::query()->find($id);
        if (! $update) {
            return $this->notFound();
        }

        $query = SiteUpdateStats::people($update, $v['state'] ?? null, $v['q'] ?? null, $this->teamAgentIds($v['team_id'] ?? null));
        $name = 'update-'.$update->slug.'-'.($v['state'] ?? 'everyone').'.csv';

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Name', 'Email', 'Role', 'Seen', 'Got it', 'Thumbs up', 'Tried it'], ',', '"', '\\');

            // Names are typed by the people themselves: a cell that starts with = + - @ is a formula to a spreadsheet.
            $query->orderBy('u.id')->chunk(500, function ($rows) use ($out) {
                foreach ($rows as $r) {
                    fputcsv($out, array_map([InactiveAgentsPreviewController::class, 'cell'], [
                        $r->name, $r->email, $r->role,
                        $r->seen_at ? $this->iso($r->seen_at) : '', $r->got_it_at ? $this->iso($r->got_it_at) : '',
                        $r->liked_at ? 'yes' : '', $r->tried_at ? 'yes' : '',
                    ]), ',', '"', '\\');
                }
            });

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:160',
            'summary' => 'required|string|max:500',
            'what_changed' => 'nullable|string|max:1200',
            'where_to_find' => 'nullable|string|max:400',
            'what_to_do' => 'nullable|string|max:600',
            'kind' => ['required', Rule::in(SiteUpdate::KINDS)],
            'area' => ['required', Rule::in(SiteUpdate::AREAS)],
            'audience' => 'required|array|min:1|max:4',
            'audience.*' => ['string', Rule::in(SiteUpdate::AUDIENCES)],
            'show_popup' => 'sometimes|boolean',
            'is_pinned' => 'sometimes|boolean',
            'try_path' => ['nullable', 'string', 'max:255', 'regex:'.self::TRY_PATH],
            'feature_key' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'],
            'internal_notes' => 'nullable|string|max:5000',
        ], [
            'try_path.regex' => 'Try it must be a page inside the dashboard, like /agent/my-listings.',
            'feature_key.regex' => 'The tag name uses lowercase letters, numbers and underscores.',
        ]);

        $data['audience'] = SiteUpdate::cleanAudience($data['audience']);
        foreach (['what_changed', 'where_to_find', 'what_to_do', 'try_path', 'feature_key', 'internal_notes'] as $field) {
            if (array_key_exists($field, $data) && is_string($data[$field]) && trim($data[$field]) === '') {
                $data[$field] = null;
            }
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function peopleFilters(Request $request): array
    {
        return $request->validate([
            'state' => ['sometimes', 'nullable', Rule::in(['not_seen', 'seen', 'got_it', 'liked', 'tried'])],
            'team_id' => 'sometimes|nullable|integer',
            'q' => 'sometimes|nullable|string|max:100',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:5|max:100',
        ]);
    }

    /** The agents of one team (active members), or null for no team filter. @return list<int>|null */
    private function teamAgentIds(mixed $teamId): ?array
    {
        if ($teamId === null || $teamId === '') {
            return null;
        }

        return DB::table('team_agents')->where('team_id', (int) $teamId)->where('status', 'active')
            ->pluck('agent_id')->map(fn ($i) => (int) $i)->all();
    }

    private function transition(Request $request, int $id, \Closure $change): JsonResponse
    {
        if ($refusal = $this->notReady()) {
            return $refusal;
        }

        $update = SiteUpdate::query()->with('images')->find($id);
        if (! $update) {
            return $this->notFound();
        }

        $change($update);
        $update->updated_by = $request->user()->id;
        $update->auditSource = 'admin_updates';
        $update->save();

        return response()->json(['data' => $this->withStats($update)]);
    }

    private function withStats(SiteUpdate $update): array
    {
        return SiteUpdatePresenter::forAdmin($update) + [
            // Nobody can have seen a draft, so no audience count for one.
            'stats' => $update->status === SiteUpdate::STATUS_DRAFT ? null : SiteUpdateStats::for($update),
        ];
    }

    private function iso(mixed $value): ?string
    {
        return $value ? date('c', strtotime((string) $value)) : null;
    }

    private function notReady(): ?JsonResponse
    {
        return SiteUpdateSchema::ready() ? null : response()->json(['message' => 'Updates are not ready yet: the database update has not been run.'], 503);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Update not found.'], 404);
    }
}
