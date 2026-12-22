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

class PageBuilderController extends Controller
{
    /**
     * The events listed on an agent's page come from the page's agent and the page itself (AgentEventPlacement), so a page that is
     * created, deleted, restored or given another address moves them: the lists of agents' events are purged with it
     * (`$events`; no path, one POST, only on those four, never on an ordinary edit).
     */
    public function __construct(private PageBuilderCachePurger $purger, private LandingCachePurger $events) {}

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

        // Default order: most-viewed first when no explicit sort is requested. Views are `impressions` (the times the
        // website was opened), the number the cards show; `clicks` is a different count and never stands in for it.
        if (! $this->applyPageSort($query, $request)) {
            $query->orderByDesc('impressions')->orderBy('page_builder.id');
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
     * Supported: title, views (times opened: `impressions`), clicks, agent (by the page agent's name).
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
                $query->orderBy('impressions', $sortDir)->orderBy('page_builder.id');

                return true;
            case 'clicks':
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
        $pageBuilder->fill($data);
        // A new banner is the agent's answer to "Hide cover on AgentPages": it shows on the listing again.
        $coverReturns = $pageBuilder->cover_hidden && $pageBuilder->isDirty('banner');
        if ($coverReturns) {
            $pageBuilder->cover_hidden = false;
        }
        $pageBuilder->save();
        // The public /website/{slug} is ISR-cached; drop it now so what the
        // agent just saw in the builder preview is what visitors see.
        $this->purger->purge($pageBuilder, $previousSlug);
        if ($coverReturns) {
            $this->purger->purgeIndex();
        }

        if ($previousSlug !== $pageBuilder->slug) {
            $this->events->purgeAgentEvents();
        }

        return new PageBuilderResource($pageBuilder);
    }

    /**
     * An admin's "Hide cover on AgentPages" / "Show cover": the card on /page/agents shows the branded cover instead of
     * a banner that is a poster or a screenshot full of text. Audited (content category), like other page changes.
     */
    public function setCoverHidden(Request $request, $id)
    {
        $data = $request->validate(['hidden' => 'required|boolean']);
        $pageBuilder = PageBuilder::findOrFail($id);

        $pageBuilder->cover_hidden = (bool) $data['hidden'];
        if ($pageBuilder->isDirty('cover_hidden')) {
            $pageBuilder->auditSource = 'admin_cover_switch';
            $pageBuilder->auditDescription = $pageBuilder->cover_hidden ? 'Cover hidden on AgentPages' : 'Cover shown on AgentPages';
            $pageBuilder->save();
            $this->purger->purgeIndex();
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

    /**
     * The agent's website was opened: a VIEW. Once per device per Philippine day, never for a crawler (the same rule,
     * and the same idea of a visitor, as a listing's and a profile's views: AgentViewDays). It adds to the page's
     * running total (`impressions`, the number shown as "views" on the public pages and on the dashboard) and to the
     * day's count behind the dashboard's "Website views" and "Traffic Source".
     *
     * Opening the website is a click as well, every time: only the view is limited to one a day for a device.
     */
    public function trackImpression(Request $request, string $slug)
    {
        $page = PageBuilder::where('slug', $slug)->first();
        if (! $page) {
            return response()->json(['message' => 'Page not found'], 404);
        }

        if (app(AgentViewDays::class)->firstToday($request, "page_{$page->id}_view")) {
            $page->increment('impressions');
            $this->countWebsiteView($request, $page);
        }
        $this->countClick($request, $page);

        return response()->json(['success' => true]);
    }

    /** The same view, by Philippine day and by where its visitor came from — the agent dashboard's "Website views" and "Traffic Source". */
    private function countWebsiteView(Request $request, PageBuilder $page): void
    {
        if ($page->agent_id) {
            app(AgentViewDays::class)->record($request, (int) $page->agent_id, AgentViewDays::WEBSITE);
        }
    }

    /**
     * A tap on the website's card in the agents directory or on one of its contact buttons: a CLICK, counted every
     * time (never for a crawler). A tap is not a view and adds none: only opening the website is a view
     * (trackImpression, which counts a click too).
     */
    public function trackClick(Request $request, string $slug)
    {
        $page = PageBuilder::where('slug', $slug)->first();
        if (! $page) {
            return response()->json(['message' => 'Page not found'], 404);
        }

        $this->countClick($request, $page);

        return response()->json(['success' => true]);
    }

    /**
     * Every click of a person counts: each opening of the website, each tap on its card in the directory, each tap on
     * a contact button. Clicks are not limited to one a day for a device (only views are). Never for a crawler.
     */
    private function countClick(Request $request, PageBuilder $page): void
    {
        if (app(AgentViewDays::class)->isPerson($request)) {
            $page->increment('clicks');
        }
    }
}
