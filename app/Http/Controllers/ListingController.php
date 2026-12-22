<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RoleMiddleware;
use App\Http\Resources\ListingResource;
use App\Http\Resources\ListingResourceCollection;
use App\Mail\ListingFlaggedMailer;
use App\Mail\ListingVerifiedMailer;
use App\Models\Agent;
use App\Models\Audit;
use App\Models\Category;
use App\Models\Listing;
use App\Models\ListingInquiry;
use App\Models\Property;
use App\Models\PropertySubtype;
use App\Models\User;
use App\Rules\PlausibleListingPrice;
use App\Services\Agent\AgentCachePurger;
use App\Services\AuditMailService;
use App\Services\ExpoPushService;
use App\Services\Listing\AgentInsightsService;
use App\Services\Listing\HeatmapBoundaryService;
use App\Services\Listing\ListingByCityService;
use App\Services\Listing\ListingByProvinceService;
use App\Services\Listing\ListingByStatusService;
use App\Services\Listing\ListingByTypeService;
use App\Services\Listing\ListingClusterService;
use App\Services\Listing\ListingCreatedService;
use App\Services\Listing\ListingDealsService;
use App\Services\Listing\ListingDemandService;
use App\Services\Listing\ListingFeed;
use App\Services\Listing\ListingFeedSwitch;
use App\Services\Listing\ListingHeatmapService;
use App\Services\Listing\ListingPriceChanger;
use App\Services\Listing\ListingPriceInsightsService;
use App\Services\Listing\ListingQualityService;
use App\Services\Listing\ListingStatusChanger;
use App\Services\Listing\ListingSummaryService;
use App\Services\Listing\ListingTopCreatorsService;
use App\Services\Listing\ListingVisibilityChanger;
use App\Services\Project\ProjectService;
use App\Services\Reports\Executive\ReportRange;
use App\Services\TeamLeadershipService;
use App\Support\IslandMap;
use App\Support\RegionMap;
use App\Support\RolePreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use OwenIt\Auditing\Events\AuditCustom;

class ListingController extends Controller
{
    /** Fewest priced listings of a type before the listing page's price table widens its scope. */
    private const PRICE_CONTEXT_MIN = 10;

    private function dashboardBucketLabel(string $bucketStart, string $granularity): string
    {
        return match ($granularity) {
            'year' => substr($bucketStart, 0, 4),
            'month' => date('M Y', strtotime($bucketStart)),
            default => date('M j, Y', strtotime($bucketStart)),
        };
    }

    public function __construct()
    {
        $this->middleware('auth:sanctum')->except(['index', 'show', 'featured', 'listingsByLocation', 'resolveByKeywordsAndSlug', 'listingsByLocationAll', 'listingByCityAll', 'sitemapSearchLocations', 'priceContext']);
        $this->middleware(RoleMiddleware::class.':agent,admin')->only(['store']);
        $this->middleware(RoleMiddleware::class.':admin')->only(['updateIsFeatured']);
    }

