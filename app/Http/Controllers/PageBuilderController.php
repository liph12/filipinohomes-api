<?php

namespace App\Http\Controllers;

use App\Http\Resources\PageBuilderResource;
use App\Models\Agent;
use App\Models\PageBuilder;
use App\Natcon\Services\LandingCachePurger;
use App\Services\Dashboard\AgentViewDays;
use App\Services\PageBuilder\PageBuilderCachePurger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PageBuilderController extends Controller
{
    /**
     * The events listed on an agent's page come from the page's agent and the page itself (AgentEventPlacement), so a page that is
     * created, deleted, restored or given another address moves them: the lists of agents' events are purged with it
     * (`$events`; no path, one POST, only on those four, never on an ordinary edit).
     */
    public function __construct(private PageBuilderCachePurger $purger, private LandingCachePurger $events) {}

    private function trackingIdentifier(Request $request): string
    {
        if ($request->user()) {
            return 'user_'.$request->user()->id;
        }

        $deviceId = $request->input('device_id')
            ?? $request->header('X-Device-Id')
            ?? $request->header('x-device-id')
            ?? $request->cookie('device_id');

        if ($deviceId) {
            return 'dev_'.(string) $deviceId.'|'.(string) $request->ip();
        }

        $ua = (string) ($request->userAgent() ?? 'unknown');
        $ip = (string) $request->ip();

        return 'guest_'.substr(hash('sha256', $ip.'|'.$ua), 0, 32);
    }

    public function index(Request $request)
    {
        $perPage = (int) ($request->input('per_page', 12));

        $query = PageBuilder::query();
        $this->applyPageSearch($query, (string) $request->input('search', ''));

        // Public callers (the /page/agents hub and the page sitemap) opt in with
        // `public=1` and must not list a page the public would get a 404 for:
        // an admin's page before they've posted a listing — see
        // guardInactiveAgentPage(). The admin Page List omits the flag and keeps
        // every page.
        if ($request->boolean('public')) {
            $query->where(function ($q) {
                $q->whereDoesntHave('agent.user.role', fn ($r) => $r->where('name', 'admin'))
                    ->orWhereHas('agent', fn ($a) => $a->eligibleForPublicDirectory());
            });
        }

        // Default order: most-viewed first (biggest clicks → smallest) when no
        // explicit sort is requested.
        if (! $this->applyPageSort($query, $request)) {
            $query->orderByDesc('clicks');
        }

        // Each page's agent in one query, with how many of their listings the public can see (the directory card's
        // "Cebu City · 35 listings").
        $query->with([
            'agent' => fn ($a) => $a->withCount(['listings as public_listings_count' => fn ($l) => $l->publiclyListed()]),
            'agent.user',
        ]);

        return PageBuilderResource::collection($query->paginate($perPage));
    }

    /**
     * Filter agent pages by title or the page agent's name. Shared by the
     * active list (index) and the trashed list (deleted).
     *
     * Every word must match the title or a part of the agent's name, so a
     * full name works: "Juan Dela Cruz" → Juan (first) + Dela, Cruz (last).
     * The whole phrase still matches a title as before.
     */
    protected function applyPageSearch($query, string $search): void
    {
        $search = trim(preg_replace('/\s+/', ' ', $search));
        if ($search === '') {
            return;
        }
        $like = fn (string $v) => '%'.addcslashes($v, '%_\\').'%';
        $words = array_slice(array_values(array_unique(explode(' ', $search))), 0, 6);

        $query->where(function ($q) use ($search, $words, $like) {
            $q->where('title', 'like', $like($search))
                ->orWhere(function ($all) use ($words, $like) {
                    foreach ($words as $word) {
                        $all->where(fn ($w) => $w->where('title', 'like', $like($word))
                            ->orWhereHas('agent', fn ($a) => $a->where('first_name', 'like', $like($word))
                                ->orWhere('middle_name', 'like', $like($word))
                                ->orWhere('last_name', 'like', $like($word))));
                    }
                });
        });
    }

    /**
     * Server-side sort across the WHOLE dataset (not just the current page).
     * Supported: title, views (clicks), agent (by the page agent's name).
     * Returns false (no order applied) when no/unknown sort is requested so
     * the caller can fall back to its default ordering.
     */
    protected function applyPageSort($query, Request $request): bool
    {
        $sortBy = (string) $request->input('sort_by', '');
        $sortDir = strtolower((string) $request->input('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        // Every branch ends with an `id` tie-break: without it, rows that share
        // a sort value (e.g. equal clicks) have no stable order between queries,
        // so one row can appear on two pages while another is skipped.
        switch ($sortBy) {
            case 'title':
                $query->orderBy('title', $sortDir)->orderBy('page_builder.id');

                return true;
            case 'views':
                $query->orderBy('clicks', $sortDir)->orderBy('page_builder.id');

                return true;
            case 'created':
                $query->orderBy('created_at', $sortDir)->orderBy('page_builder.id');

                return true;
            case 'agent':
                // Order by the related agent's name via a correlated subquery
                // so pagination + select(*) stay intact (no join duplication).
                $query
                    ->orderBy(Agent::select('first_name')->whereColumn('agents.id', 'page_builder.agent_id'), $sortDir)
                    ->orderBy(Agent::select('last_name')->whereColumn('agents.id', 'page_builder.agent_id'), $sortDir)
                    ->orderBy('page_builder.id');

                return true;
            default:
                return false;
        }
    }

    public function checkSlug(Request $request): JsonResponse
    {
        $slug = $request->input('slug', '');
        $excludeId = $request->input('exclude_id');

        $query = PageBuilder::where('slug', $slug);
        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        return response()->json([
            'available' => ! $query->exists(),
        ]);
    }

    public function show(string $slug)
    {
        $pageBuilder = PageBuilder::where('slug', $slug)->with('agent')->firstOrFail();
        $this->guardInactiveAgentPage($pageBuilder);

        return new PageBuilderResource($pageBuilder);
    }

    public function showByAgent(string $agentId)
    {
        $pageBuilder = PageBuilder::where('agent_id', $agentId)->with('agent')->firstOrFail();
        $this->guardInactiveAgentPage($pageBuilder);

        return new PageBuilderResource($pageBuilder);
    }

    /**
     * Public visibility gate for an agent page: a page whose owning agent is no
     * longer active (inactive/resigned/deactivated) or is soft-deleted 404s for
     * the public — matching the site-wide agent-status gate on listings — while
     * the owning agent, admins, and region secretaries keep access. These routes
     * carry no auth middleware, so the token is resolved on demand via the
     * sanctum guard.
     *
     * An ADMIN's page is also hidden until they have posted a listing — admins
     * work as agents, but one with nothing listed doesn't belong on the public
     * agent pages (Agent::scopeEligibleForPublicDirectory, the same rule the
     * directory uses). Agents' and secretaries' pages are unaffected.
     */
    private function guardInactiveAgentPage(PageBuilder $page): void
    {
        $agent = $page->agent;

        if ($page->publiclyVisible()) {
            return;
        }

        $user = auth('sanctum')->user();
        $privileged = $user && (
            $user->role?->name === 'admin'
            || ($user->agent && $user->agent->id === $page->agent_id)
            || $user->coversRegion(optional($agent)->region)
        );

        if (! $privileged) {
            abort(404);
        }
    }

    public function store(Request $request)
    {
        $user = $request->user();

        $agent = Agent::where('user_id', $user->id)->first();

        if (! $agent) {
            return response()->json([
                'success' => false,
                'message' => 'You must have an agent profile to create a page.',
            ], 403);
        }

        // Check if agent already has a page
        if (PageBuilder::where('agent_id', $agent->id)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'You can only have one page.',
            ], 403);
        }

        $data = $request->validate([
            'title' => 'required|string',
            'slug' => 'nullable|string|unique:page_builder,slug',
            'seo_tags' => 'nullable|array',
            'description' => 'nullable|string',
            'about_me' => 'nullable|string',
            'about_photo' => 'nullable|string|max:2048',
            'brokerage' => 'nullable|string|max:120',
            'office' => 'nullable|string|max:120',
            'heading' => 'nullable|string|max:255',
            'theme' => 'nullable|array',
            'theme.gold' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.brand' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.title' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.description' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.overlay' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'banner_settings' => 'nullable|array',
            'banner_settings.pos_x' => 'nullable|integer|min:0|max:100',
            'banner_settings.pos_y' => 'nullable|integer|min:0|max:100',
            'banner_settings.overlay' => 'nullable|integer|min:0|max:100',
            'banner_settings.zoom' => 'nullable|integer|min:100|max:300',
            'featured_listings' => 'nullable|array',
            'featured_listings.*' => 'integer',
            'banner' => 'nullable|array',
            'gallery' => 'nullable|array',
            'flyers' => 'nullable|array',
            'certificates' => 'nullable|array',
            'awards' => 'nullable|array',
            'video_url' => 'nullable|array',
        ]);

        $data['agent_id'] = $agent->id;

        $page = PageBuilder::create($data);
        $this->purger->purge($page);
        $this->events->purgeAgentEvents();

        return new PageBuilderResource($page);
    }

    public function update(Request $request, $id)
    {
        $pageBuilder = PageBuilder::findOrFail($id);
        $this->authorize('update', $pageBuilder);

        $data = $request->validate([
            'title' => 'sometimes|required|string',
            'slug' => 'sometimes|nullable|string|unique:page_builder,slug,'.$pageBuilder->id,
            'seo_tags' => 'nullable|array',
            'description' => 'nullable|string',
            'about_me' => 'nullable|string',
            'about_photo' => 'nullable|string|max:2048',
            'brokerage' => 'nullable|string|max:120',
            'office' => 'nullable|string|max:120',
            'heading' => 'nullable|string|max:255',
            'theme' => 'nullable|array',
            'theme.gold' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.brand' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.title' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.description' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.overlay' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'banner_settings' => 'nullable|array',
            'banner_settings.pos_x' => 'nullable|integer|min:0|max:100',
            'banner_settings.pos_y' => 'nullable|integer|min:0|max:100',
            'banner_settings.overlay' => 'nullable|integer|min:0|max:100',
            'banner_settings.zoom' => 'nullable|integer|min:100|max:300',
            'featured_listings' => 'nullable|array',
            'featured_listings.*' => 'integer',
            'banner' => 'nullable|array',
            'gallery' => 'nullable|array',
            'flyers' => 'nullable|array',
            'certificates' => 'nullable|array',
            'awards' => 'nullable|array',
            'video_url' => 'nullable|array',
        ]);

        $previousSlug = $pageBuilder->slug;
        $pageBuilder->update($data);
        // The public /website/{slug} is ISR-cached; drop it now so what the
        // agent just saw in the builder preview is what visitors see.
        $this->purger->purge($pageBuilder, $previousSlug);

        if ($previousSlug !== $pageBuilder->slug) {
            $this->events->purgeAgentEvents();
        }

        return new PageBuilderResource($pageBuilder);
    }

    public function destroy(Request $request, $id)
    {
        $pageBuilder = PageBuilder::findOrFail($id);
        $this->authorize('delete', $pageBuilder);

        $pageBuilder->delete();
        $this->purger->purge($pageBuilder);
        $this->events->purgeAgentEvents();

        return response()->json([
            'success' => true,
            'message' => 'Page deleted successfully.',
        ]);
    }

    public function restore(Request $request, $id)
    {
        $pageBuilder = PageBuilder::withTrashed()->findOrFail($id);
        $this->authorize('delete', $pageBuilder);
        $pageBuilder->restore();
        $this->purger->purge($pageBuilder);
        $this->events->purgeAgentEvents();

        return response()->json([
            'success' => true,
            'message' => 'Page restored successfully.',
        ]);
    }

    public function deleted(Request $request)
    {
        $this->authorize('viewDeleted', PageBuilder::class);

        $perPage = (int) ($request->input('per_page', 12));
        $q = PageBuilder::onlyTrashed();
        $this->applyPageSearch($q, (string) $request->input('search', ''));
        // Use the requested sort if any; otherwise default to newest-deleted.
        if (! $this->applyPageSort($q, $request)) {
            $q->orderByDesc('deleted_at');
        }

        return PageBuilderResource::collection($q->paginate($perPage));
    }

    public function trackImpression(Request $request, string $slug)
    {
        $page = PageBuilder::where('slug', $slug)->first();
        if (! $page) {
            return response()->json(['message' => 'Page not found'], 404);
        }

        $identifier = $this->trackingIdentifier($request);

        $now = now('Asia/Manila');
        $today = $now->toDateString();
        $cacheKey = "{$identifier}_page_{$slug}_imp_{$today}";

        if (! Cache::has($cacheKey)) {
            $page->increment('impressions');
            Cache::put($cacheKey, true, $now->copy()->endOfDay());
            $this->countWebsiteView($request, $page);
        }

        return response()->json(['success' => true]);
    }

    /** The same view, by Philippine day and by where its visitor came from — the agent dashboard's "Website views" and "Traffic Source". */
    private function countWebsiteView(Request $request, PageBuilder $page): void
    {
        if ($page->agent_id) {
            app(AgentViewDays::class)->record($request, (int) $page->agent_id, AgentViewDays::WEBSITE);
        }
    }

    public function trackClick(Request $request, string $slug)
    {
        $identifier = $this->trackingIdentifier($request);

        $page = PageBuilder::where('slug', $slug)->first();
        if (! $page) {
            return response()->json(['message' => 'Page not found'], 404);
        }

        $now = now('Asia/Manila');
        $today = $now->toDateString();

        $clickKey = "{$identifier}_page_{$slug}_click";
        $impKey = "{$identifier}_page_{$slug}_imp_{$today}";
        // Ensure impression counted if somehow missed
        if (! Cache::has($impKey)) {
            $page->increment('impressions');
            Cache::put($impKey, true, $now->copy()->endOfDay());
            $this->countWebsiteView($request, $page);
        }

        // Count click once per day per device
        $lastClicked = Cache::get($clickKey);
        if ($lastClicked !== $today) {
            $page->increment('clicks');
            Cache::put($clickKey, $today, $now->copy()->endOfDay());
        }

        return response()->json(['success' => true]);
    }
}