    public function listingsByLocation(Request $request)
    {
        $search = $request->input('search');
        if (str_contains($search, '-')) {
            $terms = explode('-', $search);
        } else {
            $terms = explode(' ', $search);
        }

        $locations = Property::select(
            'properties.address_id',
            'properties.address',
            'barangays.name as barangay',
            'cities.name as city',
            'provinces.name as province',
            DB::raw('COUNT(*) as total_properties')
        )->whereHas('publicListing')
            ->join('barangays', 'barangays.id', '=', 'properties.address_id')
            ->join('cities', 'cities.id', '=', 'barangays.city_id')
            ->join('provinces', 'provinces.id', '=', 'cities.province_id')
            ->where(function ($q) use ($terms) {
                foreach ($terms as $w) {
                    $q->where('properties.address', 'LIKE', "%{$w}%");
                }
            })
            ->groupBy(
                'properties.address_id',
                'properties.address',
                'barangays.name',
                'cities.name',
                'provinces.name'
            )
            ->orderByDesc('total_properties')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'barangay_id' => $row->address_id,
                'address' => $row->address,
                'label' => "{$row->barangay}, {$row->city}, {$row->province}",
                'total_properties' => $row->total_properties,
            ]);

        return response()->json($locations);
    }

    public function listingsByLocationAll()
    {
        $locations = Property::select(
            'properties.address_id',
            'properties.address',
            'barangays.name as barangay',
            'cities.name as city',
            'provinces.name as province',
            DB::raw('COUNT(*) as total_properties')
        )->whereHas('publicListing')
            ->join('barangays', 'barangays.id', '=', 'properties.address_id')
            ->join('cities', 'cities.id', '=', 'barangays.city_id')
            ->join('provinces', 'provinces.id', '=', 'cities.province_id')
            ->groupBy(
                'properties.address_id',
                'properties.address',
                'barangays.name',
                'cities.name',
                'provinces.name'
            )
            ->orderByDesc('total_properties')
            ->get()
            ->map(fn ($row) => [
                'barangay_id' => $row->address_id,
                'address' => $row->address,
                'label' => "{$row->barangay}, {$row->city}, {$row->province}",
                'total_properties' => $row->total_properties,
            ]);

        return response()->json($locations);
    }

    /**
     * GET /sitemap/search-locations?per_page=&page=&min_total=: the free-text addresses with at least `min_total`
     * publicly listed properties, most first, each with its slug. The website pre-builds those address pages at
     * production build time (getAllSearchLocationSlugs).
     *
     * It used to start from every property and test each for a public listing (a nested EXISTS, then the agent's
     * status inside that), and the paginator ran the whole GROUP BY a second time to count the pages: 504 after 20 s
     * on every call (2026-12-22). Now it starts from the public listings with plain joins, the same gates as
     * Listing::publiclyListed() (public, not deleted, the agent's status keeps listings up and the agent is not
     * deleted), counts properties as before (COUNT DISTINCT: a property with two public listings counts once), and
     * is computed once per min_total for 6 hours and paged in PHP.
     */
    public function sitemapSearchLocations(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 1000), 1000));
        $page = max(1, (int) $request->input('page', 1));
        $minTotal = max(1, (int) $request->input('min_total', 1));

        $rows = Cache::remember("sitemap:search-locations:v2:{$minTotal}", now()->addHours(6), fn () => DB::table('listings')
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->join('agents', function ($join) {
                $join->on('agents.id', '=', 'listings.agent_id')
                    ->whereIn('agents.status', Agent::LISTING_STATUSES)
                    ->whereNull('agents.deleted_at');
            })
            // An address whose barangay, city and province are all on file (as before: inner joins).
            ->join('barangays', 'barangays.id', '=', 'properties.address_id')
            ->join('cities', 'cities.id', '=', 'barangays.city_id')
            ->join('provinces', 'provinces.id', '=', 'cities.province_id')
            ->where('listings.visibility', 'public')
            ->whereNull('listings.deleted_at')
            ->whereNull('properties.deleted_at')
            ->groupBy('properties.address')
            ->havingRaw('COUNT(DISTINCT properties.id) >= ?', [$minTotal])
            ->orderByDesc('total_properties')
            ->orderBy('properties.address')
            ->selectRaw('properties.address AS address, COUNT(DISTINCT properties.id) AS total_properties')
            ->get()
            ->map(fn ($row) => [
                'address' => $row->address,
                'slug' => Str::slug((string) $row->address),
                'total' => (int) $row->total_properties,
            ])
            ->all());

        $total = count($rows);

        return response()->json([
            'data' => array_values(array_slice($rows, ($page - 1) * $perPage, $perPage)),
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'total' => $total,
            ],
        ]);
    }

    public function listingByCityAll()
    {
        // Effective city = COALESCE(geo pin, agent-picked barangay's city) —
        // identical semantics to SitemapController@locationCounts and the
        // public `city_id` filter in Listing::scopeFilter, so the frontend's
        // city registry, sitemap counts, and on-page results all agree.
        // city_id/province_id are ADDITIVE response fields: the frontend uses
        // them to filter relationally; their presence is also its deploy gate
        // (an old backend without ids ⇒ the frontend keeps the address-text
        // fallback, so deploy order can't break location filtering).
        $cities = Property::select(
            'cities.id as city_id',
            'provinces.id as province_id',
            'cities.name as city',
            'provinces.name as province',
        )->whereHas('publicListing')
            ->leftJoin('barangays', 'barangays.id', '=', 'properties.address_id')
            ->join('cities', 'cities.id', '=', DB::raw('COALESCE(properties.geo_city_id, barangays.city_id)'))
            ->join('provinces', 'provinces.id', '=', 'cities.province_id')
            ->groupBy('cities.id', 'provinces.id', 'cities.name', 'provinces.name')
            ->get();

        return response()->json($cities);
    }

    public function index(Request $request): ListingResourceCollection
    {
        // Public page size is a fixed 12 — the browse grid, homepage search,
        // and programmatic typed pages all depend on that fixed layout, so the
        // default path is left untouched. The listing-detail recommendation
        // rails (Similar / More-by-Type / Related) opt into a wider candidate
        // pool via `pool`, because they filter the result client-side (by type,
        // image presence, active status) and a 12-row pool can starve a rail.
        // Clamped to 60 so a crafted value can't blow up the query.
        $perPage = $request->filled('pool')
            ? max(1, min((int) $request->input('pool'), 60))
            : 12;

        // The agent-website /properties page (frontend: [slug]/properties/
        // page.tsx + agent-properties.tsx) is the only caller that scopes
        // this endpoint to one agent via `agent_id` — every other caller
        // (the general public browse, homepage search, programmatic typed
        // pages) omits it. That page shows an agent's own public listings
        // regardless of moderation flag (publiclyListed() now shows flagged too,
        // so the two scopes match today).
        $isAgentScoped = (int) $request->input('agent_id') > 0;

        // The public result pages can be ordered in three groups: available with a price that can be
        // shown, then available with a price shown as "Price on request", then sold / rented / leased
        // (see ListingFeed). Off until the `listings.feed.order` switch says so. The detail-page rails
        // (`pool`) and an agent's own page keep the newest-update order.
        if (! $isAgentScoped
            && ! $request->filled('pool')
            && ListingFeedSwitch::order() === ListingFeedSwitch::ORDER_GROUPS) {
            $scoped = Listing::publiclyListed()->filter($request);

            return new ListingResourceCollection(
                ListingFeed::paginate($request, $scoped, $perPage, $this->publicFeedRelations())
            );
        }

        $listings = ($isAgentScoped ? Listing::visibleOnAgentPage() : Listing::publiclyListed())
            ->with($this->publicFeedRelations())
            ->filter($request)
            // Boosted listings lead the result pages they belong on (not an agent's own page, nor the detail-page
            // rails, which keep the newest-update order alone).
            ->when(! $isAgentScoped && ! $request->filled('pool'), function ($q) {
                [$boosted, $bindings] = ListingFeed::boostedSql();
                $q->orderByRaw("CASE WHEN {$boosted} THEN 0 ELSE 1 END", $bindings);
            })
            ->orderByDesc('updated_at')
            ->paginate($perPage);

        return new ListingResourceCollection($listings);
    }

    /**
     * The relations a result page reads, eager-loaded so a page costs a fixed number of queries
     * instead of N+1 per listing.
     *
     * @return array<int|string, mixed>
     */
    private function publicFeedRelations(): array
    {
        return [
            // PropertyResource reads barangay→city→province + furnishing;
            // PropertySubtypeResource reads ->type; AgentResource reads ->user.
            'property.propertyAttribute.subtype.type',
            // nearbyFacility is whenLoaded() in PropertyResource and the browse
            // grid card never renders it — so it's loaded only on the detail
            // page (resolveByKeywordsAndSlug), not here. Saves one query + the
            // hasMany facility rows on every browse page.
            'property.barangay.city.province',
            'property.furnishing',
            // The project the listing is LINKED to (properties.project_id), by its own name and slug, as two
            // columns of the property (project_name, project_slug) rather than the whole project: a card shows the
            // project's name and links to it, and for some listings the property's own name holds the listing's
            // title, not the project's, so the name can only come from here.
            'property' => fn ($q) => $q->withProjectLabel(),
            'category',
            // "For Assume" money — the card shows cash-out AND all-in, so
            // without this every pasalo card would lazy-load its own row.
            'assumeDetail',
            'agent' => function ($q) {
                $q->withCount('listings');
            },
            // withCount/withMax feed AgentResource's last_login_at + login_count
            // without an N+1 per listing's agent.
            'agent.user' => fn ($q) => $q->withCount('loginLogs')->withMax('loginLogs', 'logged_in_at'),
            // AgentResource emits page_slug from pageBuilder — eager-load it so
            // the card's agent link doesn't lazy-load one row per listing.
            'agent.pageBuilder',
        ];
    }

    public function resolveByKeywordsAndSlug(Request $request)
    {
        $listing = null;
        $found = null;
        if ($slug = $request->input('slug')) {
            // One hydrated lookup (was two: a bare lookup for click-tracking + a
            // public lookup for display). Eager-load the full Resource graph to
            // avoid the barangay/city/province + agent.user N+1 on the detail page.
            $resourceGraph = [
                'property.propertyAttribute.subtype.type',
                'property.nearbyFacility',
                'property.barangay.city.province',
                'property.furnishing',
                // Parent project (when the property belongs to one) for the
                // project card shown below the agent on the detail page.
                'property.project' => fn ($q) => $q->withCount(['properties' => fn ($p) => $p->where('is_project', true)]),
                'category',
                // The detail page renders the full assume money breakdown.
                'assumeDetail',
                'agent' => function ($q) {
                    $q->withCount('listings');
                },
                'agent.user' => fn ($q) => $q->withCount('loginLogs')->withMax('loginLogs', 'logged_in_at'),
                // AgentResource emits page_slug from pageBuilder — eager-load it so
                // the card's agent link doesn't lazy-load one row per listing.
                'agent.pageBuilder',
            ];

            $found = Listing::whereRaw('LOWER(slug) = ?', [strtolower($slug)])
                ->with($resourceGraph)
                ->first();

            // Slug-history fallback: the requested slug was this listing's URL
            // before a deliberate rename (listing_slug_histories, written by
            // the Listing `updating` observer). Return the listing under its
            // CURRENT slug — the frontend compares slugs and 301s, so an old
            // indexed/shared URL transfers its value instead of 404ing.
            if ($found === null) {
                $historyListingId = DB::table('listing_slug_histories')
                    ->whereRaw('LOWER(slug) = ?', [strtolower($slug)])
                    ->value('listing_id');
                if ($historyListingId) {
                    $found = Listing::where('id', $historyListingId)
                        ->with($resourceGraph)
                        ->first();
                }
            }

            if ($found) {
                // A fetch is a view only when it names the device that is looking (an app showing
                // the listing to a person). The website's own listing page is rendered and cached
                // on the server: that fetch is nobody, and used to add one "view" a day to a listing
                // whether a hundred people looked or none did. The page now reports each visitor's
                // view itself — POST /listings/{id}/view (ListingViewController).
                $deviceId = $request->input('device_id');
                $cacheKey = "listing_{$found->id}_clicked_by_{$deviceId}";

                if ($deviceId && ! Cache::has($cacheKey)) {
                    $found->timestamps = false;
                    $found->increment('clicks');
                    $found->timestamps = true;
                    Cache::put($cacheKey, true, now()->addDay());
                    // The same view, by Philippine day — the dashboard's "listing views" trend.
                    DB::statement(
                        'INSERT INTO listing_view_days (date, listing_id, views) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE views = views + 1',
                        [now('Asia/Manila')->toDateString(), $found->id],
                    );
                }

                // Any listing whose owning agent's status keeps listings up
                // (Agent::LISTING_STATUSES: active, and deactivated, whose buyers
                // the Designated Agent attends to) resolves by its direct link —
                // private listings included, so an agent can share a private
                // listing's URL. Private rows stay out of every
                // browse/search/sitemap surface (those use publiclyListed()); the
                // frontend marks a private detail page noindex. A listing of an
                // inactive/resigned/terminated (or soft-deleted) agent is
                // treated as not-viewable → the "no longer available" page below.
                $agentActive = (bool) $found->agent?->listsPublicly();
                $listing = $agentActive ? $found : null;
            }
        }

        // When the slug matched no viewable listing, work out WHY so the frontend
        // can show a clear "no longer available" page (HTTP 200 + noindex) instead
        // of a bare 404 — an inactive agent's row ($found) vs a soft-deleted row.
        // A truly unknown slug stays reason=null (genuine 404 on the frontend).
        $reason = null;            // null | 'deleted' | 'agent_inactive'
        $goneListing = null;       // { name, location } for the page heading
        if ($listing === null && ! empty($slug)) {
            $row = null;
            if ($found) {
                // Listing whose owning agent is no longer active — show the
                // "no longer available" page (HTTP 200 + noindex) so the URL
                // drops from the index while a human with the link sees why.
                $reason = 'agent_inactive';
                $row = $found;
            } else {
                $row = Listing::onlyTrashed()
                    ->whereRaw('LOWER(slug) = ?', [strtolower($slug)])
                    ->with(['property.barangay.city'])
                    ->first();
                if ($row) {
                    $reason = 'deleted';
                }
            }
            if ($reason && $row) {
                // name was already public when indexed; location is coarse (city).
                $goneListing = [
                    'name' => $row->name,
                    'location' => optional($row->property?->barangay?->city)->name,
                ];
            }
        }

        // Serialize the paginated index() result through ->response() so we
        // get both data + Laravel's default paginator meta (current_page,
        // last_page, per_page, total). Embedding the ResourceCollection
        // directly drops the meta and only exposes the items array.
        $indexResponse = $this->index($request)->response()->getData(true);
        $indexMeta = $indexResponse['meta'] ?? [];

        // Parent-project card on the unit page: same unit_stats + public-unit
        // counts as the /projects directory card, instead of the bare model.
        if ($listing?->property?->project) {
            app(ProjectService::class)->hydrateCardStats($listing->property->project);
        }

        // The listing page's own data (as in show()): a deactivated agent, or an inactive one whose buyers go to a
        // Designated Agent, shows Filipinohomes as the contact.
        if ($listing !== null) {
            $listing->setAttribute('contact_filipinohomes', app(\App\Services\Inquiry\DesignatedAgent::class)->contactIsFilipinohomes($listing));
        }

        return [
            'property' => $listing === null ? null : new ListingResource($listing),
            'reason' => $reason,
            'gone_listing' => $goneListing,
            'resource' => $indexResponse['data'] ?? [],
            'meta' => [
                'page' => $indexMeta['current_page'] ?? 1,
                'per_page' => $indexMeta['per_page'] ?? 12,
                'total' => $indexMeta['total'] ?? 0,
                'last_page' => $indexMeta['last_page'] ?? 1,
            ],
        ];
    }

    public function myListings(Request $request)
    {
        $user = $request->user();

        // "My" listings = the caller's own. A signed-in user with no agents row
        // (OTP-signup client, editor, region-less secretary) owns none.
        //
        // ⚠️ NOT `where('agent_id', $user->agent?->id)`: Builder::where($col,
        //    null) is rewritten to `WHERE $col IS NULL`, which matches
        //    orphaned rows rather than nothing.
        //
        // ⚠️ And NOT `?? 0` either, even though 0 can never be an
        //    auto-increment agents.id today. That is the schema being
        //    load-bearing for a security property — the same reasoning
        //    dashboard() below explicitly refuses. `1 = 0` owes the schema
        //    nothing: it cannot match a row whatever agent_id ever becomes.
        $agentId = $user->agent?->id;
        $query = $agentId
            ? Listing::where('agent_id', $agentId)
            : Listing::whereRaw('1 = 0');

        // Soft-deleted view: when `trashed=1`, return ONLY soft-deleted
        // listings. A soft-deleted listing's property/attribute are trashed
        // too (see destroy()), so the property `whereHas` clauses below must
        // opt those rows back in.
        // `removed=1` is a subset of the soft-deleted set: only listings the
        // photo-migration soft-deleted (photos_migrated_at + migration note
        // both set). It implies the trashed view.
        $removed = filter_var($request->input('removed'), FILTER_VALIDATE_BOOLEAN);
        $trashed = filter_var($request->input('trashed'), FILTER_VALIDATE_BOOLEAN) || $removed;
        if ($trashed) {
            $query->onlyTrashed();
        }
        if ($removed) {
            $query->whereNotNull('listings.photos_migration_note');
        } elseif ($trashed) {
            // Plain deleted view excludes the photo-migration "removed" subset
            // (those carry a migration note) so the two views never overlap.
            $query->whereNull('listings.photos_migration_note');
        }

        // whereHas('property', ...) helper that opts trashed rows back in
        // when viewing the deleted set.
        $propHas = function ($q, callable $cb) use ($trashed) {
            return $q->whereHas('property', function ($sub) use ($cb, $trashed) {
                if ($trashed) {
                    $sub->withTrashed();
                }
                $cb($sub);
            });
        };

        // ── Search (applied to everything) ───────────────────────────────────
        $this->applyListingSearch($query, $request, $trashed);

        $status = $request->input('status');
        $visibility = $request->input('visibility');
        $category = $request->input('category');
        $featured = $request->input('featured'); // '1' | '0' | 'true' | 'false' | 'all' | null
        $atsStatus = $request->input('ats_status'); // 'pending' | 'approved' | 'expired'
        $subtypes = $request->input('subtypes'); // array or comma-separated ids

        // ── Helper to apply a filter to a query clone ─────────────────────────
        $applyStatus = function ($q) use ($status, $propHas) {
            if (! $status) {
                return $q;
            }

            return $propHas($q, fn ($sub) => $sub->where('status', $status));
        };

        $applyVisibility = function ($q) use ($visibility) {
            if (! $visibility) {
                return $q;
            }

            return $q->where('visibility', $visibility);
        };

        $applyCategory = function ($q) use ($category) {
            if (! $category) {
                return $q;
            }

            return $q->whereHas('category', fn ($sub) => $sub->where('name', \App\Models\Category::currentName((string) $category)));
        };

        $applyFeatured = function ($q) use ($featured) {
            if ($featured === null || $featured === '' || strtolower((string) $featured) === 'all') {
                return $q;
            }
            $normalized = strtolower((string) $featured);
            $bool = null;
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                $bool = true;
            } elseif (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                $bool = false;
            } else {
                $parsed = filter_var($featured, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($parsed !== null) {
                    $bool = $parsed;
                }
            }
            if ($bool === true) {
                return $q->where('listings.is_featured', 1);
            }
            if ($bool === false) {
                return $q->where(function ($qq) {
                    $qq->where('listings.is_featured', 0)->orWhereNull('listings.is_featured');
                });
            }

            return $q;
        };

        // ATS status filter maps 'approved' -> 'approve' in DB
        $applyAtsStatus = function ($q) use ($atsStatus, $propHas) {
            if (! $atsStatus || strtolower((string) $atsStatus) === 'all') {
                return $q;
            }
            // "not_approved" = pending + expired + rejected (the cards' "Not Approved" total).
            if (strtolower((string) $atsStatus) === 'not_approved') {
                return $propHas($q, fn ($sub) => $sub->whereIn('ats_status', ['pending', 'expired', 'rejected']));
            }
            // Two views that cut across the status buckets: a valid ATS about to run out, and no file at all.
            if (strtolower((string) $atsStatus) === 'expiring') {
                return $propHas($q, fn ($sub) => $sub->atsExpiringWithin());
            }
            if (strtolower((string) $atsStatus) === 'none') {
                return $propHas($q, fn ($sub) => $sub->withoutAtsFile());
            }
            $dbVal = strtolower((string) $atsStatus) === 'approved' ? 'approve' : strtolower((string) $atsStatus);

            return $propHas($q, fn ($sub) => $sub->where('ats_status', $dbVal));
        };

        // Subtype filter via ids (comma-separated or array)
        $applySubtypes = function ($q) use ($subtypes) {
            if (! $subtypes) {
                return $q;
            }
            $ids = is_array($subtypes) ? $subtypes : explode(',', (string) $subtypes);
            $ids = array_filter(array_map('intval', $ids));
            if (empty($ids)) {
                return $q;
            }

            return $q->whereHas('property.propertyAttribute.subtype', fn ($sub) => $sub->whereIn('id', $ids));
        };

        $verificationStatus = $request->input('verification_status');
        $applyVerification = function ($q) use ($verificationStatus) {
            if (! $verificationStatus) {
                return $q;
            }
            if ($verificationStatus === 'unverified') {
                return $q->whereNull('verification_status');
            }

            return $q->where('verification_status', $verificationStatus);
        };

        // ── Status counts: respect visibility + category filters, NOT status ──
        $statusBase = $applySubtypes($applyAtsStatus($applyFeatured($applyCategory($applyVisibility(clone $query)))));
        $statusCounts = [
            'active' => $propHas(clone $statusBase, fn ($q) => $q->where('status', 'active'))->count(),
            'rented' => $propHas(clone $statusBase, fn ($q) => $q->where('status', 'rented'))->count(),
            'sold' => $propHas(clone $statusBase, fn ($q) => $q->where('status', 'sold'))->count(),
            'leased' => $propHas(clone $statusBase, fn ($q) => $q->where('status', 'leased'))->count(),
        ];

        // ── Visibility counts: respect status + category filters, NOT visibility ──
        $visibilityBase = $applySubtypes($applyAtsStatus($applyFeatured($applyCategory($applyStatus(clone $query)))));
        $visibilityCounts = (clone $visibilityBase)
            ->selectRaw('visibility, COUNT(*) as count')
            ->groupBy('visibility')
            ->pluck('count', 'visibility')
            ->toArray();
        // Featured count: respects status/category/ats/subtypes filters, not featured/visibility
        $visibilityCounts['featured'] = $applySubtypes($applyAtsStatus($applyCategory($applyStatus(clone $query))))
            ->where('listings.is_featured', 1)->count();

        // ── Category counts: respect status + visibility filters, NOT category ──
        $categoryBase = $applySubtypes($applyAtsStatus($applyFeatured($applyStatus($applyVisibility(clone $query)))));
        $categoryCountsRaw = (clone $categoryBase)
            ->selectRaw('categories.name as category_name, COUNT(*) as count')
            ->join('categories', 'categories.id', '=', 'listings.category_id')
            ->groupBy('categories.id', 'categories.name')
            ->pluck('count', 'category_name')
            ->toArray();
        // Always include all categories (even those with 0 for this agent/filter)
        $allCategoryNames = Category::orderBy('name')->pluck('name');
        $categoryCounts = [];
        foreach ($allCategoryNames as $catName) {
            $categoryCounts[$catName] = $categoryCountsRaw[$catName] ?? 0;
        }

        // ── ATS counts: respect status + visibility + category + subtypes filters, NOT ats_status ──
        $atsBase = $applySubtypes($applyFeatured($applyCategory($applyVisibility($applyStatus(clone $query)))));
        $atsCounts = [
            'pending' => $propHas(clone $atsBase, fn ($q) => $q->where('ats_status', 'pending'))->count(),
            'approved' => $propHas(clone $atsBase, fn ($q) => $q->where('ats_status', 'approve'))->count(),
            'expired' => $propHas(clone $atsBase, fn ($q) => $q->where('ats_status', 'expired'))->count(),
            'rejected' => $propHas(clone $atsBase, fn ($q) => $q->where('ats_status', 'rejected'))->count(),
            // Across the buckets above (they overlap "approved"): a valid ATS running out soon, and no file on record.
            'expiring' => Property::hasAtsFilesColumn() ? $propHas(clone $atsBase, fn ($q) => $q->atsExpiringWithin())->count() : 0,
            'none' => Property::hasAtsFilesColumn() ? $propHas(clone $atsBase, fn ($q) => $q->withoutAtsFile())->count() : 0,
        ];

        // ── Verification counts: respect all other filters, NOT verification ──
        $verificationBase = $applySubtypes($applyAtsStatus($applyFeatured($applyCategory($applyVisibility($applyStatus(clone $query))))));
        $verificationCounts = [
            'unverified' => (clone $verificationBase)->whereNull('verification_status')->count(),
            'verified' => (clone $verificationBase)->where('verification_status', 'verified')->count(),
            'fully_verified' => (clone $verificationBase)->where('verification_status', 'fully_verified')->count(),
            'flagged' => (clone $verificationBase)->where('verification_status', 'flagged')->count(),
            'pending_review' => (clone $verificationBase)->where('verification_status', 'pending_review')->count(),
        ];

        // ── Apply ALL filters for pagination ─────────────────────────────────
        $query = $applyStatus($query);
        $query = $applyVisibility($query);
        $query = $applyCategory($query);
        $query = $applyFeatured($query);
        $query = $applyAtsStatus($query);
        $query = $applySubtypes($query);
        $query = $applyVerification($query);

        // Price range + minimum beds/baths (used by the chat "Share a listing"
        // picker's More-filters). Applied to the paginated result set only.
        $priceMin = $request->input('price_min');
        $priceMax = $request->input('price_max');
        $minBeds = $request->input('beds');
        $minBaths = $request->input('baths');
        if (is_numeric($priceMin)) {
            $query->where('listings.price', '>=', (float) $priceMin);
        }
        if (is_numeric($priceMax)) {
            $query->where('listings.price', '<=', (float) $priceMax);
        }
        if (is_numeric($minBeds) && (int) $minBeds > 0) {
            $query->whereHas('property.propertyAttribute', fn ($q) => $q->where('bedroom_count', '>=', (int) $minBeds));
        }
        if (is_numeric($minBaths) && (int) $minBaths > 0) {
            $query->whereHas('property.propertyAttribute', fn ($q) => $q->where('bathroom_count', '>=', (int) $minBaths));
        }

        $perPage = min((int) $request->input('per_page', 12), 500);

        // Removed view sorts by audited_at newest→oldest. Otherwise the user
        // picks the sort (default "inquiries" surfaces what needs attention
        // first: most inquiries → most views → newest created).
        // (inquiries_count is provided by the withCount below.)
        // The Boost Listings and Promotion Wishlist pages: each listing says whether it is on its agent's wishlist,
        // and the list can be narrowed to those or led by them (applyPromotion). Nothing changes without `promotion`.
        $this->applyPromotion($query, $request);

        $sort = (string) $request->query('sort', 'inquiries');
        if ($removed) {
            // Removed view: listings that still have photos first, then newest-audited.
            $query
                ->orderByRaw('COALESCE(JSON_LENGTH(listings.featured_photo), 0) > 0 DESC')
                ->orderByDesc('listings.audited_at');
        } elseif ($sort === 'views') {
            $query
                ->orderByDesc('listings.clicks')
                ->orderByDesc('listings.created_at');
        } elseif ($sort === 'created') {
            $query->orderByDesc('listings.created_at');
        } else {
            $query
                ->orderByDesc('inquiries_count')
                ->orderByDesc('listings.clicks')
                ->orderByDesc('listings.created_at');
        }

        $listings = $query
            ->with([
                'property' => function ($q) use ($trashed) {
                    if ($trashed) {
                        $q->withTrashed();
                    }
                    $q->with([
                        'propertyAttribute' => function ($qa) use ($trashed) {
                            if ($trashed) {
                                $qa->withTrashed();
                            }
                            $qa->with('subtype');
                        },
                    ]);
                },
                'category',
                'agent' => function ($q) {
                    $q->withCount('listings');
                },
            ])
            ->withCount(['inquiryChats as inquiries_count' => function ($q) use ($user) {
                // Match the Inbox: don't count inquiries this viewer has
                // archived / trashed / purged (per-participant state on
                // conversation_users — see ChatController@index).
                $q->whereDoesntHave('activeConversation.users', function ($u) use ($user) {
                    $u->where('users.id', $user->id)
                        ->where(function ($w) {
                            $w->whereNotNull('conversation_users.archived_at')
                                ->orWhereNotNull('conversation_users.removed_at')
                                ->orWhereNotNull('conversation_users.purged_at');
                        });
                });
            }])
            ->paginate($perPage);

        return (new ListingResourceCollection($listings))->additional([
            'counts' => [
                'status' => $statusCounts,
                'visibility' => $visibilityCounts,
                'ats' => $atsCounts,
                'verification' => $verificationCounts,
            ],
        ]);
    }

    public function allListings(Request $request)
    {
        $user = $request->user();

        [$isAdmin, $ledAgentIds, $secretaryRegions] = $this->resolveListingScope($request);
        [$query, $trashed, $propHas] = $this->scopedListingQuery($request, $isAdmin, $ledAgentIds, $secretaryRegions);
        $removed = filter_var($request->input('removed'), FILTER_VALIDATE_BOOLEAN);

        // Optional created-at date range (used by the audit queue). Applied to
        // the shared base query so BOTH the count summary and the paginated
        // results respect it. Callers that omit the range (e.g. All Listings)
        // are unaffected.
        if ($dateFrom = $request->input('date_from')) {
            $query->where('listings.created_at', '>=', $dateFrom.' 00:00:00');
        }
        if ($dateTo = $request->input('date_to')) {
            $query->where('listings.created_at', '<=', $dateTo.' 23:59:59');
        }
        // Map view drives the synced card list off the SAME endpoint, but its
        // stat cards come from a separate request — so the ~15 count clones +
        // SUM(clicks) below are pure waste on every map pan. skip_counts=1 lets
        // the map skip them and only run the paginated card query.
        $skipCounts = filter_var($request->input('skip_counts'), FILTER_VALIDATE_BOOLEAN);

        // Single source of every filter (also used by mapMarkers). The counts
        // below compose subsets of these closures; the paginated result applies
        // all of them.
        $c = $this->listingFilterClosures($request, $propHas);
        $applyStatus = $c['status'];
        $applyVisibility = $c['visibility'];
        $applyCategory = $c['category'];
        $applyFeatured = $c['featured'];
        $applySubtypes = $c['subtypes'];
        $applyVerification = $c['verification'];
        $applyAtsStatus = $c['ats'];

        // The Listings Heatmap's "View these listings" link (no-op without its
        // params). On the base query, like date_from/date_to above, so the stat
        // cards count the same listings the list shows.
        $query = $c['heatmap_area']($query);

        $statusCounts = $visibilityCounts = $categoryCounts = $atsCounts = $verificationCounts = [];
        $totalViews = 0;

        if (! $skipCounts) {
            // ── Status counts: respect visibility + category filters, NOT status ──
            $statusBase = $applySubtypes($applyFeatured($applyCategory($applyVisibility(clone $query))));
            $statusCounts = [
                'active' => $propHas(clone $statusBase, fn ($q) => $q->where('status', 'active'))->count(),
                'rented' => $propHas(clone $statusBase, fn ($q) => $q->where('status', 'rented'))->count(),
                'sold' => $propHas(clone $statusBase, fn ($q) => $q->where('status', 'sold'))->count(),
                'leased' => $propHas(clone $statusBase, fn ($q) => $q->where('status', 'leased'))->count(),
            ];

            // ── Visibility counts: respect status + category filters, NOT visibility ──
            $visibilityBase = $applySubtypes($applyFeatured($applyCategory($applyStatus(clone $query))));
            $visibilityCounts = (clone $visibilityBase)
                ->selectRaw('visibility, COUNT(*) as count')
                ->groupBy('visibility')
                ->pluck('count', 'visibility')
                ->toArray();
            // Featured count: respects status/category/subtypes filters, not featured/visibility
            $visibilityCounts['featured'] = $applySubtypes($applyCategory($applyStatus(clone $query)))
                ->where('listings.is_featured', 1)->count();

            // ── Category counts: respect status + visibility filters, NOT category ──
            $categoryBase = $applySubtypes($applyFeatured($applyStatus($applyVisibility(clone $query))));
            $categoryCounts = (clone $categoryBase)
                ->selectRaw('categories.name as category_name, COUNT(*) as count')
                ->join('categories', 'categories.id', '=', 'listings.category_id')
                ->groupBy('categories.id', 'categories.name')
                ->pluck('count', 'category_name')
                ->toArray();

            // ── ATS counts: respect status + visibility + category filters, NOT ats_status ──
            $atsBase = $applySubtypes($applyFeatured($applyCategory($applyVisibility($applyStatus(clone $query)))));
            $atsCounts = [
                'pending' => $propHas(clone $atsBase, fn ($q) => $q->where('ats_status', 'pending'))->count(),
                'approved' => $propHas(clone $atsBase, fn ($q) => $q->where('ats_status', 'approve'))->count(),
                'expired' => $propHas(clone $atsBase, fn ($q) => $q->where('ats_status', 'expired'))->count(),
                'rejected' => $propHas(clone $atsBase, fn ($q) => $q->where('ats_status', 'rejected'))->count(),
                // Across the buckets above (they overlap "approved"): a valid ATS running out soon, and no file on record.
                'expiring' => Property::hasAtsFilesColumn() ? $propHas(clone $atsBase, fn ($q) => $q->atsExpiringWithin())->count() : 0,
                'none' => Property::hasAtsFilesColumn() ? $propHas(clone $atsBase, fn ($q) => $q->withoutAtsFile())->count() : 0,
            ];

            // ── Verification counts (independent of verification_status filter) ──
            $verificationBase = $applySubtypes($applyFeatured($applyCategory($applyVisibility($applyStatus(clone $query)))));
            $verificationCounts = [
                'unverified' => (clone $verificationBase)->whereNull('verification_status')->count(),
                'verified' => (clone $verificationBase)->where('verification_status', 'verified')->count(),
                'fully_verified' => (clone $verificationBase)->where('verification_status', 'fully_verified')->count(),
                'flagged' => (clone $verificationBase)->where('verification_status', 'flagged')->count(),
                'pending_review' => (clone $verificationBase)->where('verification_status', 'pending_review')->count(),
            ];
        }

        // ── Apply ALL filters for pagination ─────────────────────────────────
        $query = $applyStatus($query);
        $query = $applyVisibility($query);
        $query = $applyCategory($query);
        $query = $applyFeatured($query);
        $query = $applySubtypes($query);
        $query = $applyVerification($query);
        $query = $c['date']($query);
        $query = $applyAtsStatus($query);
        // Price / beds / baths / area / furnishings (no-op when absent). Not
        // added to the stat-card count bases above — like date/geo, the counts
        // stay independent of these filters; only the list + map narrow.
        $query = $c['price']($query);
        $query = $c['beds']($query);
        $query = $c['baths']($query);
        $query = $c['area']($query);
        $query = $c['furnishings']($query);
        // `years=1` (All Listings' "Listed" menu): how many listings each year holds
        // under every filter above, but not the year itself, so the menu keeps
        // offering the other years while one is picked.
        $yearCounts = (! $skipCounts && filter_var($request->input('years'), FILTER_VALIDATE_BOOLEAN))
            ? $this->listedYearCounts(clone $query)
            : null;
        $query = $c['listed_year']($query);
        // Map view: filter to the current viewport bounds or a drawn polygon
        // boundary (no-op when those params are absent — list view unchanged).
        $this->applyGeoFilters($query, $request, $trashed);

        if (! $skipCounts) {
            $totalViews = (int) (clone $query)->sum('clicks');
        }

        // Removed view sorts by audited_at newest→oldest. Otherwise the user
        // picks the sort; default "inquiries" matches My Listings (most
        // inquiries → most views → newest created). inquiries_count comes from
        // the withCount below.
        // The Boost Listings and Promotion Wishlist pages: each listing says whether it is on its agent's wishlist,
        // and the list can be narrowed to those or led by them (applyPromotion). Nothing changes without `promotion`.
        $this->applyPromotion($query, $request);

        $sort = (string) $request->query('sort', 'inquiries');
        if ($removed) {
            // Removed view: listings that still have photos first, then newest-audited.
            $query
                ->orderByRaw('COALESCE(JSON_LENGTH(listings.featured_photo), 0) > 0 DESC')
                ->orderByDesc('listings.audited_at');
        } elseif ($sort === 'views') {
            $query
                ->orderByDesc('listings.clicks')
                ->orderByDesc('listings.created_at');
        } elseif ($sort === 'created') {
            $query->orderByDesc('listings.created_at');
        } elseif ($sort === 'oldest') {
            $query->orderBy('listings.created_at')->orderBy('listings.id');
        } elseif ($sort === 'price_asc') {
            $query->orderBy('listings.price', 'asc')->orderByDesc('listings.created_at');
        } elseif ($sort === 'price_desc') {
            $query->orderByDesc('listings.price')->orderByDesc('listings.created_at');
        } else {
            $query
                ->orderByDesc('inquiries_count')
                ->orderByDesc('listings.clicks')
                ->orderByDesc('listings.created_at');
        }

        $listings = $query
            ->with([
                'property' => function ($q) use ($trashed) {
                    if ($trashed) {
                        $q->withTrashed();
                    }
                    $q->with([
                        'propertyAttribute' => function ($qa) use ($trashed) {
                            if ($trashed) {
                                $qa->withTrashed();
                            }
                            $qa->with('subtype');
                        },
                    ]);
                },
                'category',
                'agent' => function ($q) {
                    $q->withCount('listings');
                },
            ])
            ->withCount(['inquiryChats as inquiries_count' => function ($q) use ($user) {
                // Match the Inbox: exclude inquiries this viewer archived /
                // trashed / purged (per-participant conversation_users state).
                $q->whereDoesntHave('activeConversation.users', function ($u) use ($user) {
                    $u->where('users.id', $user->id)
                        ->where(function ($w) {
                            $w->whereNotNull('conversation_users.archived_at')
                                ->orWhereNotNull('conversation_users.removed_at')
                                ->orWhereNotNull('conversation_users.purged_at');
                        });
                });
            }])
            ->paginate($request->query('per_page', 12));

        return (new ListingResourceCollection($listings))->additional([
            'counts' => $skipCounts ? null : [
                'status' => $statusCounts,
                'visibility' => $visibilityCounts,
                'ats' => $atsCounts,
                'views' => $totalViews,
                'verification' => $verificationCounts,
            ] + ($yearCounts !== null ? ['years' => $yearCounts] : []),
        ]);
    }

    /** `listed_year` as a year, or null when absent or not a plausible year. */
    private static function listedYear(Request $request): ?int
    {
        $year = filter_var($request->input('listed_year'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1970, 'max_range' => 2999],
        ]);

        return $year === false ? null : $year;
    }

    /**
     * Listings per year of created_at, oldest year first: [['year' => 2019, 'count' => 4], ...].
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Listing>  $query
     * @return list<array{year: int, count: int}>
     */
    private function listedYearCounts($query): array
    {
        $year = $query->getConnection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', listings.created_at) AS INTEGER)"
            : 'YEAR(listings.created_at)';

        return $query
            ->whereNotNull('listings.created_at')
            ->selectRaw("{$year} as listed_year, COUNT(*) as listings")
            ->groupByRaw($year)
            ->orderByRaw($year)
            ->toBase()
            ->get()
            ->map(fn ($r) => ['year' => (int) $r->listed_year, 'count' => (int) $r->listings])
            ->values()
            ->all();
    }

    /**
     * `promotion=all` adds `promotion_wished` to every listing (whether it is on its agent's Promotion Wishlist);
     * `promotion=wishlist` also keeps only those that are. With `sort=wishlist` the wished ones come first, then the
     * usual order. Asked for by the Boost Listings page (admins) and the Promotion Wishlist page (agents) only, so
     * every other caller's query is what it always was.
     *
     * `agent_ids=7,3,12` (with `promotion`) keeps the listings of those agents only: the Boost Listings page's Top
     * Listing Creators view, which gets the ranking from /listings/insights/top-creators and asks for their
     * listings. With `sort=creators` they come in the order the ids were given (the ranking), an agent's wished
     * listings first. It only ever narrows what the caller could already see.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Listing>  $query
     */
    private function applyPromotion($query, Request $request): void
    {
        $promotion = (string) $request->query('promotion', '');
        if ($promotion === '') {
            return;
        }

        $query->withExists(['promotionWish as promotion_wished']);
        if ($promotion === 'wishlist') {
            $query->whereHas('promotionWish');
        }

        $agentIds = collect(explode(',', (string) $request->query('agent_ids', '')))
            ->map(fn ($id) => (int) trim($id))->filter(fn ($id) => $id > 0)->unique()->take(50)->values();
        if ($request->filled('agent_ids')) {
            // Asked for and empty of anything usable: nobody's listings, not everybody's.
            $query->whereIn('listings.agent_id', $agentIds->all() ?: [0]);
        }

        $sort = $request->query('sort');
        if ($sort === 'creators' && $agentIds->isNotEmpty()) {
            // The order the ids came in. A CASE, which every database has (MySQL's FIELD() is its own).
            $query->orderByRaw(
                'CASE listings.agent_id '.$agentIds->map(fn () => 'WHEN ? THEN ?')->implode(' ').' ELSE ? END',
                [...$agentIds->flatMap(fn ($id, $rank) => [$id, $rank])->all(), $agentIds->count()],
            );
        }
        if ($sort === 'wishlist' || $sort === 'creators') {
            $query->orderByDesc('promotion_wished');
        }
    }

    /**
     * Lightweight listing markers for the admin map view. Reuses the
     * exact same scope + filters + viewport/polygon as allListings, requires
     * geo coordinates, caps the result (~500), and returns minimal DTOs plus a
     * total + capped flag for the "showing X of Y — zoom in" hint.
     */
    public function mapMarkers(Request $request)
    {
        [$isAdmin, $ledAgentIds, $secretaryRegions] = $this->resolveListingScope($request);
        [$query, $trashed, $propHas] = $this->scopedListingQuery($request, $isAdmin, $ledAgentIds, $secretaryRegions);

        $c = $this->listingFilterClosures($request, $propHas);
        foreach (['status', 'visibility', 'category', 'featured', 'subtypes', 'verification', 'ats', 'date', 'listed_year', 'price', 'beds', 'baths', 'area', 'furnishings', 'heatmap_area'] as $k) {
            $query = $c[$k]($query);
        }
        $this->applyGeoFilters($query, $request, $trashed);

        // Markers always require usable coordinates.
        $query->whereHas('property', function ($sub) use ($trashed) {
            if ($trashed) {
                $sub->withTrashed();
            }
            $sub->whereNotNull('properties.geo_coordinates')
                ->where('properties.geo_coordinates', '!=', '');
        });

        $CAP = 500;
        $total = (clone $query)->count();

        $rows = $query
            ->with([
                'property' => function ($q) use ($trashed) {
                    if ($trashed) {
                        $q->withTrashed();
                    }
                    $q->with(['propertyAttribute' => function ($qa) use ($trashed) {
                        if ($trashed) {
                            $qa->withTrashed();
                        }
                    }]);
                },
                'category',
            ])
            // Cap ordering: featured first, then newest — keeps the most relevant
            // 500 pins when a wide viewport exceeds the cap.
            ->orderByDesc('listings.is_featured')
            ->orderByDesc('listings.created_at')
            ->limit($CAP)
            ->get();

        $cutoff = now()->subDays(14);
        $markers = $rows->map(function ($l) use ($cutoff) {
            $geo = $l->property?->geo_coordinates;
            $lat = is_array($geo) ? ($geo['lat'] ?? null) : null;
            $lng = is_array($geo) ? ($geo['lng'] ?? null) : null;
            if (! is_numeric($lat) || ! is_numeric($lng)) {
                return null;
            }
            $attr = $l->property?->propertyAttribute;

            // featured_photo may be a JSON string, an array of urls, or an array
            // of {url|path} objects — normalise to the first usable url.
            $fp = $l->featured_photo;
            if (is_string($fp)) {
                $fp = json_decode($fp, true);
            }
            $thumbnail = null;
            if (is_array($fp) && ! empty($fp)) {
                $first = $fp[0] ?? null;
                $thumbnail = is_array($first) ? ($first['url'] ?? $first['path'] ?? null) : (is_string($first) ? $first : null);
            }

            return [
                'id' => $l->id,
                'slug' => $l->slug,
                'lat' => (float) $lat,
                'lng' => (float) $lng,
                'price' => $l->price !== null ? (float) $l->price : null,
                'thumbnail' => $thumbnail,
                'category' => $l->category->name ?? null,
                'status' => $l->property?->status,
                'beds' => $attr?->bedroom_count,
                'baths' => $attr?->bathroom_count,
                'floor_area' => $attr?->floor_area,
                'is_new' => $l->created_at?->gte($cutoff) ?? false,
            ];
        })->filter()->values();

        return response()->json([
            'data' => $markers,
            'total' => $total,
            'capped' => $total > $CAP,
        ]);
    }

    /**
     * Resolve who can see what: admin sees all; a secretary sees listings whose
     * agent is in their office region; a team leader sees only their team's
     * listings; anyone else is rejected. Returns
     * [bool $isAdmin, int[] $ledAgentIds, ?string[] $secretaryRegions] — the last
     * is null for everyone but a secretary, whose regions are never empty here.
     */
    private function resolveListingScope(Request $request): array
    {
        $user = $request->user();
        // Scoping, so the admin "Change Role" preview applies (RolePreview can
        // only narrow). authorizeListingAudit() below is authorization and
        // deliberately keeps reading the real role.
        $scopeRole = RolePreview::scopeRole($request);

        if ($scopeRole === 'admin') {
            return [true, [], null];
        }

        // A team secretary (an outside person a team leader added): their team's listings, READ ONLY. Same shape as the
        // team leader's scope below. Never verify or audit (authorizeListingAudit and auditFeed refuse them).
        if ($scopeRole === 'secretary' && $user->isTeamSecretary()) {
            $team = $user->teamSecretaryScope();
            if ($team === null || $team->agentIds === []) {
                abort(403);
            }

            return [false, $team->agentIds, null];
        }

        // Secretary (FH role 5): region-scoped, read + verify only. A secretary
        // with no region assigned sees nothing (fail-closed).
        if ($scopeRole === 'secretary') {
            // An admin previewing the secretary view is scoped to the region on
            // their own agent profile, exactly as a secretary would be.
            $regions = $user->isSecretary()
                ? $user->secretaryRegions()
                : array_values(array_filter([$user->agent?->region]));
            if ($regions === []) {
                abort(403);
            }

            return [false, [], $regions];
        }

        $ledAgentIds = app(TeamLeadershipService::class)->getLedAgentIds($user->id);
        if (empty($ledAgentIds)) {
            abort(403);
        }

        return [false, $ledAgentIds, null];
    }

    /**
     * Per-listing access for the audit/verify surfaces (updateVerification +
     * activity): admin → any; secretary → listings whose agent is in their regions;
     * team leader → listings owned by their led agents; everyone else → 403.
     */
    private function authorizeListingAudit($user, Listing $listing): void
    {
        if ($user->role->name === 'admin') {
            return;
        }

        // A team secretary reads their team's listings and verifies nothing.
        abort_if($user->isTeamSecretary(), 403);

        if ($user->isSecretary()) {
            if (! $user->coversRegion(optional($listing->loadMissing('agent')->agent)->region)) {
                abort(403);
            }

            return;
        }

        $ledAgentIds = app(TeamLeadershipService::class)->getLedAgentIds($user->id);
        if (empty($ledAgentIds) || ! in_array((int) $listing->agent_id, $ledAgentIds, true)) {
            abort(403);
        }
    }

    /**
     * Base scoped query shared by allListings + mapMarkers: agent scope, the
     * optional single-agent filter, trashed/removed handling, search, and the
     * $propHas helper (opts trashed property rows back in). Returns
     * [Builder $query, bool $trashed, callable $propHas].
     */
    private function scopedListingQuery(Request $request, bool $isAdmin, array $ledAgentIds, ?array $secretaryRegions = null): array
    {
        $query = Listing::query();
        if ($secretaryRegions !== null) {
            // Region scope keyed on the indexed agents.region — an EXISTS on the
            // agent PK + region index, NOT a giant whereIn of agent ids.
            $query->whereHas('agent', fn ($q) => $q->whereIn('region', $secretaryRegions));
        } elseif (! $isAdmin) {
            $query->whereIn('agent_id', $ledAgentIds);
        }

        // Optional single-agent filter (Agents directory "View Listings").
        if ($request->filled('agent_id')) {
            $aid = (int) $request->input('agent_id');
            if ($secretaryRegions !== null) {
                if (! Agent::whereKey($aid)->whereIn('region', $secretaryRegions)->exists()) {
                    abort(403);
                }
            } elseif (! $isAdmin && ! in_array($aid, $ledAgentIds, true)) {
                abort(403);
            }
            $query->where('agent_id', $aid);
        }

        // Soft-deleted / removed views (see allListings doc for the distinction).
        $removed = filter_var($request->input('removed'), FILTER_VALIDATE_BOOLEAN);
        $trashed = filter_var($request->input('trashed'), FILTER_VALIDATE_BOOLEAN) || $removed;
        if ($trashed) {
            $query->onlyTrashed();
        }
        if ($removed) {
            $query->whereNotNull('listings.photos_migration_note');
        } elseif ($trashed) {
            $query->whereNull('listings.photos_migration_note');
        }

        $propHas = function ($q, callable $cb) use ($trashed) {
            return $q->whereHas('property', function ($sub) use ($cb, $trashed) {
                if ($trashed) {
                    $sub->withTrashed();
                }
                $cb($sub);
            });
        };

        $this->applyListingSearch($query, $request, $trashed);

        return [$query, $trashed, $propHas];
    }

    /**
     * The listings search box (My Listings, All Listings, Audit). `search_by=agent` matches the agent's
     * name — first + last, with or without the middle name, every word in any order, deleted agent
     * accounts included; `search_by=any` (the Boost Listings page's one box) matches either the listing or its
     * agent; anything else matches the listing name, code or address.
     */
    private function applyListingSearch($query, Request $request, bool $trashed): void
    {
        $search = trim((string) $request->input('search', ''));
        if ($search === '') {
            return;
        }

        $words = preg_split('/\s+/', $search) ?: [];
        $agentNamed = function ($a) use ($words) {
            $a->withTrashed();
            foreach ($words as $w) {
                $a->whereRaw("CONCAT_WS(' ', agents.first_name, agents.middle_name, agents.last_name) LIKE ?", ["%{$w}%"]);
            }
        };

        if ($request->input('search_by') === 'agent') {
            $query->whereHas('agent', $agentNamed);

            return;
        }

        $any = $request->input('search_by') === 'any';
        $query->where(function ($q) use ($search, $trashed, $any, $agentNamed) {
            $q->where('listings.name', 'like', "%{$search}%")
                ->orWhere('listings.code', 'like', "%{$search}%")
                ->orWhereHas('property', function ($sub) use ($search, $trashed) {
                    if ($trashed) {
                        $sub->withTrashed();
                    }
                    $sub->where('address', 'like', "%{$search}%");
                });
            if ($any) {
                $q->orWhereHas('agent', $agentNamed);
            }
        });
    }

    /**
     * The single source of every status/visibility/category/featured/subtype/
     * verification/ats/date filter, as composable closures. allListings composes
     * subsets for its counts and the full set for the paginated result;
     * mapMarkers applies the full set. (date is NOT applied to the count clones,
     * matching the original behavior.) heatmap_area is the exception the other
     * way: allListings applies it to the base query, so the counts follow it.
     */
    private function listingFilterClosures(Request $request, callable $propHas): array
    {
        $status = $request->input('status');
        $visibility = $request->input('visibility');
        $category = $request->input('category');
        $featured = $request->input('featured');
        $subtypes = $request->input('subtypes');
        $verificationStatus = $request->input('verification_status');
        $atsStatus = $request->input('ats_status');
        $heatmapArea = $this->heatmapAreaFilter($request);

        return [
            // The Listings Heatmap's "View these listings" link (no-op without its params).
            'heatmap_area' => $heatmapArea,
            'status' => function ($q) use ($status, $propHas) {
                if (! $status) {
                    return $q;
                }

                return $propHas($q, fn ($sub) => $sub->where('status', $status));
            },
            'visibility' => function ($q) use ($visibility) {
                if (! $visibility) {
                    return $q;
                }

                return $q->where('visibility', $visibility);
            },
            'category' => function ($q) use ($category) {
                if (! $category) {
                    return $q;
                }

                return $q->whereHas('category', fn ($sub) => $sub->where('name', \App\Models\Category::currentName((string) $category)));
            },
            'featured' => function ($q) use ($featured) {
                if ($featured === null || $featured === '' || strtolower((string) $featured) === 'all') {
                    return $q;
                }
                $normalized = strtolower((string) $featured);
                $bool = null;
                if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                    $bool = true;
                } elseif (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
                    $bool = false;
                } else {
                    $parsed = filter_var($featured, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if ($parsed !== null) {
                        $bool = $parsed;
                    }
                }
                if ($bool === true) {
                    return $q->where('listings.is_featured', 1);
                }
                if ($bool === false) {
                    return $q->where(function ($qq) {
                        $qq->where('listings.is_featured', 0)->orWhereNull('listings.is_featured');
                    });
                }

                return $q;
            },
            'subtypes' => function ($q) use ($subtypes) {
                if (! $subtypes) {
                    return $q;
                }
                $ids = is_array($subtypes) ? $subtypes : explode(',', (string) $subtypes);
                $ids = array_filter(array_map('intval', $ids));
                if (empty($ids)) {
                    return $q;
                }

                return $q->whereHas('property.propertyAttribute.subtype', fn ($sub) => $sub->whereIn('id', $ids));
            },
            'verification' => function ($q) use ($verificationStatus) {
                if (! $verificationStatus) {
                    return $q;
                }
                if ($verificationStatus === 'unverified') {
                    return $q->whereNull('verification_status');
                }

                return $q->where('verification_status', $verificationStatus);
            },
            'ats' => function ($q) use ($atsStatus, $propHas) {
                if (! $atsStatus || $atsStatus === 'all') {
                    return $q;
                }
                // "not_approved" = pending + expired + rejected (the cards' "Not Approved" total).
                if ($atsStatus === 'not_approved') {
                    return $propHas($q, fn ($sub) => $sub->whereIn('ats_status', ['pending', 'expired', 'rejected']));
                }
                // Two views that cut across the status buckets: a valid ATS about to run out, and no file at all.
                if ($atsStatus === 'expiring') {
                    return $propHas($q, fn ($sub) => $sub->atsExpiringWithin());
                }
                if ($atsStatus === 'none') {
                    return $propHas($q, fn ($sub) => $sub->withoutAtsFile());
                }

                return $propHas($q, fn ($sub) => $sub->where('ats_status', $atsStatus === 'approved' ? 'approve' : $atsStatus));
            },
            'date' => function ($q) use ($request) {
                if ($dateTo = $request->input('date_to')) {
                    $q->where('listings.created_at', '<=', $dateTo.' 23:59:59');
                }
                if ($dateFrom = $request->input('date_from')) {
                    $q->where('listings.created_at', '>=', $dateFrom.' 00:00:00');
                }

                return $q;
            },
            // All Listings' "Listed" year (`listed_year=2024`). The year of the stored
            // created_at, the same date the card's "Listed on" prints (date_added), so a
            // year's count in the menu is exactly what picking it shows. A value that is
            // not a plausible year is ignored.
            'listed_year' => function ($q) use ($request) {
                $year = self::listedYear($request);
                if ($year === null) {
                    return $q;
                }

                return $q->where('listings.created_at', '>=', sprintf('%04d-01-01 00:00:00', $year))
                    ->where('listings.created_at', '<', sprintf('%04d-01-01 00:00:00', $year + 1));
            },
            // Price range — listings.price is on the listings table (no join).
            // Mirrors the public Listing::filter() price branch.
            'price' => function ($q) use ($request) {
                $min = $request->input('price_min');
                $max = $request->input('price_max');
                if (is_numeric($min)) {
                    $q->where('listings.price', '>=', $min);
                }
                if (is_numeric($max)) {
                    $q->where('listings.price', '<=', $max);
                }

                return $q;
            },
            // Beds / Baths — property_attributes columns. Plain whereHas (same
            // pattern as the subtypes closure). condition: plus → >=, minus → <=.
            'beds' => function ($q) use ($request) {
                if (! $request->filled('beds')) {
                    return $q;
                }
                $op = match ($request->input('beds_condition', 'equal')) {
                    'plus' => '>=',
                    'minus' => '<=',
                    default => '=',
                };

                return $q->whereHas('property.propertyAttribute', fn ($sub) => $sub->where('bedroom_count', $op, (int) $request->input('beds')));
            },
            'baths' => function ($q) use ($request) {
                if (! $request->filled('baths')) {
                    return $q;
                }
                $op = match ($request->input('baths_condition', 'equal')) {
                    'plus' => '>=',
                    'minus' => '<=',
                    default => '=',
                };

                return $q->whereHas('property.propertyAttribute', fn ($sub) => $sub->where('bathroom_count', $op, (int) $request->input('baths')));
            },
            // Area (sqm) — larger of lot/floor area, matching the public scope.
            'area' => function ($q) use ($request) {
                $hasMin = $request->filled('sqm_min');
                $hasMax = $request->filled('sqm_max');
                if (! $hasMin && ! $hasMax) {
                    return $q;
                }

                return $q->whereHas('property.propertyAttribute', function ($sub) use ($request, $hasMin, $hasMax) {
                    if ($hasMin) {
                        $sub->whereRaw('GREATEST(COALESCE(lot_area, 0), COALESCE(floor_area, 0)) >= ?', [$request->input('sqm_min')]);
                    }
                    if ($hasMax) {
                        $sub->whereRaw('GREATEST(COALESCE(lot_area, 0), COALESCE(floor_area, 0)) <= ?', [$request->input('sqm_max')]);
                    }
                });
            },
            // Furnishings — properties.furnishing_id (CSV or array of ids).
            'furnishings' => function ($q) use ($request) {
                $furnishings = $request->input('furnishings');
                if (! $furnishings) {
                    return $q;
                }
                $ids = is_array($furnishings) ? $furnishings : explode(',', (string) $furnishings);
                $ids = array_filter(array_map('intval', $ids));
                if (empty($ids)) {
                    return $q;
                }

                return $q->whereHas('property', fn ($sub) => $sub->whereIn('furnishing_id', $ids));
            },
        ];
    }

    /**
     * The Listings Heatmap's "View these listings" link, as one more filter.
     *
     * area_level + area_id (+ area_city_id for a barangay) narrow to exactly
     * the listings that area's number on the map counts: the heatmap's own
     * areaListingsQuery(), as a subquery, so the list can never drift from
     * the map's definition of the place. added_from / added_to (Manila
     * calendar days, both or neither, the heatmap's own range rules) narrow
     * to the listings added on those days, inside the area when one is given.
     *
     * No agent scope here: All Listings already has its own (a team leader's
     * list is their team's), and it applies on top. A no-op without the params.
     */
    private function heatmapAreaFilter(Request $request): \Closure
    {
        $validated = $request->validate([
            // All or none: a level and an id, and a barangay's city as well.
            'area_level' => 'nullable|required_with:area_id,area_city_id|in:province,city,barangay',
            'area_id' => 'nullable|required_with:area_level|integer|min:1',
            'area_city_id' => 'nullable|required_if:area_level,barangay|integer|min:1',
            // Not date_from / date_to: those are the audit queue's UTC-day filter.
            ...$this->heatmapRangeRules('added_from', 'added_to'),
        ]);

        $level = (string) ($validated['area_level'] ?? '');
        $heatmap = app(ListingHeatmapService::class);
        $range = $this->heatmapRange($heatmap, $validated, 'added_from', 'added_to');

        if ($level !== '') {
            // Built once, compiled into each query that applies it. The range
            // rides inside, exactly as a ranged heatmap applies it.
            $areaListingIds = $heatmap->areaListingsQuery(
                $level,
                (int) $validated['area_id'],
                $level === 'barangay' ? (int) $validated['area_city_id'] : null,
                null,
                $range,
                null
            )->select('listings.id');

            return fn ($q) => $q->whereIn('listings.id', $areaListingIds);
        }

        if ($range !== null) {
            return fn ($q) => $heatmap->whereAddedDuring($q, $range);
        }

        return fn ($q) => $q;
    }

    /**
     * Map-view geography: filter to a drawn polygon boundary (takes precedence)
     * or the current viewport bounding box. No-op when neither is present, so
     * the normal list view is unaffected. geo_coordinates is JSON {lat,lng}; the
     * lat/lng extraction mirrors InquiryInsightsService.
     *
     * PERF: JSON_EXTRACT bounds is a full scan of ~11k properties (fine for now).
     * Later: add generated stored geo_lat/geo_lng DECIMAL columns + a composite
     * index and swap the whereRaw expressions for indexed column comparisons.
     */
    private function applyGeoFilters($query, Request $request, bool $trashed): void
    {
        $latExpr = "CAST(JSON_UNQUOTE(JSON_EXTRACT(properties.geo_coordinates, '$.lat')) AS DECIMAL(12,8))";
        $lngExpr = "CAST(JSON_UNQUOTE(JSON_EXTRACT(properties.geo_coordinates, '$.lng')) AS DECIMAL(12,8))";

        // Clicked administrative boundary (city/municipality or barangay) — filter
        // by the boundary's STORED geometry (SRID 0). Highest precedence. An
        // MBRContains bbox prefilter (cheap, on the boundary's MBR) narrows rows
        // before the exact ST_Contains. The boundary subquery is constant (PK
        // lookup), so MySQL evaluates it once.
        $boundaryId = $request->input('boundary_id');
        if (is_numeric($boundaryId)) {
            $pt = "ST_GeomFromText(CONCAT('POINT(', ({$lngExpr}), ' ', ({$latExpr}), ')'), 0)";
            $query->whereHas('property', function ($sub) use ($trashed, $pt, $boundaryId) {
                if ($trashed) {
                    $sub->withTrashed();
                }
                $sub->whereNotNull('properties.geo_coordinates')
                    ->whereRaw("MBRContains((SELECT geom FROM boundaries WHERE id = ?), {$pt})", [(int) $boundaryId])
                    ->whereRaw("ST_Contains((SELECT geom FROM boundaries WHERE id = ?), {$pt})", [(int) $boundaryId]);
            });

            return;
        }

        // Drawn polygon boundary ("Draw" tool): bbox prefilter + ST_Contains.
        $polygonRaw = $request->input('polygon');
        if ($polygonRaw) {
            $vertices = is_array($polygonRaw) ? $polygonRaw : json_decode((string) $polygonRaw, true);
            $ring = []; // [lng, lat] pairs (WKT order is "lng lat")
            if (is_array($vertices)) {
                foreach ($vertices as $v) {
                    $lat = $v['lat'] ?? null;
                    $lng = $v['lng'] ?? null;
                    if (is_numeric($lat) && is_numeric($lng)) {
                        $ring[] = [(float) $lng, (float) $lat];
                    }
                }
            }
            if (count($ring) >= 3) {
                $lngs = array_column($ring, 0);
                $lats = array_column($ring, 1);
                $minLng = min($lngs);
                $maxLng = max($lngs);
                $minLat = min($lats);
                $maxLat = max($lats);
                if ($ring[0] !== end($ring)) {
                    $ring[] = $ring[0]; // close the ring for valid WKT
                }
                $wkt = 'POLYGON(('.implode(',', array_map(fn ($p) => "{$p[0]} {$p[1]}", $ring)).'))';

                $query->whereHas('property', function ($sub) use ($trashed, $latExpr, $lngExpr, $minLat, $maxLat, $minLng, $maxLng, $wkt) {
                    if ($trashed) {
                        $sub->withTrashed();
                    }
                    $sub->whereNotNull('properties.geo_coordinates')
                        ->whereRaw("({$latExpr}) BETWEEN ? AND ?", [$minLat, $maxLat])
                        ->whereRaw("({$lngExpr}) BETWEEN ? AND ?", [$minLng, $maxLng])
                        ->whereRaw(
                            "ST_Contains(ST_GeomFromText(?), ST_GeomFromText(CONCAT('POINT(', ({$lngExpr}), ' ', ({$latExpr}), ')')))",
                            [$wkt]
                        );
                });

                return;
            }
        }

        // Viewport bounding box.
        $minLat = $request->input('min_lat');
        $maxLat = $request->input('max_lat');
        $minLng = $request->input('min_lng');
        $maxLng = $request->input('max_lng');
        if (is_numeric($minLat) && is_numeric($maxLat) && is_numeric($minLng) && is_numeric($maxLng)) {
            $query->whereHas('property', function ($sub) use ($trashed, $latExpr, $lngExpr, $minLat, $maxLat, $minLng, $maxLng) {
                if ($trashed) {
                    $sub->withTrashed();
                }
                $sub->whereNotNull('properties.geo_coordinates')
                    ->whereRaw("({$latExpr}) BETWEEN ? AND ?", [(float) $minLat, (float) $maxLat])
                    ->whereRaw("({$lngExpr}) BETWEEN ? AND ?", [(float) $minLng, (float) $maxLng]);
            });
        }
    }

    public function createPropertyStatistics($start, $end, $typeId)
    {
        $baseQuery = Listing::whereHas('property.propertyAttribute', function ($q) use ($typeId) {
            $q->where('property_subtype_id', $typeId);
        })->whereBetween('created_at', [$start, $end]);

        $statistics['active'] = (clone $baseQuery)->active()->count();
        $statistics['total'] = (clone $baseQuery)->count();
        $statistics['views'] = (int) (clone $baseQuery)->sum('clicks');

        $statistics['inquiries'] = ListingInquiry::whereIn(
            'listing_id',
            (clone $baseQuery)->select('id')
        )->count();

        $statistics['rented'] = (clone $baseQuery)->rented()->count();
        $statistics['sold'] = (clone $baseQuery)->sold()->count();
        $statistics['leased'] = (clone $baseQuery)->leased()->count();

        return $statistics;
    }

    /**
     * Listings per property subtype for the admin dashboard's "Properties by
     * type" cards. Two grouped queries (listings, then inquiries) instead of
     * 7 counts per subtype — that loop was ~230 queries, each a round trip to
     * the database, and the slowest part of the dashboard.
     *
     * Same rules as createPropertyStatistics(): listings created in the range
     * whose property and attribute rows aren't soft-deleted, status read off
     * properties.status.
     */
    public function propertyStatistics($start, $end)
    {
        $totals = ['active' => 0, 'total' => 0, 'rented' => 0, 'sold' => 0, 'leased' => 0, 'inquiries' => 0, 'views' => 0];
        $subTypes = PropertySubtype::with('type:id,name')->get();
        if ($subTypes->isEmpty()) {
            return ['data' => [], 'totals' => $totals];
        }

        $scoped = fn () => DB::table('listings')
            ->join('properties', function ($j) {
                $j->on('properties.id', '=', 'listings.property_id')->whereNull('properties.deleted_at');
            })
            ->join('property_attributes', function ($j) {
                $j->on('property_attributes.id', '=', 'properties.property_attribute_id')->whereNull('property_attributes.deleted_at');
            })
            ->whereNull('listings.deleted_at')
            ->whereBetween('listings.created_at', [$start, $end]);

        $bySubtype = $scoped()
            ->groupBy('property_attributes.property_subtype_id')
            ->selectRaw("property_attributes.property_subtype_id as subtype_id,
                COUNT(*) as total,
                SUM(properties.status = 'active') as active,
                SUM(properties.status = 'rented') as rented,
                SUM(properties.status = 'sold') as sold,
                SUM(properties.status = 'leased') as leased,
                COALESCE(SUM(listings.clicks), 0) as views")
            ->get()
            ->keyBy('subtype_id');

        $inquiries = $scoped()
            ->join('listing_inquiries', 'listing_inquiries.listing_id', '=', 'listings.id')
            ->groupBy('property_attributes.property_subtype_id')
            ->selectRaw('property_attributes.property_subtype_id as subtype_id, COUNT(*) as n')
            ->pluck('n', 'subtype_id');

        $statistics = [];

        foreach ($subTypes as $st) {
            $row = $bySubtype->get($st->id);
            $stat = [
                'active' => (int) ($row->active ?? 0),
                'total' => (int) ($row->total ?? 0),
                'views' => (int) ($row->views ?? 0),
                'inquiries' => (int) ($inquiries[$st->id] ?? 0),
                'rented' => (int) ($row->rented ?? 0),
                'sold' => (int) ($row->sold ?? 0),
                'leased' => (int) ($row->leased ?? 0),
            ];
            $statistics[] = [
                'type' => $st->type->name,
                'subType' => $st->name,
                'statistics' => $stat,
            ];
            foreach ($totals as $key => $value) {
                $totals[$key] += $stat[$key];
            }
        }

        return [
            'data' => $statistics,
            'totals' => $totals,
        ];
    }

    public function dashboard(Request $request)
    {
        $user = $request->user();
        // Scoped by RolePreview so an admin previewing the agent dashboard gets
        // the agent-shaped payload for their own account (the admin payload has
        // no `category` etc., and the agent tiles rendered blank on it).
        $isAdmin = RolePreview::scopeRole($request) === 'admin';
        // Null for any signed-in user with no agents row: OTP-signup clients
        // (role_id 3, no agent), editors, and agents whose profile was never
        // created. They all reach this route through the shared auth:sanctum
        // group — agent.active only blocks agents with a BLOCKED status, never
        // an absent agent row.
        $agentId = $user->agent?->id;
        $start = date('2020-01-01');
        $end = date('Y-m-d');
        $statistics = [
            'active' => 0,
            'total' => 0,
            'rented' => 0,
            'sold' => 0,
            'inquiries' => 0,
            'views' => 0,
            'agents' => 0,
        ];

        if (isset($request->date_start) && isset($request->date_start)) {
            $start = $request->date_start;
            $end = $request->date_end;
        }

        if ($isAdmin) {
            $agentCount = Agent::whereBetween('member_since', [$start, $end])->count();
            $propertyStatistics = $this->propertyStatistics($start, $end);

            return [
                'agents' => $agentCount,
                'properties' => $propertyStatistics,
                'private_listings' => Listing::where('visibility', 'private')->count(),
            ];
        }

        // No agent profile → no listings of their own. Same shape the agent
        // branch below returns, zeroed.
        //
        // ⚠️ An explicit return, NOT `where('agent_id', $agentId)` with a null.
        //    Builder::where($col, null) is rewritten to `WHERE $col IS NULL`,
        //    which matches orphaned rows instead of nothing. listings.agent_id
        //    is NOT NULL today, so that would work by accident — and break
        //    silently the day it is made nullable.
        if (! $agentId) {
            return response()->json(array_merge($statistics, [
                'leased' => 0,
                'private_listings' => 0,
                'agent' => 0,
                'category' => ['For Sale' => 0, 'For Rent' => 0, 'Foreclosed' => 0],
            ]));
        }

        $baseQuery = Listing::withCount('inQuiries')->where('agent_id', $agentId);
        $statistics['active'] = (clone $baseQuery)->active()->count();
        $statistics['total'] = (clone $baseQuery)->count();
        $statistics['views'] = (int) (clone $baseQuery)->sum('clicks');

        $statistics['inquiries'] = ListingInquiry::whereIn(
            'listing_id',
            (clone $baseQuery)->select('id')
        )->count();

        $statistics['rented'] = (clone $baseQuery)->rented()->count();
        $statistics['sold'] = (clone $baseQuery)->sold()->count();
        $statistics['leased'] = (clone $baseQuery)->leased()->count();
        $statistics['private_listings'] = (clone $baseQuery)->where('visibility', 'private')->count();
        $statistics['agent'] = 1;

        // Category breakdown (For Sale / For Rent / Foreclosed) for the
        // dashboard Category card — scoped to this agent's own listings.
        $categoryCountsRaw = Listing::where('agent_id', $agentId)
            ->join('categories', 'categories.id', '=', 'listings.category_id')
            ->selectRaw('categories.name as name, COUNT(*) as count')
            ->groupBy('categories.name')
            ->pluck('count', 'name');
        $statistics['category'] = [
            'For Sale' => (int) ($categoryCountsRaw['For Sale'] ?? 0),
            'For Rent' => (int) ($categoryCountsRaw['For Rent'] ?? 0),
            'Foreclosed' => (int) ($categoryCountsRaw['Foreclosed'] ?? 0),
        ];

        return response()->json($statistics);
    }

    /**
     * Demographics (gender + age brackets) of agents who closed at least one
     * transaction (property sold/rented/leased) within the selected period —
     * keyed off properties.status_change_date. Admin sees all agents; an agent
     * sees only themselves. Each agent is counted once (by their own gender /
     * age), not per transaction.
     */
    public function dashboardAgentDemographics(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_start' => 'nullable|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            'granularity' => 'nullable|in:day,month,year', // accepted for parity with other charts
        ]);

        $user = $request->user();
        $isAdmin = RolePreview::scopeRole($request) === 'admin';
        $start = $validated['date_start'] ?? now()->startOfYear()->toDateString();
        $end = $validated['date_end'] ?? now()->toDateString();

        // Own-agent scope for everyone but admin. No agents row → match
        // nothing explicitly: `where('agent_id', null)` would compile to
        // `IS NULL` (see dashboard()), and an admin previewing the agent view
        // may well have no agents row.
        $agentId = $user->agent?->id;
        $ownAgent = fn ($q, string $col) => $agentId
            ? $q->where($col, $agentId)
            : $q->whereRaw('1 = 0');

        // Distinct agents with ≥1 transaction in the period.
        $agentIds = Listing::query()
            ->whereHas('property', function ($q) use ($start, $end) {
                $q->whereIn('status', ['sold', 'rented', 'leased'])
                    ->whereNotNull('status_change_date')
                    ->whereBetween('status_change_date', [$start.' 00:00:00', $end.' 23:59:59']);
            })
            ->when(! $isAdmin, fn ($q) => $ownAgent($q, 'agent_id'))
            ->distinct()
            ->pluck('agent_id')
            ->filter()
            ->all();

        $agents = Agent::whereIn('id', $agentIds)
            ->get(['id', 'gender', 'birthdate', 'first_name', 'last_name', 'avatar']);

        // Per-agent transaction tally (sold/rented/leased) within the period —
        // shown in the per-age drill-down. Single grouped aggregate (no row
        // hydration); same filter as $agentIds above.
        $txByAgent = []; // agentId => ['sold' => n, 'rented' => n, 'leased' => n]
        $txRows = Listing::query()
            ->join('properties', 'listings.property_id', '=', 'properties.id')
            ->whereIn('properties.status', ['sold', 'rented', 'leased'])
            ->whereNotNull('properties.status_change_date')
            ->whereBetween('properties.status_change_date', [$start.' 00:00:00', $end.' 23:59:59'])
            ->when(! $isAdmin, fn ($q) => $ownAgent($q, 'listings.agent_id'))
            ->whereNotNull('listings.agent_id')
            ->groupBy('listings.agent_id', 'properties.status')
            ->get([
                'listings.agent_id as agent_id',
                'properties.status as status',
                DB::raw('count(*) as c'),
            ]);
        foreach ($txRows as $row) {
            $aid = $row->agent_id;
            if (! isset($txByAgent[$aid])) {
                $txByAgent[$aid] = ['sold' => 0, 'rented' => 0, 'leased' => 0];
            }
            $txByAgent[$aid][$row->status] = (int) $row->c;
        }

        $gender = ['male' => 0, 'female' => 0, 'unknown' => 0];
        $age = ['18-24' => 0, '25-34' => 0, '35-44' => 0, '45-54' => 0, '55+' => 0, 'unknown' => 0];
        $withGender = 0;
        $withAge = 0;
        $ageSum = 0;
        $ageByGender = []; // exactAge => ['male' => n, 'female' => n]
        $ageAgents = []; // exactAge => [ ['id','name','avatar','gender'], ... ]

        foreach ($agents as $a) {
            $g = in_array($a->gender, ['male', 'female'], true) ? $a->gender : 'unknown';
            $gender[$g]++;
            if ($g !== 'unknown') {
                $withGender++;
            }

            // Identity + transactions for the per-age drill-down. Avatar is
            // cast to array; take the first URL.
            $avatar = is_array($a->avatar) ? ($a->avatar[0] ?? null) : $a->avatar;
            $tx = $txByAgent[$a->id] ?? ['sold' => 0, 'rented' => 0, 'leased' => 0];
            $entry = [
                'id' => $a->id,
                'name' => trim(($a->first_name ?? '').' '.($a->last_name ?? '')),
                'avatar' => $avatar,
                'gender' => $g,
                'sold' => $tx['sold'],
                'rented' => $tx['rented'],
                'leased' => $tx['leased'],
            ];

            if ($a->birthdate) {
                $yrs = $a->birthdate->age;
                $bracket = $yrs < 25 ? '18-24'
                    : ($yrs < 35 ? '25-34'
                    : ($yrs < 45 ? '35-44'
                    : ($yrs < 55 ? '45-54' : '55+')));
                $age[$bracket]++;
                $withAge++;
                $ageSum += $yrs;

                $ageAgents[$yrs][] = $entry;

                // Per-exact-age tally by gender. An agent with a birthdate
                // always has a gender too (both fill together on login), so
                // only male/female ever occur here.
                if ($g !== 'unknown') {
                    if (! isset($ageByGender[$yrs])) {
                        $ageByGender[$yrs] = ['male' => 0, 'female' => 0];
                    }
                    $ageByGender[$yrs][$g]++;
                }
            } else {
                $age['unknown']++;
                // Agents without a birthdate — listed under the "Unknown" row.
                $ageAgents['unknown'][] = $entry;
            }
        }

        $avgAge = $withAge > 0 ? (int) round($ageSum / $withAge) : null;

        ksort($ageByGender);
        ksort($ageAgents);
        $ageRows = [];
        foreach ($ageByGender as $yrs => $c) {
            $ageRows[] = ['age' => $yrs, 'male' => $c['male'], 'female' => $c['female']];
        }

        $toSeries = fn (array $map) => collect($map)
            ->map(fn ($v, $k) => ['label' => $k, 'value' => $v])
            ->values()
            ->all();

        return response()->json([
            'gender' => $toSeries($gender),
            'age' => $toSeries($age),
            'age_by_gender' => $ageRows,
            'age_agents' => (object) $ageAgents,
            'totals' => [
                'agents' => count($agents),
                'with_gender' => $withGender,
                'with_age' => $withAge,
                'avg_age' => $avgAge,
            ],
            'meta' => ['from' => $start, 'to' => $end],
        ]);
    }

    /**
     * Demographics (gender + age brackets) of CLIENT users (role 'client').
     * Admin-only. Mirrors dashboardAgentDemographics but over `users`
     * (clients have no `agents` row) and without the per-agent transaction
     * drill-down — clients vastly outnumber agents, so we keep the payload
     * to aggregate buckets only. Missing data lands in a "not_provided"
     * bucket (surfaced as "Not provided" in the UI). Optional date window
     * filters by users.created_at (registration cohort).
     */
    public function dashboardClientDemographics(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_start' => 'nullable|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            'granularity' => 'nullable|in:day,month,year', // parity with other charts
        ]);

        // Default to all-time so the stat isn't empty before any cohort
        // filtering; the frontend can narrow via date_start/date_end.
        $start = $validated['date_start'] ?? '2000-01-01';
        $end = $validated['date_end'] ?? now()->toDateString();

        $clients = User::query()
            ->client()
            ->whereBetween('created_at', [$start.' 00:00:00', $end.' 23:59:59'])
            ->get(['id', 'gender', 'birthdate']);

        $agg = $this->aggregateDemographics($clients);

        return response()->json([
            'gender' => $agg['gender'],
            'age' => $agg['age'],
            'age_by_gender' => $agg['age_by_gender'],
            'totals' => [
                'clients' => $clients->count(),
                // `total` mirrors the agent endpoint so the frontend can read
                // one key for both audiences.
                'total' => $clients->count(),
                'with_gender' => $agg['with_gender'],
                'with_age' => $agg['with_age'],
                'avg_age' => $agg['avg_age'],
            ],
            'meta' => ['from' => $start, 'to' => $end],
        ]);
    }

    /**
     * Demographics of ALL registered (non-deleted) agents — the counterpart
     * of dashboardClientDemographics for the unified Demographics page.
     * Distinct from dashboardAgentDemographics, which only covers agents
     * with a transaction in the window. Reads the LR-synced birthdate/gender
     * straight off `agents`, filters by agents.created_at (registration
     * cohort), and adds a `region` series (office region) for the
     * agents-only "By Office Region" chart.
     */
    public function dashboardAgentDemographicsRegistered(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_start' => 'nullable|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            // Optional: one agent status (Agent Insights' "All agents" dropdown). Omitted = every agent.
            'status' => 'nullable|in:'.implode(',', AgentInsightsService::STATUSES),
        ]);

        $start = $validated['date_start'] ?? '2000-01-01';
        $end = $validated['date_end'] ?? now()->toDateString();

        $agents = Agent::query()
            ->whereBetween('created_at', [$start.' 00:00:00', $end.' 23:59:59'])
            ->when(! empty($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->get(['id', 'gender', 'birthdate', 'region']);

        $agg = $this->aggregateDemographics($agents);

        // Office-region distribution: real regions ordered by headcount,
        // not_provided last (dominates while the region backfill is partial).
        $regionCounts = [];
        $regionMissing = 0;
        foreach ($agents as $a) {
            $r = trim((string) ($a->region ?? ''));
            if ($r === '') {
                $regionMissing++;
            } else {
                $regionCounts[$r] = ($regionCounts[$r] ?? 0) + 1;
            }
        }
        arsort($regionCounts);
        $region = collect($regionCounts)
            ->map(fn ($v, $k) => ['label' => $k, 'value' => $v])
            ->values()
            ->all();
        $region[] = ['label' => 'not_provided', 'value' => $regionMissing];

        return response()->json([
            'gender' => $agg['gender'],
            'age' => $agg['age'],
            'age_by_gender' => $agg['age_by_gender'],
            'region' => $region,
            'totals' => [
                'total' => $agents->count(),
                'with_gender' => $agg['with_gender'],
                'with_age' => $agg['with_age'],
                'avg_age' => $agg['avg_age'],
            ],
            'meta' => ['from' => $start, 'to' => $end],
        ]);
    }

    /**
     * The individuals behind the demographics aggregates — powers the
     * "View list" modal on the Client & Agent Demographics page. Paginated,
     * name/email-searchable list of clients (users, role client) or agents
     * (agents + their user row) registered inside the date window, newest
     * first. Admin-only via the surrounding route group.
     */
    public function dashboardDemographicsPeople(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'role' => 'required|in:client,agent',
            'date_start' => 'nullable|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
            'search' => 'nullable|string|max:120',
        ]);

        $start = ($validated['date_start'] ?? '2000-01-01').' 00:00:00';
        $end = ($validated['date_end'] ?? now()->toDateString()).' 23:59:59';
        $perPage = (int) ($validated['per_page'] ?? 25);
        $search = trim($validated['search'] ?? '');

        if ($validated['role'] === 'client') {
            $q = User::query()
                ->client()
                ->whereBetween('created_at', [$start, $end]);
            if ($search !== '') {
                $q->where(function ($w) use ($search) {
                    $w->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            }
            $p = $q->orderByDesc('created_at')
                ->paginate($perPage, ['id', 'name', 'email', 'avatar', 'gender', 'birthdate', 'created_at']);

            $data = collect($p->items())->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'avatar' => $u->avatar,
                'gender' => $u->gender ? strtolower($u->gender) : null,
                'age' => $u->birthdate ? Carbon::parse($u->birthdate)->age : null,
                'region' => null,
                'registered_at' => $u->created_at?->toDateString(),
            ])->all();
        } else {
            // Agents: identity (name/email/avatar) lives on the user row;
            // demographics (LR-synced) + office region live on agents.
            $q = Agent::query()
                ->leftJoin('users', 'users.id', '=', 'agents.user_id')
                ->whereBetween('agents.created_at', [$start, $end]);
            if ($search !== '') {
                $q->where(function ($w) use ($search) {
                    $w->where('users.name', 'like', "%{$search}%")
                        ->orWhere('users.email', 'like', "%{$search}%");
                });
            }
            $p = $q->orderByDesc('agents.created_at')
                ->paginate($perPage, [
                    'agents.id',
                    'users.name',
                    'users.email',
                    // Profile photo lives on agents.avatar (LR-synced; raw URL
                    // or JSON array depending on era) — users.avatar is empty
                    // for LR-imported agents, so it's only the fallback.
                    'agents.avatar as agent_avatar',
                    'users.avatar as user_avatar',
                    'agents.gender',
                    'agents.birthdate',
                    'agents.region',
                    'agents.created_at',
                ]);

            $data = collect($p->items())->map(function ($a) {
                $avatar = $a->agent_avatar ?: $a->user_avatar;
                // agents.avatar spans eras: plain URL, JSON array ("[…]"),
                // or JSON-encoded string ('"https:\/\/…"') — normalize all
                // three to a bare URL.
                if (is_string($avatar)) {
                    $trim = ltrim($avatar);
                    if (str_starts_with($trim, '[') || str_starts_with($trim, '"')) {
                        $decoded = json_decode($trim, true);
                        if (is_array($decoded)) {
                            $avatar = $decoded[0] ?? null;
                        } elseif (is_string($decoded)) {
                            $avatar = $decoded;
                        }
                    }
                }

                return [
                    'id' => $a->id,
                    'name' => $a->name,
                    'email' => $a->email,
                    'avatar' => $avatar ?: null,
                    'gender' => $a->gender ? strtolower($a->gender) : null,
                    'age' => $a->birthdate ? Carbon::parse($a->birthdate)->age : null,
                    'region' => $a->region ?: null,
                    'registered_at' => $a->created_at ? Carbon::parse($a->created_at)->toDateString() : null,
                ];
            })->all();
        }

        return response()->json([
            'data' => $data,
            'meta' => [
                'page' => $p->currentPage(),
                'per_page' => $p->perPage(),
                'last_page' => $p->lastPage(),
                'total' => $p->total(),
            ],
        ]);
    }

    /**
     * Shared gender/age-bracket aggregation for the demographics endpoints.
     * Rows need `gender` + `birthdate`. Gender matching is case-insensitive
     * (LR-synced agent rows arrive capitalized); birthdate tolerates string
     * or Carbon. Brackets include a real `under_18` bin — previously minors
     * were silently folded into 18-24.
     */
    private function aggregateDemographics($rows): array
    {
        $gender = ['male' => 0, 'female' => 0, 'not_provided' => 0];
        $age = ['under_18' => 0, '18-24' => 0, '25-34' => 0, '35-44' => 0, '45-54' => 0, '55+' => 0, 'not_provided' => 0];
        $withGender = 0;
        $withAge = 0;
        $ageSum = 0;
        $ageByGender = []; // exactAge => ['male' => n, 'female' => n]

        foreach ($rows as $r) {
            $g = strtolower(trim((string) ($r->gender ?? '')));
            if (! in_array($g, ['male', 'female'], true)) {
                $g = 'not_provided';
            }
            $gender[$g]++;
            if ($g !== 'not_provided') {
                $withGender++;
            }

            $birth = $r->birthdate ? Carbon::parse($r->birthdate) : null;
            if ($birth) {
                $yrs = $birth->age;
                $bracket = $yrs < 18 ? 'under_18'
                    : ($yrs < 25 ? '18-24'
                    : ($yrs < 35 ? '25-34'
                    : ($yrs < 45 ? '35-44'
                    : ($yrs < 55 ? '45-54' : '55+'))));
                $age[$bracket]++;
                $withAge++;
                $ageSum += $yrs;

                if ($g !== 'not_provided') {
                    if (! isset($ageByGender[$yrs])) {
                        $ageByGender[$yrs] = ['male' => 0, 'female' => 0];
                    }
                    $ageByGender[$yrs][$g]++;
                }
            } else {
                $age['not_provided']++;
            }
        }

        ksort($ageByGender);
        $ageRows = [];
        foreach ($ageByGender as $yrs => $c) {
            $ageRows[] = ['age' => $yrs, 'male' => $c['male'], 'female' => $c['female']];
        }

        $toSeries = fn (array $map) => collect($map)
            ->map(fn ($v, $k) => ['label' => $k, 'value' => $v])
            ->values()
            ->all();

        return [
            'gender' => $toSeries($gender),
            'age' => $toSeries($age),
            'age_by_gender' => $ageRows,
            'with_gender' => $withGender,
            'with_age' => $withAge,
            'avg_age' => $withAge > 0 ? (int) round($ageSum / $withAge) : null,
        ];
    }

    public function dashboardStatusByDate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_start' => 'nullable|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            'granularity' => 'nullable|in:day,month,year',
        ]);

        $user = $request->user();
        $user->loadMissing('role', 'agent');
        $isAdmin = RolePreview::scopeRole($request) === 'admin';
        $agentId = $user->agent?->id;
        $start = $validated['date_start'] ?? now()->startOfYear()->toDateString();
        $end = $validated['date_end'] ?? now()->toDateString();
        $gran = $validated['granularity'] ?? 'day';
        $statuses = ['rented', 'sold', 'leased'];

        $emptyResponse = fn () => response()->json([
            'data' => [],
            'totals' => array_merge(array_fill_keys($statuses, 0), ['total' => 0]),
            'meta' => ['granularity' => $gran, 'from' => $start, 'to' => $end],
        ]);

        if (! $isAdmin) {
            if (! $agentId) {
                return $emptyResponse();
            }
        }

        $dateExpr = DB::raw('properties.status_change_date as date');
        $groupByRaw = 'properties.status_change_date, properties.status';

        $rows = (function () use (
            $dateExpr,
            $groupByRaw,
            $statuses,
            $start,
            $end,
            $isAdmin,
            $agentId
        ) {
            $query = Property::query()
                ->select([$dateExpr, 'properties.status', DB::raw('COUNT(*) as count')])
                ->whereIn('properties.status', $statuses)
                ->whereNotNull('properties.status_change_date')
                ->whereBetween('properties.status_change_date', [$start, $end]);

            if (! $isAdmin) {
                $query->whereHas('listings', fn ($sub) => $sub->where('agent_id', $agentId));
            }

            return $query
                ->groupByRaw($groupByRaw)
                ->orderByRaw($groupByRaw)
                ->get();
        })();

        $byDate = [];
        $totals = array_fill_keys($statuses, 0);

        foreach ($rows as $row) {
            $bucketStart = match ($gran) {
                'year' => substr((string) $row->date, 0, 4).'-01-01',
                'month' => substr((string) $row->date, 0, 7).'-01',
                default => (string) $row->date,
            };
            $status = (string) $row->status;
            $count = (int) $row->count;

            $byDate[$bucketStart] ??= array_merge([
                'bucket_start' => $bucketStart,
                'bucket_label' => $this->dashboardBucketLabel($bucketStart, $gran),
            ], array_fill_keys($statuses, 0), ['total' => 0]);
            $byDate[$bucketStart][$status] += $count;
            $byDate[$bucketStart]['total'] += $count;
            $totals[$status] += $count;
        }

        return response()->json([
            'data' => array_values(array_map(function ($bucket) use ($statuses) {
                $counts = ['total' => $bucket['total']];
                foreach ($statuses as $status) {
                    $counts[$status] = $bucket[$status];
                }

                return [
                    'bucket_start' => $bucket['bucket_start'],
                    'bucket_label' => $bucket['bucket_label'],
                    'counts' => $counts,
                ];
            }, $byDate)),
            'totals' => array_merge($totals, ['total' => array_sum($totals)]),
            'meta' => ['granularity' => $gran, 'from' => $start, 'to' => $end],
        ]);
    }

    public function updateVisibility(Request $request, Listing $listing)
    {
        $this->authorize('update', $listing);

        $request->validate([
            'visibility' => 'required|in:public,private',
        ]);

        app(ListingVisibilityChanger::class)->change($listing, $request->visibility, $request->user());

        return response()->json(['visibility' => $listing->visibility]);
    }

    /**
     * "Share appearance" mutation: set/reset the flyer-capture thumbnail
     * (share_thumbnail_url) and/or the default-card customization
     * (og_card_options: photo/theme/flip/hide[]/agent/period). Only the keys present
     * in the request are updated; null resets that key to default behavior.
     * Photo URLs are host-locked to our S3 bucket. Direct update() on the
     * columns — never routes through ListingService (which would regenerate
     * the slug from the name).
     */
    public function updateShareThumbnail(Request $request, Listing $listing)
    {
        $this->authorize('update', $listing);

        $validated = $request->validate([
            'share_thumbnail_url' => [
                'sometimes',
                'nullable',
                'url',
                'max:512',
                'starts_with:https://filipinohomes123.s3.ap-southeast-1.amazonaws.com/',
            ],
            'og_card_options' => ['sometimes', 'nullable', 'array'],
            'og_card_options.photo' => [
                'nullable',
                'url',
                'max:512',
                'starts_with:https://filipinohomes123.s3.ap-southeast-1.amazonaws.com/',
            ],
            'og_card_options.theme' => ['nullable', 'in:navy,red,emerald,charcoal'],
            'og_card_options.flip' => ['nullable', 'boolean'],
            'og_card_options.hide' => ['nullable', 'array'],
            'og_card_options.hide.*' => ['in:price,specs,location'],
            'og_card_options.agent' => ['nullable', 'boolean'],
            // Price-line suffix ("per month" etc.) — listings have no rent-
            // period field, so this is the agent's explicit choice.
            'og_card_options.period' => ['nullable', 'in:month,day,year'],
            // Keep the "For Sale:"-style intent prefix on the card title
            // (stripped by default — redundant with the card's category line).
            'og_card_options.prefix' => ['nullable', 'boolean'],
            // Price accent color on the card (default gold).
            'og_card_options.priceColor' => ['nullable', 'in:gold,white,red,green,blue'],
            // Category badge style: colored by category (default) or clear.
            'og_card_options.badge' => ['nullable', 'in:color,clear'],
        ]);

        $updates = [];
        if ($request->exists('share_thumbnail_url')) {
            $updates['share_thumbnail_url'] = $validated['share_thumbnail_url'] ?? null;
        }
        if ($request->exists('og_card_options')) {
            $opts = $validated['og_card_options'] ?? null;
            // Keep only the whitelisted keys (validation ignores unknown ones).
            if ($opts) {
                $opts = array_intersect_key($opts, array_flip(['photo', 'theme', 'flip', 'hide', 'agent', 'period', 'prefix', 'priceColor', 'badge']));
                // Price periods are a rental concept — a sale/foreclosure price
                // is absolute, so a period never gets stored on those.
                if (strcasecmp($listing->category?->name ?? '', 'For Rent') !== 0) {
                    unset($opts['period']);
                }
            }
            $updates['og_card_options'] = $opts ?: null;
        }
        if (! $updates) {
            return response()->json(['message' => 'Nothing to update.'], 422);
        }

        $actor = $request->user()?->name ?? 'Someone';
        $listing->auditSource = 'share_thumbnail_update';
        $listing->auditDescription = sprintf(
            '%s updated the share appearance (%s) for %s',
            $actor,
            implode(', ', array_keys($updates)),
            $listing->name,
        );
        $listing->update($updates);

        return response()->json([
            'share_thumbnail_url' => $listing->share_thumbnail_url,
            'og_card_options' => $listing->og_card_options,
        ]);
    }

    public function updateStatus(Request $request, Listing $listing)
    {
        $this->authorize('update', $listing);

        $data = $request->validate([
            'status' => 'required|in:active,rented,sold,leased',
            // The one-tap "Mark sold" button sends no day: it is then today (ListingStatusChanger). A day still to
            // come is a typo; "tomorrow" is let through because the server's day (UTC) starts 8 hours after Manila's.
            'status_change_date' => 'nullable|date|before_or_equal:tomorrow',
            'status_remark' => 'nullable|string',
            // What it sold for, when the agent says. Kept only for a sold listing (ListingStatusChanger).
            'sold_price' => 'nullable|numeric|gt:0|lt:10000000000000',
        ]);

        // What the listing was a moment ago, so the website can offer "Undo" right after a one-tap change.
        $before = $listing->property;
        $previous = [
            'status' => $before->status,
            'status_change_date' => $before->status_change_date?->toDateString(),
            'status_remark' => $before->status_remark,
            'sold_price' => $before->sold_price !== null ? (float) $before->sold_price : null,
        ];

        app(ListingStatusChanger::class)->change($listing, $data, $request->user());

        return response()->json([
            'status' => $listing->property->status,
            'status_change_date' => $listing->property->status_change_date,
            'status_remark' => $listing->property->status_remark,
            'sold_price' => $listing->property->sold_price !== null ? (float) $listing->property->sold_price : null,
            'previous' => $previous,
        ]);
    }

    public function updateIsFeatured(Request $request, Listing $listing)
    {
        $this->authorize('update', $listing);
        // Boosting is an admin's to do (the Boost Listings page, or this star). An agent can ask for it on their
        // Promotion Wishlist; the policy above alone would let a listing's own agent switch it on.
        abort_unless($request->user()?->isAdmin(), 403, \App\Http\Controllers\PromotionController::ADMIN_ONLY);

        $data = $request->validate([
            'is_featured' => 'required|boolean',
        ]);

        // No featuring without a valid Authority to Sell (ListingFeaturing). Un-featuring is never refused.
        if ($data['is_featured'] && ($refusal = \App\Services\Listing\ListingFeaturing::refusal($listing)) !== null) {
            return response()->json(['message' => $refusal], 422);
        }

        $actor = $request->user()?->name ?? 'Someone';
        $listing->auditSource = 'featured_toggle';
        $listing->auditDescription = sprintf(
            '%s marked %s as %s',
            $actor,
            $listing->name,
            $data['is_featured'] ? 'featured' : 'unfeatured',
        );
        $update = ['is_featured' => $data['is_featured']];
        if (! $data['is_featured']) {
            // Unfeature → clear any lingering token expiry for a clean slate.
            $update['featured_until'] = null;
        } elseif ($listing->featured_until !== null && $listing->featured_until->isPast()) {
            // Re-featuring a listing whose token already expired → make it an
            // indefinite manual feature, otherwise the auto-expire hook would
            // flip is_featured straight back to false. A valid future token
            // expiry is left untouched.
            $update['featured_until'] = null;
        }
        $listing->update($update);

        $listing = $listing->fresh();

        return response()->json([
            'is_featured' => (bool) $listing->is_featured,
            'featured_until' => $listing->featured_until,
        ]);
    }

    public function updateVerification(Request $request, Listing $listing)
    {
        $user = $request->user();
        // Admins audit anything. Secretaries audit listings whose agent is in
        // their region (read + verify is their one write action). Team leaders
        // audit listings owned by anyone on their team. Everyone else is rejected.
        $this->authorizeListingAudit($user, $listing);

        $validated = $request->validate([
            'verification_status' => 'nullable|in:verified,fully_verified,flagged,pending_review',
            'audit_notes' => 'nullable|string|max:2000',
            'audit_checklist' => 'nullable|array',
            'edited_fields' => 'nullable|array',
        ]);

        $previousVerification = $listing->verification_status;

        // Skip the default 'updated' audit — we'll fire a custom 'audited' one
        // below so audit decisions surface as their own event under
        // category=listings_audit instead of just another listing update.
        $listing->updateQuietly([
            'verification_status' => $validated['verification_status'] ?? null,
            'audit_notes' => $validated['audit_notes'] ?? null,
            'audit_checklist' => $validated['audit_checklist'] ?? null,
            'audit_edited_fields' => $validated['edited_fields'] ?? null,
            'audited_by' => $request->user()->id,
            'audited_at' => now(),
        ]);

        // updateQuietly() bypasses the Listing model's 'updated' hook, so the
        // AgentCard verification badge needs its own purge here. Directory
        // affected too — /agents can filter/sort by verification status.
        app(AgentCachePurger::class)->purgeAgent((int) $listing->agent_id, true);

        $listing->auditEvent = 'audited';
        $listing->isCustomEvent = true;
        $listing->auditCategoryOverride = 'listings_audit';
        $listing->auditSource = 'audit_modal';
        $listing->auditDescription = "Audit: {$previousVerification} → "
            .($validated['verification_status'] ?? 'cleared');
        $listing->auditCustomOld = ['verification_status' => $previousVerification];
        $listing->auditCustomNew = [
            'verification_status' => $validated['verification_status'] ?? null,
            'audit_notes' => $validated['audit_notes'] ?? null,
            'audit_checklist' => $validated['audit_checklist'] ?? null,
            'edited_fields' => $validated['edited_fields'] ?? null,
        ];
        // owen-it v14's AuditCustom takes the Auditable in its constructor —
        // it must be dispatched as an instance, not via the (class, payload)
        // form, otherwise the listener gets the model instead of the event.
        Event::dispatch(new AuditCustom($listing));

        // Notify agent by email for flagged (action required) or verified
        // (congrats + list what's still needed for Fully Verified). Fully-
        // verified status does not email — there's nothing else for the agent
        // to act on once everything is checked.
        $status = $validated['verification_status'] ?? null;
        $emailSent = false;

        // An agent who is switched off (resigned, terminated, inactive,
        // deactivated) can't act on an audit — EnsureAgentActive 403s all but
        // their profile — so neither the email nor the push is worth sending.
        // Skip both and say why in the response, so the auditor isn't left
        // assuming the agent was told. Admins are never blocked.
        $outcomeNotifies = in_array($status, ['flagged', 'verified', 'fully_verified'], true);
        $skippedFor = null;
        if ($outcomeNotifies) {
            $listing->loadMissing('agent.user.role');
            $skippedFor = $listing->agent?->isBlocked() ? $listing->agent->status : null;
        }
        if ($skippedFor !== null) {
            Log::info('Listing audit notification skipped — agent is not active', [
                'listing_id' => $listing->id,
                'audit_status' => $status,
                'agent_status' => $skippedFor,
            ]);
        }

        if ($skippedFor === null && ($status === 'flagged' || $status === 'verified')) {
            try {
                $listing->load('agent.user.role', 'property.propertyAttribute.subtype.type');
                $agentUser = optional($listing->agent)->user;
                // Property type drives the amenities row in the email blade.
                // Land has no amenities, so we hide that line from the checklist.
                $typeName = strtolower((string) optional(optional(optional(
                    optional($listing->property)->propertyAttribute
                )->subtype)->type)->name);
                $isLand = $typeName === 'land';

                if ($agentUser && $agentUser->email) {
                    $roleSegment = optional($agentUser->role)->name === 'admin' ? 'admin' : 'agent';
                    $listingUrl = 'https://filipinohomes.com/'.$roleSegment.'/create-listing'
                        .'?edit='.$listing->id;

                    $mailable = $status === 'flagged'
                        ? new ListingFlaggedMailer(
                            agentName: $agentUser->name ?? 'Agent',
                            listingTitle: $listing->name,
                            listingCode: $listing->code,
                            auditNotes: $validated['audit_notes'] ?? '',
                            auditChecklist: $validated['audit_checklist'] ?? null,
                            listingUrl: $listingUrl,
                            editedFields: $validated['edited_fields'] ?? null,
                            isLand: $isLand,
                        )
                        : new ListingVerifiedMailer(
                            agentName: $agentUser->name ?? 'Agent',
                            listingTitle: $listing->name,
                            listingCode: $listing->code,
                            auditNotes: $validated['audit_notes'] ?? '',
                            auditChecklist: $validated['audit_checklist'] ?? null,
                            listingUrl: $listingUrl,
                            isLand: $isLand,
                        );

                    Mail::to($agentUser->email)->send($mailable);
                    $emailSent = true;
                    // Positive log so we can confirm sends in storage/logs/laravel.log
                    // without checking the inbox. Pairs with the warning below.
                    Log::info('Listing verification email sent', [
                        'listing_id' => $listing->id,
                        'status' => $status,
                        'to' => $agentUser->email,
                        'is_land' => $isLand,
                    ]);
                } else {
                    Log::warning('Listing verification email skipped — no agent user/email', [
                        'listing_id' => $listing->id,
                        'status' => $status,
                        'has_agent' => (bool) $listing->agent,
                        'has_user' => (bool) $agentUser,
                    ]);
                }
            } catch (\Throwable $e) {
                // Non-fatal — audit status was saved, mail failure should not roll it back
                Log::warning('Listing verification email failed', [
                    'listing_id' => $listing->id,
                    'status' => $status,
                    'error' => $e->getMessage(),
                ]);
                app(AuditMailService::class)->recordFailure(
                    $e,
                    'ListingVerificationMailer',
                    $agentUser?->email ? [$agentUser->email] : [],
                    "Listing verification — {$status}",
                    [
                        'auditable_type' => Listing::class,
                        'auditable_id' => $listing->id,
                    ],
                );
            }
        }

        // Push the agent on an audit outcome so they hear about every decision:
        //   flagged        = action required (routes to the audit screen),
        //   verified       = passed review,
        //   fully_verified = the gold "Fully Verified" badge — a congratulations.
        // The mobile listing route is keyed on the listing id. Non-fatal — a push
        // failure must not roll back the saved audit status. Gated by the agent's
        // "Listing verification" category toggle inside ExpoPushService.
        if ($skippedFor === null && $outcomeNotifies) {
            try {
                $agentUser = optional($listing->agent)->user
                    ?? optional($listing->load('agent.user')->agent)->user;
                if ($agentUser) {
                    if ($status === 'flagged') {
                        // Surface why it was flagged (audit_notes) so the agent
                        // gets actionable detail, not just "needs attention".
                        $reason = trim((string) ($validated['audit_notes'] ?? ''));
                        $body = $reason !== ''
                            ? "“{$listing->name}” needs attention: ".Str::limit($reason, 140)
                            : "“{$listing->name}” needs your attention before it can be verified.";
                        app(ExpoPushService::class)->notify(
                            $agentUser,
                            'listing_flagged',
                            'Listing needs attention ⚠️',
                            $body,
                            ['type' => 'listing_flagged', 'id' => $listing->id, 'reason' => $reason ?: null],
                        );
                    } elseif ($status === 'fully_verified') {
                        app(ExpoPushService::class)->notify(
                            $agentUser,
                            'listing_fully_verified',
                            'Fully Verified 🎉',
                            "Congratulations! “{$listing->name}” is now Fully Verified — authentic, reviewed & trusted.",
                            ['type' => 'listing_fully_verified', 'id' => $listing->id],
                        );
                    } else {
                        app(ExpoPushService::class)->notify(
                            $agentUser,
                            'listing_verified',
                            'Listing verified ✅',
                            "“{$listing->name}” passed review and is now verified.",
                            ['type' => 'listing_verified', 'id' => $listing->id],
                        );
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Push notify (listing audit) failed', [
                    'listing_id' => $listing->id,
                    'status' => $status,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'data' => $listing->fresh(),
            'email_sent' => $emailSent,
            // Why nobody was told, when the agent is switched off — the audit
            // modal shows it. null whenever the agent was (or needed to be) notified.
            'notification_skipped' => $skippedFor === null ? null : [
                'reason' => "agent_{$skippedFor}",
                'message' => "Agent is {$skippedFor} — no email or push was sent.",
            ],
        ]);
    }

    /**
     * Audit activity feed. Surfaces listings that have any kind of
     * audit-related change recorded — agent edits on a flagged listing
     * (agent_edited_fields), admin edits during audit (audit_edited_fields),
     * or a completed audit decision (audited_at). Sorted by the most recent
     * of those timestamps so the top of the list is "what just happened".
     *
     * Visibility:
     *   - Admin: every listing's activity.
     *   - Team leader (agent role + is_leader=true): only their team's
     *     activity (own listings + every team member's listings).
     *   - Anyone else: 403.
     */
    public function auditFeed(Request $request)
    {
        $user = $request->user();

        // The audit trail (who edited what) is not part of a team secretary's read-only view of the team's listings.
        abort_if($user->isTeamSecretary(), 403);

        [$isAdmin, $ledAgentIds, $secretaryRegions] = $this->resolveListingScope($request);

        $perPage = (int) $request->input('per_page', 20);
        $perPage = max(1, min(100, $perPage));

        $query = Listing::query()
            ->where(function ($q) {
                $q->whereNotNull('agent_edited_fields')
                    ->orWhereNotNull('audit_edited_fields')
                    ->orWhereNotNull('audited_at');
            })
            // Most-recent activity first. Either field can be null so we
            // coalesce to an ancient date before taking the greatest.
            ->orderByRaw("GREATEST(COALESCE(re_submitted_at, '1970-01-01'), COALESCE(audited_at, '1970-01-01')) DESC")
            ->with([
                'agent.user',
                'property.propertyAttribute.subtype.type',
                'category',
            ]);

        if ($secretaryRegions !== null) {
            $query->whereHas('agent', fn ($q) => $q->whereIn('region', $secretaryRegions));
        } elseif (! $isAdmin) {
            $query->whereIn('agent_id', $ledAgentIds);
        }

        return new ListingResourceCollection($query->paginate($perPage));
    }

    public function show(string $slug)
    {
        $listing = Listing::whereRaw('LOWER(slug) = ?', [strtolower($slug)])
            ->with([
                'property.propertyAttribute.subtype.type',
                'property.furnishing',
                'property.nearbyFacility',
                'property.barangay.city.province',
                'category',
                'assumeDetail',
                'agent.user',
            ])
            ->firstOrFail();

        $user = auth('sanctum')->user();

        if ($listing->visibility !== 'public') {
            $canView = $user && (
                $user->role->name === 'admin'
                || $listing->agent_id === ($user->agent->id ?? null)
                // Secretary may view a private listing whose agent is in their regions (a team secretary: in their team).
                || $user->coversRegion(optional($listing->agent)->region)
                || $user->coversTeamAgent($listing->agent_id)
            );
            if (! $canView) {
                abort(403, 'This listing is private. Only the owner or admin can view it.');
            }
        }

        // Agent-status gate: a public listing whose owning agent's status takes
        // listings down (anything but Agent::LISTING_STATUSES) 404s for the public
        // (as if it doesn't exist), matching the site-wide gate. The same
        // privileged viewers as the visibility guard keep access; the owner check
        // uses the agent_id column so it still holds when the relation is null for
        // a soft-deleted agent.
        if (! $listing->agent?->listsPublicly()) {
            $canView = $user && (
                $user->role->name === 'admin'
                || $listing->agent_id === ($user->agent->id ?? null)
                || $user->coversRegion(optional($listing->agent)->region)
                || $user->coversTeamAgent($listing->agent_id)
            );
            if (! $canView) {
                abort(404);
            }
        }

        // A deactivated agent, or an inactive one whose buyers go to a Designated Agent: the page shows Filipinohomes
        // as the contact.
        $listing->setAttribute('contact_filipinohomes', app(\App\Services\Inquiry\DesignatedAgent::class)->contactIsFilipinohomes($listing));

        return new ListingResource($listing);
    }

    public function featured(Request $request): ListingResourceCollection
    {
        // The listings that are boosted right now, by the one rule the result pages use too (ListingFeed::boostedSql):
        // featured, the end date not come, still available, the Authority to Sell approved and not past its date.
        // Checked when the rail is READ, so a listing whose ATS lapsed, or that was sold or rented, drops off by
        // itself (and comes back when the ATS is renewed).
        [$boosted, $boostBindings] = ListingFeed::boostedSql();

        $listings = Listing::publiclyListed()
            ->whereRaw($boosted, $boostBindings)
            // What a result page loads, so a featured card can show everything a result card shows (the cash-out and
            // all-in of a listing for assume, the furnishing, the agent's own page) and nothing is fetched card by card.
            ->with($this->publicFeedRelations())
            ->get();

        return new ListingResourceCollection($listings);
    }

    public function update(Request $request, Listing $listing)
    {
        $this->authorize('update', $listing);

        $validated = $request->validate([
            'code' => 'sometimes|string|max:255',
            'status' => 'sometimes|string|max:255',
            'name' => 'sometimes|string|max:255',
            'slug' => 'nullable|string|max:255',
            'price' => ['sometimes', 'numeric', 'min:0', new PlausibleListingPrice($listing)],
            'featured_photo' => 'nullable|string|max:255',
            'is_featured' => 'sometimes|boolean',
            'clicks' => 'nullable|integer|min:0',
            'property_id' => 'sometimes|integer|exists:properties,id',
            'category_id' => 'sometimes|integer|exists:categories,id',
        ]);

        // Its address, code, click count, featured flag and property are not an agent's to set: the listing's
        // own form leaves them alone, and an admin has the rest.
        if (! $request->user()->isAdmin() && array_intersect(['slug', 'code', 'clicks', 'is_featured', 'property_id'], array_keys($validated)) !== []) {
            abort(403, 'Only an admin can change those fields.');
        }

        // Turning the featured flag on here answers to the same rule as the star: a valid Authority to Sell.
        if (! empty($validated['is_featured']) && ! $listing->is_featured
            && ($refusal = \App\Services\Listing\ListingFeaturing::refusal($listing)) !== null) {
            abort(422, $refusal);
        }

        app(ListingPriceChanger::class)->change($listing, $validated, $request->user());
        // A price sent with `price_confirmed` is remembered as confirmed for that figure (see the rule).
        PlausibleListingPrice::rememberConfirmed($listing, $request->all());

        return new ListingResource($listing);
    }

    public function destroy(Request $request, Listing $listing)
    {
        $this->authorize('delete', $listing);

        $actor = $request->user()?->name ?? 'Someone';
        $listing->auditSource = 'listings_table';
        $listing->auditDescription = sprintf('%s deleted listing %s', $actor, $listing->name);

        DB::transaction(function () use ($listing) {
            // Delete listing first (soft-delete if model uses SoftDeletes)
            if ($listing->exists) {
                $listing->delete();
            }

            // Then delete the related property (if any)
            $property = $listing->property;
            if ($property && $property->exists) {
                $property->delete();
            }

            // Finally delete the related property attribute (if any)
            $propertyAttribute = $property->propertyAttribute ?? null;
            if ($propertyAttribute && $propertyAttribute->exists) {
                $propertyAttribute->delete();
            }
        });

        return response()->json(['message' => 'Listing and related rows soft-deleted: listings, properties, property_attributes']);
    }

    public function restore(Request $request, $id)
    {
        $listing = Listing::withTrashed()->findOrFail($id);
        $this->authorize('delete', $listing);

        $actor = $request->user()?->name ?? 'Someone';
        $listing->auditSource = 'listings_table';
        $listing->auditDescription = sprintf('%s restored listing %s', $actor, $listing->name);

        DB::transaction(function () use ($listing) {
            // Restore in the inverse order of destroy(): attribute → property → listing
            $property = $listing->property()->withTrashed()->first();
            if ($property) {
                $propertyAttribute = $property->propertyAttribute()->withTrashed()->first();
                if ($propertyAttribute && $propertyAttribute->trashed()) {
                    $propertyAttribute->restore();
                }
                if ($property->trashed()) {
                    $property->restore();
                }
            }
            if ($listing->trashed()) {
                $listing->restore();
            }
        });

        return response()->json(['message' => 'Listing and related rows restored: listings, properties, property_attributes']);
    }

    /**
     * Manually input the photo arrays for a removed (photo-migration
     * soft-deleted) listing. The migration emptied these to [] and kept no
     * copy, so the admin pastes the originals back in. The listing STAYS
     * soft-deleted/removed — this only writes the arrays.
     *
     * With `redownload=1`, every pasted URL is fetched and re-hosted through
     * the ImageUploadController pipeline (new bucket, WebP ≤ 50 KB). Each
     * unique source is uploaded once and the same old→new mapping is applied
     * to both featured_photo and property.photos, so shared images stay
     * consistent. Dead/unreachable URLs are dropped.
     */
    public function updateRemovedPhotos(Request $request, $id)
    {
        $listing = Listing::withTrashed()->findOrFail($id);
        $this->authorize('update', $listing);

        $data = $request->validate([
            'featured_photo' => 'present|array',
            'featured_photo.*' => 'string',
            'photos' => 'nullable|array',
            'photos.*' => 'string',
            'redownload' => 'sometimes|boolean',
        ]);

        $clean = fn (array $urls) => array_values(array_filter(
            array_map(fn ($u) => is_string($u) ? trim($u) : $u, $urls),
            fn ($u) => is_string($u) && $u !== '',
        ));

        $featuredIn = $clean($data['featured_photo'] ?? []);
        $photosIn = $clean($data['photos'] ?? []);
        $redownload = filter_var($request->input('redownload'), FILTER_VALIDATE_BOOLEAN);

        $failed = [];
        if ($redownload) {
            $uploader = app(RemovedPhotoUploadController::class);
            // Re-host all URLs in one pass — downloads run concurrently inside
            // uploadManyFromUrls (was a sequential per-URL loop before).
            $map = $uploader->uploadManyFromUrls(array_merge($featuredIn, $photosIn), '/filipinohomes-new');
            foreach ($map as $url => $newUrl) {
                if ($newUrl === null) {
                    $failed[] = $url;
                    Log::warning('removed-photos redownload failed', [
                        'listing_id' => $listing->id, 'url' => $url,
                    ]);
                }
            }
            $applyMap = fn (array $urls) => array_values(array_filter(
                array_map(fn ($u) => $map[$u] ?? null, $urls),
            ));
            $featuredOut = $applyMap($featuredIn);
            $photosOut = $applyMap($photosIn);
        } else {
            $featuredOut = $featuredIn;
            $photosOut = $photosIn;
        }

        DB::transaction(function () use ($listing, $data, $featuredOut, $photosOut) {
            $listing->featured_photo = $featuredOut;
            $listing->saveQuietly();

            if (array_key_exists('photos', $data)) {
                $property = $listing->property()->withTrashed()->first();
                if ($property) {
                    $property->photos = $photosOut;
                    $property->saveQuietly();
                }
            }
        });

        // Both saves above are ->saveQuietly() — neither model's 'updated'
        // hook fires, so the AgentCard cover photo needs an explicit purge.
        app(AgentCachePurger::class)->purgeAgent((int) $listing->agent_id);

        $listing->load(['property' => fn ($q) => $q->withTrashed()]);

        return response()->json([
            'message' => $redownload
                ? sprintf('Re-hosted %d photo(s)%s.', count($featuredOut) + count($photosOut), $failed ? ', '.count($failed).' failed' : '')
                : 'Photos saved.',
            'featured_photo' => $listing->featured_photo,
            'photos' => optional($listing->property)->photos,
            'failed' => $failed,
        ]);
    }

    /**
     * Listing Insights — province breakdown. Mirrors ProjectController::byProvince
     * but counts ALL listings (project + standalone) and uses listing-row counts.
     */
    /** Price Insights: average / median price and ₱ per sqm by province, city or barangay — see ListingPriceInsightsService. */
    public function insightsPrices(Request $request, ListingPriceInsightsService $insights): JsonResponse
    {
        return response()->json($insights->byPlace($this->insightsPriceParams($request) + [
            'level' => $request->query('level'),
            'category' => $request->query('category'),
            'type' => $request->query('type'),
            'sort_by' => $request->query('sort_by'),
            'limit' => $request->query('limit'),
            'with_unplaced' => $request->boolean('with_unplaced'),
        ], $this->resolveInsightsAgentScope($request)));
    }

    /** Agent Insights: every agent with listings created, live, closed and last activity. */
    public function insightsAgents(Request $request, AgentInsightsService $insights): JsonResponse
    {
        return response()->json($insights->agents($this->insightsAgentParams($request) + [
            'status' => $request->query('status'),
        ], $this->resolveInsightsAgentScope($request)));
    }

    /** The Agent Insights page's bento tiles. */
    public function insightsAgentsSummary(Request $request, AgentInsightsService $insights): JsonResponse
    {
        return response()->json($insights->summary($this->insightsAgentParams($request), $this->resolveInsightsAgentScope($request)));
    }

    /** Agent Insights: headcount + close rate by gender and age, for one agent status (default active). */
    public function insightsAgentsDemographics(Request $request, AgentInsightsService $insights): JsonResponse
    {
        $status = in_array($request->query('status'), ['all', ...AgentInsightsService::STATUSES], true) ? $request->query('status') : 'active';

        return response()->json($insights->demographics($this->insightsAgentParams($request), $this->resolveInsightsAgentScope($request), $status));
    }

    /** Agent Insights: distinct active agents per week or month. */
    public function insightsAgentsActivity(Request $request, AgentInsightsService $insights): JsonResponse
    {
        return response()->json($insights->activityTrend([
            'granularity' => $request->query('granularity') === 'month' ? 'month' : 'week',
        ], $this->resolveInsightsAgentScope($request)));
    }

    /** @return array{date_start: ?string, date_end: ?string} */
    private function insightsAgentParams(Request $request): array
    {
        $date = fn (string $k) => is_string($request->query($k)) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->query($k)) ? $request->query($k) : null;

        return ['date_start' => $date('date_start'), 'date_end' => $date('date_end')];
    }

    /**
     * Public listing page: the "Prices by Type" table for ONE type, subtype and category, in the listing's
     * city — falling back to its province, then nationwide, when the city has fewer than PRICE_CONTEXT_MIN
     * priced listings of that subtype (a two-listing "average" would mislead a buyer). Cached 6h per scope.
     */
    public function priceContext(Request $request, ListingPriceInsightsService $insights): JsonResponse
    {
        $data = $request->validate([
            'category' => 'required|string|in:'.implode(',', ListingPriceInsightsService::CATEGORIES),
            'type' => 'required|string|in:House,Condominium,Land,Commercial',
            'subtype' => 'nullable|string|max:100',
            'city_id' => 'nullable|integer',
            'province_id' => 'nullable|integer',
        ]);

        $scopes = array_filter([
            'city' => isset($data['city_id']) ? ['city_id' => (int) $data['city_id']] : null,
            'province' => isset($data['province_id']) ? ['province_id' => (int) $data['province_id']] : null,
        ]) + ['all' => []];

        $key = 'price-context:'.md5(json_encode([$data['category'], $data['type'], $data['subtype'] ?? null, $data['city_id'] ?? null, $data['province_id'] ?? null]));

        return response()->json(Cache::remember($key, now()->addHours(6), function () use ($insights, $scopes, $data) {
            foreach ($scopes as $level => $scope) {
                $type = $insights->byType($scope + ['category' => $data['category'], 'type' => $data['type'], 'subtype' => $data['subtype'] ?? null])['types'][0] ?? null;
                if ($type && ($type['listings'] >= self::PRICE_CONTEXT_MIN || $level === 'all')) {
                    return ['category' => $data['category'], 'scope' => $level, 'type' => self::trimPriceContext($type, ! empty($data['subtype']))];
                }
            }

            return ['category' => $data['category'], 'scope' => 'all', 'type' => null];
        }));
    }

    /**
     * Only what the public listing page draws — it ships inside every listing page's HTML, so every byte
     * counts: name, count, average price and ₱/sqm (rounded) per row; furnishing columns for homes only
     * (land and commercial are almost all "unfurnished"); no Subtype cut when the data is one subtype.
     */
    private static function trimPriceContext(array $type, bool $oneSubtype): array
    {
        $homes = in_array($type['name'], ['House', 'Condominium'], true);
        $row = fn (array $r) => [
            'name' => $r['name'],
            'listings' => $r['listings'],
            'avg_price' => $r['avg_price'] !== null ? (int) round($r['avg_price']) : null,
            'avg_ppsqm' => $r['avg_ppsqm'] !== null ? (int) round($r['avg_ppsqm']) : null,
        ];
        $withFurnishing = fn (array $r) => $row($r) + ($homes ? ['furnishing' => array_map($row, $r['furnishing'] ?? [])] : []);

        $views = array_values(array_filter($type['views'] ?? [], fn ($v) => ! ($oneSubtype && $v === 'subtypes')));
        $out = $withFurnishing($type) + ['views' => $views];
        foreach ($views as $v) {
            $out[$v] = array_map($withFurnishing, $type[$v] ?? []);
        }

        return $out;
    }

    /** Prices by Type (admin main dashboard): average price per type, subtype and furnishing. */
    public function insightsPricesByType(Request $request, ListingPriceInsightsService $insights): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);

        // `view=summary` is the Listing Insights page's version: median and middle half per type, for
        // sale and rent, inside a date window and place. Without it the answer is the admin
        // dashboard's, unchanged (it takes no dates).
        if ($request->query('view') === 'summary') {
            $filter = $this->insightsFilter($request);

            return $this->insightsCached('prices-by-type', $agentIds, $filter, fn () => $insights->typeSummary($filter, $agentIds));
        }

        return response()->json($insights->byType(['category' => $request->query('category')], $agentIds));
    }

    /** Price Insights drill-down: the priced listings behind one place row. */
    public function insightsPricesListings(Request $request, ListingPriceInsightsService $insights): JsonResponse
    {
        $params = $this->insightsPriceParams($request);
        // barangay_id=0 is the "No barangay set" bucket; insightsScopeParams would drop a 0.
        if ($request->query('barangay_id') === '0') {
            $params['barangay_id'] = 0;
        }

        return response()->json($insights->listings($params + [
            'category' => $request->query('category'),
            'type' => $request->query('type'),
            'limit' => $request->query('limit'),
        ], $this->resolveInsightsAgentScope($request)));
    }

    /** The Price Insights tile's numbers: median price and ₱/sqm for sale and for rent. */
    public function insightsPricesSummary(Request $request, ListingPriceInsightsService $insights): JsonResponse
    {
        return response()->json($insights->totals($this->insightsPriceParams($request), $this->resolveInsightsAgentScope($request)));
    }

    /** @return array<string, mixed> */
    private function insightsPriceParams(Request $request): array
    {
        [$island, $region, $barangayId] = $this->insightsScopeParams($request);
        $provinceId = $request->query('province_id');
        $cityId = $request->query('city_id');

        return [
            'date_start' => is_string($request->query('date_start')) ? $request->query('date_start') : null,
            'date_end' => is_string($request->query('date_end')) ? $request->query('date_end') : null,
            'province_id' => is_numeric($provinceId) ? (int) $provinceId : null,
            'city_id' => is_numeric($cityId) ? (int) $cityId : null,
            'island' => $island,
            'region' => $region,
            'barangay_id' => $barangayId,
        ];
    }

    public function insightsByProvince(Request $request, ListingByProvinceService $insights): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);

        // An unknown sort already fell through to the city-count order; naming it that keeps one
        // cache entry per real order instead of one per string a caller can think of.
        $sortBy = (string) $request->query('sort_by', 'city_count');
        if (! in_array($sortBy, ['listing_count', 'for_sale', 'for_rent', 'foreclosure', 'sold', 'rented', 'leased', 'province_name'], true)) {
            $sortBy = 'city_count';
        }
        $filter = $this->insightsFilter($request);

        return $this->insightsCached(
            'by-province',
            $agentIds,
            $filter,
            fn () => $insights->provinceBreakdown(
                $sortBy,
                $agentIds,
                $filter['date_start'],
                $filter['date_end'],
                $filter['province_id'],
                $filter['city_id'],
                $filter['island'],
                $filter['region'],
                $filter['barangay_id']
            ),
            [$sortBy],
        );
    }

    /**
     * Listing Insights — compact overview numbers for the section tiles
     * (totals, category/transaction splits, per-type, per-island, this-month).
     */
    public function insightsSummary(Request $request, ListingSummaryService $insights): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);
        $filter = $this->insightsFilter($request);

        return $this->insightsCached('summary', $agentIds, $filter, fn () => $insights->summary($filter, $agentIds));
    }

    /**
     * Listing Insights — "Created Listings" time series. Counts of listings
     * created per day/week/month bucket (Manila days), scoped by the same
     * date/location filters. `granularity=auto` picks days for a short window
     * and months for a long one; `fill=1` includes the empty buckets.
     */
    public function insightsCreated(Request $request, ListingCreatedService $insights): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);
        $filter = $this->insightsFilter($request);
        // Held to the real values before it can reach the cache key: any other string reads as
        // "day", and would otherwise mint a cache entry of its own.
        $granularity = (string) $request->query('granularity', 'day');
        $params = $filter + [
            'granularity' => in_array($granularity, ['day', 'week', 'month', 'auto'], true) ? $granularity : 'day',
            'fill' => $request->boolean('fill'),
        ];

        return $this->insightsCached(
            'created',
            $agentIds,
            $filter,
            fn () => $insights->createdTimeline($params, $agentIds),
            [$params['granularity'], $params['fill']],
        );
    }

    /**
     * Listing Insights — Quality: ATS status of every listing in the window and
     * how complete the active ones are (photos, description, map pin, area).
     */
    public function insightsQuality(Request $request, ListingQualityService $insights): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);
        $filter = $this->insightsFilter($request);

        return $this->insightsCached('quality', $agentIds, $filter, fn () => $insights->quality($filter, $agentIds));
    }

    /**
     * Listing Insights — Deals: sold / rented / leased counted by the day the
     * deal closed, the Executive Report's definition. See ListingDealsService.
     */
    public function insightsDeals(Request $request, ListingDealsService $insights): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);
        $filter = $this->insightsFilter($request);

        return $this->insightsCached('deals', $agentIds, $filter, fn () => $insights->deals($filter, $agentIds));
    }

    /**
     * Listing Insights — Demand: views, inquiries and saves inside the window
     * (dated by the event, on any listing in scope). See ListingDemandService.
     */
    public function insightsDemand(Request $request, ListingDemandService $insights): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);
        $filter = $this->insightsFilter($request);

        return $this->insightsCached('demand', $agentIds, $filter, fn () => $insights->demand($filter, $agentIds));
    }

    /**
     * The filter every Listing Insights dashboard endpoint takes: a window of
     * Manila days (`date_start`, `date_end` — either, both or neither; neither
     * is all time) and an optional province / city / island / region / barangay.
     * `date_basis` (`created` | `deal`) says what the window dates, for the
     * transaction views that offer both.
     *
     * Dates must be Y-m-d (a 422 otherwise, rather than the zero rows a
     * mangled day used to give). Place ids stay tolerant — a non-number is
     * "no filter" — because the older tabs send `province_id=all`.
     *
     * @return array{date_start: ?string, date_end: ?string, province_id: ?int, city_id: ?int, island: ?string, region: ?string, barangay_id: ?int, date_basis: string}
     */
    private function insightsFilter(Request $request): array
    {
        $validated = $request->validate([
            'date_start' => 'nullable|date_format:Y-m-d',
            'date_end' => 'nullable|date_format:Y-m-d',
            'date_basis' => 'nullable|in:created,deal',
        ]);
        [$island, $region, $barangayId] = $this->insightsScopeParams($request);
        $day = fn (string $key) => ($validated[$key] ?? '') !== '' ? (string) $validated[$key] : null;
        $id = fn (string $key) => is_numeric($request->query($key)) ? (int) $request->query($key) : null;

        return [
            'date_start' => $day('date_start'),
            'date_end' => $day('date_end'),
            'province_id' => $id('province_id'),
            'city_id' => $id('city_id'),
            'island' => $island,
            'region' => $region,
            'barangay_id' => $barangayId,
            'date_basis' => ($validated['date_basis'] ?? '') === 'deal' ? 'deal' : 'created',
        ];
    }

    /**
     * An insights payload from cache, built on a miss. Modelled on the
     * heatmap's: `Cache::flexible`, a fresh window then a stale tail that is
     * served while one request rebuilds.
     *
     * The key holds the endpoint, the SCOPE (admin, or the team leader's agent
     * footprint — derived from the signed-in user, never from the request, so a
     * leader can't read an admin's entry), the clamped window (a future end
     * shares the entry of today) and everything else that changes the answer.
     * A window that ended before today keeps for ten minutes then up to an
     * hour stale; one still running or all time, one minute then ten — audit,
     * ATS and deal status of old listings can still change.
     *
     * @param  array<string, mixed>  $filter  from insightsFilter()
     * @param  array<int, mixed>  $extra  anything else the payload depends on
     */
    private function insightsCached(string $endpoint, ?array $agentIds, array $filter, \Closure $build, array $extra = []): JsonResponse
    {
        $range = ReportRange::lenient($filter['date_start'] ?? null, $filter['date_end'] ?? null);

        // `date_basis` is left out on purpose: no cached endpoint reads it (Deals fixes its own), so
        // hashing it would only split one answer across entries. Callers must pass `$extra` already
        // normalised to the values the answer really depends on.
        $rest = sha1(json_encode([
            $filter['province_id'] ?? null, $filter['city_id'] ?? null, $filter['island'] ?? null,
            $filter['region'] ?? null, $filter['barangay_id'] ?? null, $extra,
        ]));
        $key = sprintf('insights:v1:%s:%s:%s:%s', $endpoint, $this->heatmapScopeKey($agentIds), $range?->key() ?? 'all', $rest);

        $computed = false;
        $payload = Cache::flexible(
            $key,
            $range !== null && ! $range->isCurrent() ? [600, 3600] : [60, 600],
            function () use ($build, $agentIds, &$computed) {
                $computed = true;

                return $build() + [
                    'scope' => $agentIds === null ? 'admin' : 'team',
                    'generated_at' => now()->toIso8601String(),
                ];
            },
        );

        return response()->json($payload)->header('X-Insights-Cache', $computed ? 'miss' : 'hit');
    }

    /**
     * Listing Insights — status breakdown. One row per properties.status with
     * category mix + top provinces.
     */
    public function insightsByStatus(Request $request, ListingByStatusService $insights): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);
        $sortBy = (string) $request->query('sort_by', 'priority');
        $dateStart = $request->query('date_start');
        $dateEnd = $request->query('date_end');
        [$island, $region, $barangayId] = $this->insightsScopeParams($request);

        return response()->json($insights->statusBreakdown(
            $sortBy,
            $agentIds,
            is_string($dateStart) ? $dateStart : null,
            is_string($dateEnd) ? $dateEnd : null,
            $request->query('province_id') !== null ? (int) $request->query('province_id') : null,
            $request->query('city_id') !== null ? (int) $request->query('city_id') : null,
            (string) $request->query('group_by', 'province'),
            $island,
            $region,
            $barangayId,
            // `deal` dates the window by when each deal closed, not when its listing was added.
            $request->query('date_basis') === 'deal' ? 'deal' : 'created'
        ));
    }

    /**
     * Listing Insights — property-type breakdown. One row per property type
     * with subtype children and per-category + per-transaction-status counts.
     */
    public function insightsByType(Request $request, ListingByTypeService $insights): JsonResponse
    {
        // Agent dashboard "my listings by type": ?self=1 always scopes to the
        // caller's OWN listings, regardless of admin/team-leader status (a
        // team leader's personal dashboard shows their own, not the team's).
        $self = $request->boolean('self');
        $agentIds = $self
            ? $this->ownAgentScope($request)
            : $this->resolveInsightsAgentScope($request);
        $filter = $this->insightsFilter($request);
        $build = fn () => $insights->typeBreakdown(
            $filter['date_start'],
            $filter['date_end'],
            $agentIds,
            $filter['city_id'],
            $filter['province_id'],
            $filter['island'],
            $filter['region'],
            $filter['barangay_id']
        );

        // An agent's own dashboard (?self=1) stays live and uncached.
        return $self
            ? response()->json($build())
            : $this->insightsCached('by-type', $agentIds, $filter, $build);
    }

    /**
     * Listing Insights — paginated listings for a single status. Used by the
     * "Listings by Status" drawer drill-down.
     */
    public function insightsListingsForStatus(Request $request, ListingByStatusService $insights, string $status): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);

        return response()->json($insights->listingsForStatus($status, [
            'page' => (int) $request->query('page', 1),
            'per_page' => (int) $request->query('per_page', 20),
            'category' => (string) $request->query('category', ''),
            'visibility' => (string) $request->query('visibility', ''),
            'province_id' => $request->query('province_id') !== null
                ? (int) $request->query('province_id')
                : null,
            'city_id' => $request->query('city_id') !== null
                ? (int) $request->query('city_id')
                : null,
            // Optional team drill-down (Audit Insights "Teams" toggle): restrict
            // the feed to the team's ACTIVE members.
            'team_id' => $request->query('team_id') !== null
                ? (int) $request->query('team_id')
                : null,
            'date_start' => $request->query('date_start'),
            'date_end' => $request->query('date_end'),
            // Honoured for the transaction statuses only (see ListingByStatusService::listingsForStatus()).
            'date_basis' => $request->query('date_basis') === 'deal' ? 'deal' : 'created',
            'island' => is_string($request->query('island')) ? $request->query('island') : null,
            'region' => is_string($request->query('region')) ? $request->query('region') : null,
            'barangay_id' => $request->query('barangay_id') !== null
                ? (int) $request->query('barangay_id')
                : null,
            'sort' => (string) $request->query('sort', ''),
            'dir' => (string) $request->query('dir', 'desc'),
        ], $agentIds));
    }

    /**
     * Listing Insights — paginated ATS listings for a single city. Powers the
     * "Listings by City" ATS drill-down drawer (each row carries its ats_status
     * + attachment URLs for the MediaLightbox).
     */
    public function insightsCityAtsListings(Request $request, ListingByCityService $insights, int $city): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);
        $dateStart = $request->query('date_start');
        $dateEnd = $request->query('date_end');

        return response()->json($insights->listingsForCity($city, [
            'page' => (int) $request->query('page', 1),
            'per_page' => (int) $request->query('per_page', 20),
            'province_id' => $request->query('province_id') !== null
                ? (int) $request->query('province_id')
                : null,
            'date_start' => is_string($dateStart) ? $dateStart : null,
            'date_end' => is_string($dateEnd) ? $dateEnd : null,
            'category' => (string) $request->query('category', ''),
            'status' => (string) $request->query('status', ''),
            'ats_status' => (string) $request->query('ats_status', ''),
            'attachment' => (string) $request->query('attachment', 'with'),
        ], $agentIds));
    }

    /**
     * Listing Insights — geo clusters for the shared hierarchical map. Returns
     * count-weighted centroid bubbles for the current drill level (island →
     * region → province → city → barangay), scoped by the same filters the
     * insight tabs use. Leader-accessible (same scope as the other insights).
     */
    public function insightsClusters(Request $request, ListingClusterService $insights): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);

        $filters = $request->validate([
            'date_start' => 'nullable|date',
            'date_end' => 'nullable|date',
            'island' => 'nullable|in:luzon,visayas,mindanao',
            'region' => 'nullable|string|max:40',
            'province_id' => 'nullable|integer',
            'city_id' => 'nullable|integer',
            'barangay_id' => 'nullable|integer',
            'level' => 'nullable|in:island,region,province,city,barangay',
            'min_lat' => 'nullable|numeric',
            'max_lat' => 'nullable|numeric',
            'min_lng' => 'nullable|numeric',
            'max_lng' => 'nullable|numeric',
        ]);

        // Drop an unknown region key rather than silently scoping to nothing.
        if (! empty($filters['region']) && ! in_array($filters['region'], RegionMap::REGIONS, true)) {
            unset($filters['region']);
        }

        return response()->json($insights->configure($filters, $agentIds)->clusters());
    }

    /**
     * Listings Heatmap — one row per province, per city or per barangay with
     * the counts the choropleth shades by. Same access rule as the other
     * insights endpoints: admin unscoped, team leader scoped to their team,
     * everyone else 403.
     *
     * The page polls this every 60 s, so the answer is served from a 55 s
     * `Cache::flexible` window with a 300 s stale tail: a poll that lands just
     * after expiry gets the slightly-old payload immediately and the refresh
     * happens behind it, instead of several admins all triggering the same
     * grouped scan at once. `generated_at` lives INSIDE the cached payload, so
     * the UI's "updated Ns ago" reports the age of the data rather than the age
     * of the HTTP response.
     *
     * An optional date_start / date_end (Y-m-d, both or neither) narrows every
     * number to the listings ADDED on those Asia/Manila calendar days that are
     * still on the site. A day after today is clamped to today, never refused,
     * and a range that ended before today is cached for TTL_PAST with an hour's
     * stale tail: only an edit to an old listing can move it.
     */
    public function insightsHeatmap(Request $request, ListingHeatmapService $heatmap): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);

        $validated = $request->validate([
            'level' => 'nullable|in:province,city,barangay',
            'province_id' => 'nullable|integer|exists:provinces,id',
            // The barangay tier is defined by its city: nationwide barangays
            // would be 42k rows nobody asked for, so the id is mandatory there
            // and meaningless above it.
            'city_id' => 'nullable|integer|exists:cities,id|required_if:level,barangay',
            ...$this->heatmapRangeRules('date_start', 'date_end'),
        ]);

        $level = in_array($validated['level'] ?? 'province', ListingHeatmapService::LEVELS, true)
            ? (string) ($validated['level'] ?? 'province')
            : 'province';

        // Scope is DERIVED from the level, never taken as it arrived: a stray
        // province_id at barangay level (or a stray city_id above it) would
        // otherwise fork the cache key into two entries holding one answer.
        $requestedProvinceId = $level !== 'barangay' && isset($validated['province_id'])
            ? (int) $validated['province_id']
            : null;
        $requestedCityId = $level === 'barangay' && isset($validated['city_id'])
            ? (int) $validated['city_id']
            : null;

        // Canonicalise BEFORE the key is built, or 82 and 83 (the same Samar)
        // each compute and cache their own copy of an identical answer. Same
        // hazard one level down: Catbalogan 3 and Catbalogan 5 are one town.
        $provinceId = $heatmap->canonicalProvinceId($requestedProvinceId);
        $cityId = $requestedCityId !== null ? $heatmap->canonicalCityId($requestedCityId) : null;

        // Clamped before the key is built too: "Oct 1 → Oct 31" asked on Oct 20
        // IS "Oct 1 → Oct 20", and the two must share one entry.
        $range = $this->heatmapRange($heatmap, $validated, 'date_start', 'date_end');

        // The payload carries boundaries_version and the has_boundary flags, so a
        // re-import or re-link has to invalidate the counts too — otherwise a
        // post-deploy check reads the pre-link numbers for the whole stale window
        // and the client never sees the version change that triggers its geometry
        // refetch.
        // v2 is a literal generation bump: the key gained a city slot when the
        // barangay tier landed, and an in-flight v1 entry must not alias onto
        // the new shape.
        // v3: the key gained a range slot, and the payload gained fields (prev_7d, sold/rented/leased, meta.range).
        $cacheKey = sprintf(
            'heatmap:counts:v3:%d:%s:%s:%s:%s:%s',
            $heatmap->boundariesVersion(),
            $level,
            $provinceId !== null ? (string) $provinceId : 'all',
            $cityId !== null ? (string) $cityId : 'all',
            $this->heatmapRangeSlot($range),
            $this->heatmapScopeKey($agentIds)
        );

        $computed = false;

        $payload = Cache::flexible(
            $cacheKey,
            $range !== null && $range['past']
                ? [ListingHeatmapService::TTL_PAST, 3600]
                : [ListingHeatmapService::TTL, 300],
            function () use ($heatmap, $level, $provinceId, $cityId, $agentIds, $range, $cacheKey, &$computed) {
                $computed = true;
                $result = $heatmap->heatmap($level, $provinceId, $agentIds, $cityId, $range);

                // The plan's budget is ~120 ms locally. A sustained breach is
                // the signal to precompute this into a table (plan section F),
                // so it has to be visible in the log before anyone guesses.
                if ((int) ($result['meta']['compute_ms'] ?? 0) > 750) {
                    Log::warning('Listings heatmap slow compute', [
                        'key' => $cacheKey,
                        'compute_ms' => $result['meta']['compute_ms'],
                        'areas' => $result['totals']['areas'] ?? null,
                        'range' => $range !== null ? $range['date_start'].'..'.$range['date_end'] : null,
                    ]);
                }

                return $result;
            }
        );

        // "stale" = served from the flexible tail rather than the fresh window.
        // Derived from the payload's own timestamp and its own ttl because
        // Cache::flexible does not report which branch answered (and a past
        // range's fresh window is TTL_PAST, not TTL).
        $age = time() - strtotime((string) ($payload['generated_at'] ?? 'now'));
        $payload['meta']['cached'] = ! $computed;
        $payload['meta']['stale'] = ! $computed && $age > (int) ($payload['ttl'] ?? ListingHeatmapService::TTL);

        // A fact about THIS request, not the payload: a clamped request and its
        // exact twin share one entry, and only one of them was clamped.
        if ($range !== null) {
            $payload['meta']['range']['clamped'] = $range['clamped'];
        }

        return response()->json($payload)
            ->header('X-Heatmap-Cache', $computed ? 'miss' : 'hit');
    }

    /**
     * Listings Heatmap — the details card's extra numbers for ONE area: how
     * many listings (equal to that area's row on the map), how many agents
     * list there, and the typical For Sale asking price and For Rent monthly
     * rent. See ListingHeatmapService::areaDetails() for what each one counts.
     *
     * Same access rule and same range rules as the counts endpoint. Asked once
     * per click and never polled, so it is cached for TTL_AREA under the
     * area's canonical ids: Samar 82 and 83 (or Lagtang 18 and 19) share one
     * entry, as they share one row.
     */
    public function insightsHeatmapArea(Request $request, ListingHeatmapService $heatmap): JsonResponse
    {
        $agentIds = $this->resolveInsightsAgentScope($request);

        $validated = $request->validate([
            'level' => 'required|in:province,city,barangay',
            'id' => 'required|integer|min:1',
            // The barangay rows are one city group's, so a barangay is named inside its city.
            'city_id' => 'required_if:level,barangay|nullable|integer',
            ...$this->heatmapRangeRules('date_start', 'date_end'),
            'category' => 'nullable|in:all,for_sale,for_rent,foreclosure',
        ]);

        $level = (string) $validated['level'];
        // Derived from the level, as on the counts endpoint: a stray city_id
        // above barangay level must not fork the key.
        $cityId = $level === 'barangay' ? $heatmap->canonicalCityId((int) $validated['city_id']) : null;
        $areaId = $heatmap->canonicalAreaId($level, (int) $validated['id'], $cityId);
        $range = $this->heatmapRange($heatmap, $validated, 'date_start', 'date_end');
        $category = ($validated['category'] ?? '') !== '' ? (string) $validated['category'] : 'all';

        $cacheKey = sprintf(
            'heatmap:area:v1:%d:%s:%d:%s:%s:%s:%s',
            $heatmap->boundariesVersion(),
            $level,
            $areaId,
            $cityId !== null ? (string) $cityId : '-',
            $this->heatmapRangeSlot($range),
            $category,
            $this->heatmapScopeKey($agentIds)
        );

        $payload = Cache::remember(
            $cacheKey,
            ListingHeatmapService::TTL_AREA,
            fn () => $heatmap->areaDetails($level, $areaId, $cityId, $agentIds, $range, $category)
        );

        return response()->json($payload);
    }

    /**
     * The heatmap's date range rules, for any pair of param names: Manila
     * calendar days (Y-m-d), inclusive, both or neither, none before
     * EARLIEST_DAY, an end before the start a 422. No upper bound on purpose: a
     * future day is clamped to today by resolveRange(), not refused. One
     * definition, so the counts, an area's details and the All Listings link
     * accept exactly the same ranges.
     *
     * @return array<string, string>
     */
    private function heatmapRangeRules(string $startKey, string $endKey): array
    {
        return [
            $startKey => 'nullable|required_with:'.$endKey.'|date_format:Y-m-d|after_or_equal:'.ListingHeatmapService::EARLIEST_DAY,
            $endKey => 'nullable|required_with:'.$startKey.'|date_format:Y-m-d|after_or_equal:'.$startKey,
        ];
    }

    /**
     * A validated range pair resolved (and clamped) the way the heatmap answers
     * for it; null = all time. '' is absent: the tests call the controller
     * directly, without ConvertEmptyStringsToNull.
     *
     * @return array{date_start: string, date_end: string, clamped: bool, past: bool}|null
     */
    private function heatmapRange(ListingHeatmapService $heatmap, array $validated, string $startKey, string $endKey): ?array
    {
        return $heatmap->resolveRange(
            ($validated[$startKey] ?? '') !== '' ? (string) $validated[$startKey] : null,
            ($validated[$endKey] ?? '') !== '' ? (string) $validated[$endKey] : null,
        );
    }

    /** A resolved range's cache-key slot: "20261001-20261031", or "all". */
    private function heatmapRangeSlot(?array $range): string
    {
        return $range !== null
            ? str_replace('-', '', $range['date_start']).'-'.str_replace('-', '', $range['date_end'])
            : 'all';
    }

    /** "admin", or "team:" + a hash of the sorted led agent ids — one key per footprint, not per leader. */
    private function heatmapScopeKey(?array $agentIds): string
    {
        if ($agentIds === null) {
            return 'admin';
        }

        $sorted = array_values(array_unique(array_map('intval', $agentIds)));
        sort($sorted);

        return 'team:'.md5(implode(',', $sorted));
    }

    /**
     * Listings Heatmap — the polygons the counts are painted onto, as a GeoJSON
     * FeatureCollection.
     *
     * Split from the counts endpoint because the two have opposite lifetimes:
     * counts change every minute, geometry changes only when someone re-imports
     * boundaries. The body is therefore cached for a day, carries an ETag, and
     * answers 304 to a conditional request — the live poll re-reads counts
     * while the ~1 MB of coordinates is fetched once per boundaries version.
     */
    public function insightsHeatmapBoundaries(Request $request, HeatmapBoundaryService $boundaries): Response
    {
        // Same gate as the counts endpoint; the return value is unused because
        // geometry is identical for every caller allowed to see it.
        $this->resolveInsightsAgentScope($request);

        $validated = $request->validate([
            'level' => 'nullable|in:province,city,barangay',
            'province_id' => 'nullable|integer|exists:provinces,id',
            // Same rule as the counts endpoint: one city's barangays or none.
            'city_id' => 'nullable|integer|exists:cities,id|required_if:level,barangay',
        ]);

        $level = in_array($validated['level'] ?? 'province', ListingHeatmapService::LEVELS, true)
            ? (string) ($validated['level'] ?? 'province')
            : 'province';

        // Derived from the level, not taken as sent — see the counts endpoint.
        // The service canonicalises both ids itself (the key is built there).
        $provinceId = $level !== 'barangay' && isset($validated['province_id'])
            ? (int) $validated['province_id']
            : null;
        $cityId = $level === 'barangay' && isset($validated['city_id'])
            ? (int) $validated['city_id']
            : null;

        $payload = $boundaries->payload($level, $provinceId, $cityId);

        $headers = [
            'Content-Type' => 'application/json',
            // private: this is admin-only data, so no shared proxy may keep it.
            'Cache-Control' => 'private, max-age=86400',
            'ETag' => $payload['etag'],
        ];

        if ($this->matchesEtag($request->header('If-None-Match'), $payload['etag'])) {
            return response('', 304, $headers);
        }

        return response($payload['json'], 200, $headers);
    }

    /**
     * Does an If-None-Match header claim the tag we are about to send?
     *
     * Handles the two shapes browsers actually send: a comma-separated list,
     * and a weak `W/"…"` prefix added by a compressing proxy. `*` matches
     * anything, per RFC 9110.
     */
    private function matchesEtag(?string $header, string $etag): bool
    {
        if ($header === null || trim($header) === '') {
            return false;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*') {
                return true;
            }
            if (str_starts_with($candidate, 'W/')) {
                $candidate = trim(substr($candidate, 2));
            }
            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * Listing Insights — "Top Listing Creators" for the admin rewards
     * dashboard. Ranks agents / teams / cities / office regions by listings
     * created in the range. Admin-only — deliberately NOT
     * resolveInsightsAgentScope (that admits team leaders; this tile is
     * platform-wide).
     */
    public function insightsTopCreators(Request $request, ListingTopCreatorsService $insights): JsonResponse
    {
        $user = $request->user();
        if (($user->role->name ?? null) !== 'admin') {
            abort(403);
        }

        // date_format:Y-m-d (not just 'date') — the service concatenates the
        // raw string into a datetime literal, so '06/30/2026'-style inputs
        // would silently compare as NULL and return zero rows.
        $validated = $request->validate([
            // group_by=listing is the agent drill-down: individual listings
            // (with address city/region) instead of a ranking.
            'group_by' => 'required|in:agent,team,city,office_region,listing',
            'date_start' => 'nullable|date_format:Y-m-d',
            'date_end' => 'nullable|date_format:Y-m-d',
            'limit' => 'nullable|integer',
            // Drill-downs: scope the ranking (and total_listings) to one city,
            // one team's active members, or one agent — the tile's "click a
            // city/team/agent" views.
            'province_id' => 'nullable|integer|min:1',
            'city_id' => 'nullable|integer|min:1',
            'team_id' => 'nullable|integer|min:1',
            'agent_id' => 'nullable|integer|min:1',
            // Quality gate: count only audit-passed (verified/fully_verified)
            // AND ATS-approved listings.
            'qualified' => 'nullable|boolean',
            // series=1: also return meta.daily (per-day totals) for the KPI sparklines.
            'series' => 'nullable|boolean',
        ]);

        $dateStart = $request->query('date_start');
        $dateEnd = $request->query('date_end');
        $limit = max(1, min(100, (int) ($validated['limit'] ?? 20)));
        $cityId = isset($validated['city_id']) ? (int) $validated['city_id'] : null;
        $provinceId = isset($validated['province_id']) ? (int) $validated['province_id'] : null;
        $teamId = isset($validated['team_id']) ? (int) $validated['team_id'] : null;
        $agentId = isset($validated['agent_id']) ? (int) $validated['agent_id'] : null;
        $compact = $request->boolean('compact');

        $build = fn () => $insights->topCreators(
            $validated['group_by'],
            is_string($dateStart) ? $dateStart : null,
            is_string($dateEnd) ? $dateEnd : null,
            $limit,
            $cityId,
            $teamId,
            $agentId,
            $request->boolean('qualified'),
            $request->boolean('series'),
            $provinceId,
            $compact
        );

        // The leaderboard page wants live numbers; the dashboard's compact top list is cached like its siblings.
        if (! $compact) {
            return response()->json($build());
        }

        return $this->insightsCached(
            'top-creators',
            null,
            ['date_start' => $dateStart, 'date_end' => $dateEnd, 'province_id' => $provinceId, 'city_id' => $cityId],
            $build,
            [$validated['group_by'], $limit, $teamId, $agentId, $request->boolean('qualified'), $request->boolean('series')],
        );
    }

    /**
     * Shared scope params for the insight tabs (island / region / barangay),
     * validated: island ∈ {luzon,visayas,mindanao}, region ∈ RegionMap::REGIONS.
     * Unknown values are dropped to null so they no-op instead of zeroing out.
     *
     * @return array{0: ?string, 1: ?string, 2: ?int}
     */
    private function insightsScopeParams(Request $request): array
    {
        $island = $request->query('island');
        $island = in_array($island, IslandMap::ISLANDS, true) ? $island : null;

        $region = $request->query('region');
        $region = in_array($region, RegionMap::REGIONS, true) ? $region : null;

        $barangayId = $request->query('barangay_id');
        $barangayId = is_numeric($barangayId) ? (int) $barangayId : null;

        return [$island, $region, $barangayId];
    }

    /**
     * Resolve who's allowed to call the insights endpoints + what agent scope
     * the service should apply. Admins → null (unscoped, see everything).
     * Team leaders → their led agent IDs (their team's footprint). Everyone
     * else → 403.
     */
    private function resolveInsightsAgentScope(Request $request): ?array
    {
        $user = $request->user();
        if (($user->role->name ?? null) === 'admin') {
            return null;
        }

        $ledAgentIds = app(TeamLeadershipService::class)->getLedAgentIds($user->id);
        if (empty($ledAgentIds)) {
            abort(403);
        }

        return $ledAgentIds;
    }

    /**
     * Scope insights to the caller's OWN agent listings (agents-table id).
     * Powers the agent dashboard's self-scoped "Properties by Type" — works
     * for any authenticated agent, including team leaders and impersonated
     * agents, who otherwise resolve to their whole team.
     */
    private function ownAgentScope(Request $request): array
    {
        $ownAgentId = Agent::where('user_id', $request->user()->id)->value('id');
        if (! $ownAgentId) {
            abort(403);
        }

        return [(int) $ownAgentId];
    }

    /**
     * Per-listing audit history feed. Returns every audit row written
     * against this listing (created/updated/audited/resubmitted/deleted),
     * newest first, so the audit modal can render a scrollable timeline
     * of remarks, checklist changes, verification flips, and edited fields.
     *
     * Visibility rules mirror updateVerification():
     *   - Admin → anything.
     *   - Secretary → listings whose agent is in their office region.
     *   - Team leader → only listings owned by anyone on their team.
     *   - Everyone else → 403.
     */
    public function activity(Request $request, Listing $listing)
    {
        $user = $request->user();
        $this->authorizeListingAudit($user, $listing);

        $perPage = max(1, min(100, (int) $request->input('per_page', 50)));

        $paginated = Audit::query()
            ->where('auditable_type', Listing::class)
            ->where('auditable_id', $listing->id)
            ->latest('id')
            ->paginate($perPage);

        // Strip noise (clicks/impressions/updated_at/seo_tags) and drop rows
        // whose only changes were those noise fields. Keeps the audit-modal
        // history focused on meaningful events.
        $rows = ActivityLogController::scrubRows(array_map(
            fn ($m) => $m->toArray(),
            $paginated->items()
        ));

        return response()->json([
            'data' => $rows,
            'current_page' => $paginated->currentPage(),
            'last_page' => $paginated->lastPage(),
            'per_page' => $paginated->perPage(),
            'total' => $paginated->total(),
            'from' => $paginated->firstItem(),
            'to' => $paginated->lastItem(),
        ]);
    }
}
