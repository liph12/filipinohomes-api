<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AdCampaignController;
use App\Http\Controllers\AdController;
use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\AdPlacementController;
use App\Http\Controllers\AdPreviewController;
use App\Http\Controllers\AdSectionController;
use App\Http\Controllers\AgentController;
use App\Http\Controllers\AgentReviewController;
use App\Http\Controllers\AmenityController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AppConfigController;
use App\Http\Controllers\AssumeSettingsController;
use App\Http\Controllers\AppVersionController;
use App\Http\Controllers\AiVisibilityController;
use App\Http\Controllers\AudienceInsightsController;
use App\Http\Controllers\ExternalListingController;
use App\Http\Controllers\PartnerFeedSettingsController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\BackgroundJobController;
use App\Http\Controllers\BlockedUserController;
use App\Http\Controllers\BlogCategoryController;
use App\Http\Controllers\BoundaryController;
use App\Http\Controllers\BuyerFormController;
use App\Http\Controllers\BriefLinkController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\CityController;
use App\Http\Controllers\CompanyEventController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\DeviceTokenController;
use App\Http\Controllers\EmailChangeController;
use App\Http\Controllers\FacilityAdminController;
use App\Http\Controllers\FacilityCandidateController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\FileUploadController;
use App\Http\Controllers\FullListingController;
use App\Http\Controllers\FurnishingController;
use App\Http\Controllers\GenerateDescriptionController;
use App\Http\Controllers\GifUploadController;
use App\Http\Controllers\GuestTokenController;
use App\Http\Controllers\HomesPhNewsController;
use App\Http\Controllers\ImageUploadController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\InquiryAnalyticsController;
use App\Http\Controllers\InquiryAiReplyController;
use App\Http\Controllers\UnansweredInquiryController;
use App\Http\Controllers\InquiryAutoApprovalController;
use App\Http\Controllers\InquiryController;
use App\Http\Controllers\ListingController;
use App\Http\Controllers\ZonalValueController;
use App\Http\Controllers\MagazineController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\MobileStatisticsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfficeController;
use App\Http\Controllers\OpenAIController;
use App\Http\Controllers\ProjectTaggingController;
use App\Http\Controllers\PageBuilderController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\PropertyAttributesController;
use App\Http\Controllers\PropertyController;
use App\Http\Controllers\PropertySubtypeController;
use App\Http\Controllers\PropertyTypeController;
use App\Http\Controllers\ProvinceController;
use App\Http\Controllers\PublicAdController;
use App\Http\Controllers\ReactionController;
use App\Http\Controllers\ReelController;
use App\Http\Controllers\RemovedPhotoUploadController;
use App\Http\Controllers\SeoCommandController;
use App\Http\Controllers\SeoInventoryController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\ListingImprovementController;
use App\Http\Controllers\ListingPriceController;
use App\Http\Controllers\TeamAgentController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VisitController;
use App\Http\Middleware\RoleMiddleware;
use App\Natcon\Http\Controllers\AdminController as NatconAdminController;
use App\Natcon\Http\Controllers\AnnouncementReactionController as NatconReactionController;
use App\Natcon\Http\Controllers\FormFieldController as NatconFormFieldController;
use App\Natcon\Http\Controllers\GalleryController as NatconGalleryController;
use App\Natcon\Http\Controllers\LandingController as NatconLandingController;
use App\Natcon\Http\Controllers\LiveChatController as NatconLiveChatController;
use App\Natcon\Http\Controllers\LiveEntryController as NatconLiveEntryController;
use App\Natcon\Http\Controllers\LiveReplayController as NatconLiveReplayController;
use App\Natcon\Http\Controllers\OrganizerController as NatconOrganizerController;
use App\Natcon\Http\Controllers\PhotographerGalleryController as NatconPhotographerController;
use App\Natcon\Http\Controllers\PublicAwardeeController as NatconPublicAwardeeController;
use App\Natcon\Http\Controllers\PublicController as NatconPublicController;
use App\Natcon\Http\Controllers\RaffleController as NatconRaffleController;
use App\Natcon\Http\Controllers\ServiceController as NatconServiceController;
use App\Natcon\Http\Controllers\SponsorCaptionController as NatconSponsorCaptionController;
use App\Natcon\Http\Controllers\VvipController;
use Illuminate\Support\Facades\Route;

Route::middleware('strip.tags')->group(function () {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('/login', [UserController::class, 'login']);
        Route::post('/auth/google', [GoogleAuthController::class, 'authenticate']);
        Route::post('/auth/dev-login', [UserController::class, 'devLogin']);
        Route::post('/auth-send-otp', [UserController::class, 'authWithOtp']);
        Route::post('/auth-request-verify-otp', [UserController::class, 'authRequestVerifyOtp']);
    });

    // FH One (the group's AI platform) reads FH only through here. Every call carries FH One's own key
    // (VerifyFhOneKey) and is limited per key (the 'fhone' limiter). Read-only.
    //   /filipinohomes/listings   every non-deleted listing, paginated
    //   /fh-one/v1/...            numbers from the AI Report's own code: catalog, value, breakdown, records, lookups
    Route::get('/filipinohomes/listings', [\App\Http\Controllers\FhoneListingController::class, 'index'])
        ->middleware(['verify.fhone', 'throttle:fhone']);

    Route::prefix('fh-one')->middleware(['verify.fhone', 'throttle:fhone'])->group(function () {
        Route::prefix('v1')->group(function () {
            Route::get('/health', \App\Http\Controllers\FhOne\HealthController::class);
            Route::get('/metrics', [\App\Http\Controllers\FhOne\MetricController::class, 'catalog']);
            // Before /metrics/{metric}, which would take "batch" for a metric.
            Route::get('/metrics/batch', [\App\Http\Controllers\FhOne\MetricController::class, 'batch']);
            Route::get('/metrics/{metric}', [\App\Http\Controllers\FhOne\MetricController::class, 'show'])
                ->where('metric', '[a-z0-9_.]+');
            Route::get('/metrics/{metric}/breakdown', [\App\Http\Controllers\FhOne\MetricController::class, 'breakdown'])
                ->where('metric', '[a-z0-9_.]+');
            Route::get('/metrics/{metric}/records', [\App\Http\Controllers\FhOne\MetricController::class, 'records'])
                ->where('metric', '[a-z0-9_.]+');
            Route::get('/lookup/{type}', [\App\Http\Controllers\FhOne\LookupController::class, 'index'])
                ->where('type', '[a-z]+');
            // Projects that have listings, searchable (?q=) and paged like /records.
            Route::get('/projects', [\App\Http\Controllers\FhOne\ProjectController::class, 'index']);
            // One of them by its website slug (or id), and its listings (paged, like /records).
            Route::get('/projects/{project}', [\App\Http\Controllers\FhOne\ProjectController::class, 'show'])
                ->where('project', '[a-z0-9-]+');
            Route::get('/projects/{project}/listings', [\App\Http\Controllers\FhOne\ProjectController::class, 'listings'])
                ->where('project', '[a-z0-9-]+');
        });
    });

    Route::middleware('throttle:api')->group(function () {
        // Issues a short-lived HMAC guest token for public API access
        Route::post('/guest-token', [GuestTokenController::class, 'issue']);
        // Separate token for the external partner /fh-agent endpoint (own secret).
        Route::post('/fh-agent/token', [GuestTokenController::class, 'issueFhAgent']);

        // The accept page of a team secretary invitation: the person is not signed in yet. Looking a link up never uses it
        // up (mail scanners open links); accepting does, once.
        Route::middleware('verify.guest.token')->group(function () {
            Route::post('/team-secretary-invites/lookup', [\App\Http\Controllers\TeamSecretaryInviteController::class, 'lookup'])
                ->middleware('throttle:30,1,team-secretary-lookup');
            Route::post('/team-secretary-invites/accept', [\App\Http\Controllers\TeamSecretaryInviteController::class, 'accept'])
                ->middleware('throttle:5,1,team-secretary-accept');
        });

        // External partner agent lookup by EMAIL — gated by its OWN token
        // (X-FH-Agent-Token), independent of the site-wide guest token.
        //   POST /api/fh-agent/token            → { token }
        //   GET  /api/fh-agent/{email}          (header: X-FH-Agent-Token)
        //   GET  /api/fh-agent/listings         every audited (fully verified /
        //                                       verified) public listing, paginated
        //   GET  /api/fh-agent/listings/match?email=&code=
        //                                       one listing, if the agent with that FH
        //                                       or LR email owns it (Leuterio Realty site)
        Route::middleware('verify.fh.agent.token')->group(function () {
            // Registered BEFORE {email}: that route matches any path ('.*'),
            // so it would otherwise swallow /fh-agent/listings.
            Route::get('/fh-agent/listings/match', [ExternalListingController::class, 'match']);
            Route::get('/fh-agent/listings', [ExternalListingController::class, 'index']);
            Route::get('/fh-agent/{email}', [AgentController::class, 'showByEmail'])->where('email', '.*');
        });

        // Leuterio Realty website writes — static shared secret in X-LR-Token (no public mint route,
        // unlike /fh-agent: anyone can get that token, so it only guards reads).
        //   GET   /api/lr/listings/match?email=&code=   the listing, if that FH / LR email owns it
        //                                               (no code: all that email's listings, paginated)
        //   PATCH /api/lr/listings/status   body: email, code, status[, status_change_date, status_remark]
        // Both are logged (lr_listing_events) for the admin "Used in LR" badges.
        Route::middleware('verify.lr.token')->group(function () {
            Route::get('/lr/listings/match', [ExternalListingController::class, 'lrMatch']);
            Route::patch('/lr/listings/status', [ExternalListingController::class, 'updateStatus']);
        });

        // Server-to-server reads for natcon-api-v2 (the registrations backend).
        // Static shared secret in X-FH-Service-Token — no public mint route,
        // unlike /fh-agent above; see VerifyServiceToken for why that pattern
        // was NOT copied for awardee PII. The service-token bypass in the api
        // limiter keeps roster syncs from tripping the 120/min per-IP ceiling.
        Route::middleware('verify.service.token')->group(function () {
            Route::get('/service/natcon/awardees', [NatconServiceController::class, 'awardees']);
        });

        Route::post('/inquiry', [UserController::class, 'sendInquiry']);
        Route::post('/contact-us', [UserController::class, 'sendContactUs']);
        // Public acquisition ping — visitor source tracking (once per session).
        Route::post('/track/visit', [VisitController::class, 'store']);
        // AI-assistant visibility: live fetches by ChatGPT-User & co. (server-to-server
        // from the web's proxy.ts, build-token gated) and clicks from an assistant.
        Route::post('/track/ai-fetch', [AiVisibilityController::class, 'storeFetch']);
        // Google Maps billing is off → the web switches the map provider to OpenStreetMap
        // (server-to-server, build-token gated in the controller).
        Route::post('/maps/fallback', [\App\Http\Controllers\MapSettingsController::class, 'fallback'])
            ->middleware('throttle:30,1');
        // …and back to Google once billing is on again (only after an automatic fallback).
        Route::post('/maps/restore', [\App\Http\Controllers\MapSettingsController::class, 'restore'])
            ->middleware('throttle:30,1');
        // One website server at a time may check Google's billing; its answer is saved for all of them.
        Route::post('/maps/status/claim', [\App\Http\Controllers\MapSettingsController::class, 'statusClaim'])
            ->middleware('throttle:60,1');
        Route::post('/maps/status', [\App\Http\Controllers\MapSettingsController::class, 'statusStore'])
            ->middleware('throttle:60,1');
        // Google Maps calls made by the website server (nearby scan, billing check): counted for System Settings.
        Route::post('/maps/usage', [\App\Http\Controllers\MapUsageIngestController::class, 'fromWeb'])
            ->middleware('throttle:120,1');
        Route::post('/track/ai-click', [AiVisibilityController::class, 'storeClick']);
        Route::get('/blogs', [PostController::class, 'index']);
        Route::get('/blog-categories', [BlogCategoryController::class, 'index']);
        Route::get('/blogs/{slug}', [BlogCategoryController::class, 'show']);
        Route::get('/posts/{slug}', [PostController::class, 'show']);
        Route::post('/posts/{slug}/view', [PostController::class, 'trackView']);
        Route::post('/posts/{slug}/impression', [PostController::class, 'trackImpression']);
        Route::get('/offices', [OfficeController::class, 'index']);
        Route::get('/projects/unassociated', [ProjectController::class, 'unassociatedProjects']);
        Route::get('/project/{slug}', [ProjectController::class, 'show'])->where('slug', '.*');
        Route::get('/project-list-with-listings', [ProjectController::class, 'projectsWithListings']);
        Route::get('/project-list-provinces', [ProjectController::class, 'projectProvinces']);
        Route::post('/project/{slug}/view', [ProjectController::class, 'trackView']);

        // Guest-token-protected public routes
        Route::middleware('verify.guest.token')->group(function () {
            // Which nearby-facilities provider is on (Google / OpenStreetMap) —
            // read by the frontend's /api/nearby-places route handler.
            Route::get('/maps/config', [\App\Http\Controllers\MapSettingsController::class, 'config']);
            // Google Maps calls made in the browser (map loads, address search, geocode, directions), batched.
            Route::post('/track/map-usage', [\App\Http\Controllers\MapUsageIngestController::class, 'fromBrowser'])
                ->middleware('throttle:120,1');
            // Centre + box of a picked barangay / city / province from our own boundary
            // shapes (by ID) — the location pickers use it instead of geocoding.
            Route::get('/locations/geo', \App\Http\Controllers\LocationGeoController::class);

            // Buyers & Sellers Link: a client's brief (no login; honeypot in the
            // controller, five per IP per ten minutes here), a seller's property
            // photos sent ahead of it (up to ten a brief, so forty covers a few
            // retries), and the city search the brief's area picker uses. The
            // throttle names matter: without one, every throttled route shares
            // one counter per IP, and ten photo uploads would use up the brief's
            // five sends before the owner ever pressed Send.
            Route::post('/brief-links/{code}/briefs', [BriefLinkController::class, 'store'])
                ->where('code', '[a-z0-9]{8}')
                ->middleware('throttle:5,10,briefs');
            Route::post('/brief-links/{code}/photos', [BriefLinkController::class, 'uploadPhoto'])
                ->where('code', '[a-z0-9]{8}')
                ->middleware('throttle:40,10,brief-photos');
            // The website's /sell page: the owner picked an agent in their city, so open (and the first time,
            // make) that agent's Sellers Link. Its own counter, so trying a few agents never uses up the brief's.
            Route::post('/brief-links/for-agent/{agent}', [BriefLinkController::class, 'forAgent'])
                ->whereNumber('agent')
                ->middleware('throttle:30,10,sellers-link');
            // The Sellers Link's project picker (a condominium's project, as on the create-listing form): the
            // same list of projects the agents' form reads, which the public project pages already show.
            Route::get('/briefs/projects', [ProjectController::class, 'index']);
            // The location step of the listing form, which the Sellers Link's owner fills in without signing in:
            // the province / city / barangay (ours, by ID) and street a map pin is in, and barangays by name, each
            // with its city and province. One OpenStreetMap lookup per new pin, so it is rate limited; the limits
            // are named because nobody is signed in here and an unnamed one shares its counter per IP with every
            // other route.
            Route::get('/locations/at', \App\Http\Controllers\PinPlaceController::class)
                ->middleware('throttle:30,1,pin-place');
            Route::get('/locations/barangays', \App\Http\Controllers\BarangaySearchController::class)
                ->middleware('throttle:120,1,barangay-search');
            Route::get('/cities/search', [CityController::class, 'search']);
            Route::get('/search-by-location', [ListingController::class, 'listingsByLocation']);
            Route::get('/group-by-location', [ListingController::class, 'listingsByLocationAll']);
            Route::get('/group-by-city', [ListingController::class, 'listingByCityAll']);
            Route::get('/listings/featured', [ListingController::class, 'featured']);
            // Listings needing audit, role-scoped in the controller (admin = all,
            // team leader = their team's listings). Authed via auth:sanctum, but
            // registered here — before `/listings/{slug}` — so the literal
            // "audit-queue" segment is never bound as a {slug} and 404'd by show().
            Route::get('/listings/audit-queue', [ListingController::class, 'auditFeed'])->middleware(['auth:sanctum', 'agent.active']);
            // Before `/listings/{slug}`, or "price-context" would bind as a slug.
            Route::get('/listings/price-context', [ListingController::class, 'priceContext']);
            // BIR zonal values for a listing's barangay (zonalvalue.ph partner API, key server-side, cached a day).
            // The 'zonal' limiter is 60 a minute per visitor; the website's own server renders aren't counted.
            Route::get('/zonal/summary', [ZonalValueController::class, 'summary'])->middleware('throttle:zonal');
            // The same for one listing: its class, area, matched street record and the rates to pick from.
            Route::get('/zonal/listing/{listing}', [ZonalValueController::class, 'listing'])->whereNumber('listing')->middleware('throttle:zonal');
            // The city and barangay location pages' block: the place's range, its rank and the city's highest and lowest barangays.
            Route::get('/zonal/place', [ZonalValueController::class, 'place'])->middleware('throttle:zonal');
            Route::get('/listings/{slug}', [ListingController::class, 'show']);
            // The public listing page was opened — each visitor's own view, with where they came from.
            Route::post('/listings/{id}/view', \App\Http\Controllers\ListingViewController::class)->whereNumber('id');
            Route::get('/listings', [ListingController::class, 'index']);
            Route::get('/categories', [CategoryController::class, 'index']);
            Route::get('/property_types', [PropertyTypeController::class, 'index']);
            Route::get('/property_subtypes', [PropertySubtypeController::class, 'index']);
            Route::get('/furnishings', [FurnishingController::class, 'index']);
            Route::get('/amenities', [AmenityController::class, 'index']);
            Route::get('agents', [AgentController::class, 'index']);
            // Must come BEFORE `agents/{id}` so it doesn't bind
            // "online-ids" as the {id} param.
            Route::get('agents/online-ids', [AgentController::class, 'onlineAgentIds']);
            Route::get('agents/filter-options', [AgentController::class, 'filterOptions']);
            Route::get('agents/deleted', [AgentController::class, 'deletedAgents'])->middleware(['auth:sanctum', 'agent.active']);
            Route::get('agents/{id}', [AgentController::class, 'show']);
            // The public agent profile was opened — counted once per visitor per day for the agent's dashboard.
            Route::post('agents/{id}/view', \App\Http\Controllers\AgentViewController::class)->whereNumber('id');
            // A tap on the agent's card in the directory or on a contact button of their profile: "Clicks", apart from the views.
            Route::post('agents/{id}/click', [\App\Http\Controllers\AgentViewController::class, 'click'])->whereNumber('id');

            Route::get('/resolve-properties-keywords', [ListingController::class, 'resolveByKeywordsAndSlug']);
        });
        Route::post('/openai/stream-reply', [OpenAIController::class, 'streamChat']);
        // ASA-GPT "Ask the agent" / "Book a viewing" — a lead for the listing's agent with the chat attached.
        Route::post('/openai/lead', [OpenAIController::class, 'lead'])->middleware('throttle:10,1');
        // "Forget my preferences" — clears the remembered buyer profile (category, type, area, budget).
        Route::post('/openai/clear-profile', [OpenAIController::class, 'clearProfile']);
        Route::post('/openai/search-listings', [OpenAIController::class, 'searchListings']);
        Route::post('/openai/search-agents', [OpenAIController::class, 'searchAgents']);
        Route::post('/openai/stream-message', [OpenAIController::class, 'streamMessageRequest']);
        Route::get('/openai/daily-limit', [OpenAIController::class, 'getDailyLimit']);
        Route::get('/openai/daily-limit-create', [OpenAIController::class, 'getDailyLimitCreate']);
        Route::get('/openai/daily-limit-create-text', [OpenAIController::class, 'getDailyLimitCreateText']);
        Route::get('/openai/cached-messages', [OpenAIController::class, 'getCachedMessages']);
        Route::post('/openai/clear-cached-messages', [OpenAIController::class, 'clearCachedMessages']);
        Route::get('/provinces', [ProvinceController::class, 'index']);
        Route::get('/provinces/{province}/cities', [ProvinceController::class, 'cities']);
        // Every city with its province, for a city dropdown that needs no province first (the magazine form).
        Route::get('/cities', [CityController::class, 'index']);
        Route::get('/cities/{city}/barangays', [CityController::class, 'barangays']);
        Route::get('/maintenance-status', [MaintenanceController::class, 'status']);
        // Mobile bootstrap config (maintenance + forced-update) and the public
        // app-downloads listing. Both must be reachable pre-login.
        Route::get('/app-config', [AppConfigController::class, 'show']);
        // The rates every "For Assume" estimate is priced with. Public so the
        // listing wizard's live preview matches what the server will publish.
        Route::get('/assume-config', [AssumeSettingsController::class, 'config']);
        Route::get('/app-versions', [AppVersionController::class, 'index']);
        // Top 10 certificate templates (agent / team) — read by every certificate drawn in the browser,
        // including the Top 10 certificates on agents' public websites. Layout + image URLs only.
        Route::get('/certificate-templates', [\App\Http\Controllers\CertificateTemplateController::class, 'show']);
        // The events shown on one agent's page (the site's /website/{slug} section). Registered before the two routes below that
        // would swallow it: a page whose slug is "agent" asks /page/agents/agent/events, which is not an agent id. Token-less,
        // like the page itself.
        Route::get('/page/agents/{slug}/events', [CompanyEventController::class, 'agentPageIndex'])
            ->where('slug', '[A-Za-z0-9][A-Za-z0-9_-]*');
        Route::get('/page/agents/check-slug', [PageBuilderController::class, 'checkSlug']);
        Route::get('/page/agents/agent/{agentId}', [PageBuilderController::class, 'showByAgent']);
        Route::get('/page/agents/deleted', [PageBuilderController::class, 'deleted'])
            ->middleware(['auth:sanctum', 'agent.active']);
        Route::get('/page/agents/{slug}', [PageBuilderController::class, 'show']);
        Route::get('/page/agents', [PageBuilderController::class, 'index']);
        // PageBuilder public tracking
        Route::post('/page/agents/{slug}/impression', [PageBuilderController::class, 'trackImpression']);
        Route::post('/page/agents/{slug}/click', [PageBuilderController::class, 'trackClick']);
        // Buyer Form (Open House): public fetch by share slug for the client registration page
        Route::get('/buyer-forms/{slug}', [BuyerFormController::class, 'show']);
        // Buyers & Sellers Link: the brief definitions and an agent's link for the
        // public /buy-with/{slug} and /sell-with/{slug} pages, which the site
        // renders server-side without a token.
        Route::get('/briefs/questions', [BriefLinkController::class, 'questions']);
        Route::get('/brief-links/{slug}', [BriefLinkController::class, 'show'])
            ->where('slug', '[a-z0-9-]+');

        // Company events' PUBLIC pages (/events, /events/{slug} on the site):
        // facts, photos and the seat count — never the sign-ups. Token-less
        // like buyer-forms/{slug}, for the same two consumers: SSR and
        // Googlebot. The form's POST is in the guest-token group below.
        Route::get('/events', [CompanyEventController::class, 'publicIndex']);
        Route::get('/events/{slug}', [CompanyEventController::class, 'publicShow'])
            ->where('slug', '[a-z0-9-]+');

        // ── NATCON 2026 awardee photo confirmation ──────────────────────────
        // Reached from a link in the invite email. Identity comes from the
        // per-recipient signed token in `t`, NOT from the ?email= in the URL
        // (that's decorative, so the page can paint a name before this call
        // returns — mail clients mangle query strings, and matching on it would
        // turn cosmetic damage into a false 404).
        //
        // ⚠️ None of these may answer 401: the frontend axios interceptor treats
        //    a message-keyed 401 as a dead session and clears the user's login.
        //    Link problems are 404/410, validation is 422.
        // ⚠️ Nothing here mutates on GET. Outlook SafeLinks and friends fetch
        //    every URL in an email within seconds of delivery, so a GET "retain"
        //    would mark hundreds of people as responded before a human saw it.
        // Event facts only — name, dates, venue, deadline. No PII, so it sits
        // outside the guest-token group alongside the other genuinely public
        // reference endpoints (provinces, app-config, buyer-forms/{slug}). The
        // /natcon landing page fetches this during SSR.
        Route::get('/natcon/event', [NatconPublicController::class, 'event']);
        // The live-stream switch alone, for the public bar's red dot (polled through the frontend's own proxy).
        Route::get('/natcon/live', [NatconPublicController::class, 'live']);

        // The rest of the landing page's content, outside the token group for the
        // SAME reason /natcon/event is: the page is server-rendered and
        // indexable. SSR carries no guest token and neither does Googlebot, so
        // putting these behind verify.guest.token would 401 the only two
        // consumers they exist for.
        //
        // `recaps` is declared before `{year}` so the literal segment is never
        // bound as a year.
        Route::get('/natcon/recaps', [NatconLandingController::class, 'recaps']);

        /*
         * The published awardee roster — open, paginated, filterable.
         *
         * A whitelist of what the printed materials already say: name, team,
         * province, award. No email, no phone, no sales figure, no registration
         * answers, no attendance — see the controller's docblock, which is the
         * decision record for that. `include=photo` adds the photo, off by
         * default on purpose.
         *
         * Declared before /natcon/{year} so "awardees" is never bound as a year.
         * Throttled: it is the only endpoint here that returns a list of people,
         * and the cache in the controller is what keeps a scripted caller off
         * api2's worker pool.
         */
        Route::get('/natcon/awardees', [NatconPublicAwardeeController::class, 'index'])
            ->middleware('throttle:60,1');
        Route::get('/natcon/{year}/announcements', [NatconLandingController::class, 'announcements'])
            ->whereNumber('year');
        Route::get('/natcon/{year}/sponsors', [NatconLandingController::class, 'sponsors'])
            ->whereNumber('year');
        Route::get('/natcon/{year}/organizers', [NatconOrganizerController::class, 'index'])
            ->whereNumber('year');
        Route::get('/natcon/{year}/gallery', [NatconGalleryController::class, 'gallery'])
            ->whereNumber('year');
        // A few live photos by id — the awardee studio's reload path (ids kept in its URL).
        Route::get('/natcon/{year}/gallery/photos', [NatconGalleryController::class, 'galleryPhotosByIds'])
            ->whereNumber('year');
        // Frames a photo in one convention album can wear — the public
        // /natcon/gallery opens a photo straight into the poster / frame /
        // reel studio, so this is token-less like the gallery read itself.
        // The convention's own frames (no album) — the public /natcon/frame
        // page offers them as a picker.
        Route::get('/natcon/{year}/gallery/frames', [NatconGalleryController::class, 'publicEventFrames'])
            ->whereNumber('year');
        Route::get('/natcon/{year}/gallery/albums/{album}/frames', [NatconGalleryController::class, 'publicNatconAlbumFrames'])
            ->whereNumber('year')
            ->whereNumber('album');
        // The convention gallery's album tree: the year's top-level albums
        // (empty ones included — an event day exists before its photos land)
        // and then one album by slug, for /natcon/gallery/{slug}/{sub-slug}.
        Route::get('/natcon/{year}/gallery/albums', [NatconGalleryController::class, 'natconAlbums'])
            ->whereNumber('year');
        // Which conventions have a public gallery, for the year switcher. No
        // {year} — it IS the list of years, and it must answer before the page
        // knows which one it is showing.
        Route::get('/natcon/gallery/years', [NatconGalleryController::class, 'natconGalleryYears']);
        // ⚠️ No {year} here, on purpose — see natconAlbum(): a slug already
        //    names exactly one album, and keying by year would break every
        //    shared link the day the active convention rolls over. The literal
        //    "gallery" can never be mistaken for the year segment above
        //    because that one is whereNumber()'d.
        Route::get('/natcon/gallery/albums/{slug}', [NatconGalleryController::class, 'natconAlbum'])
            ->where('slug', '[a-z0-9-]+');
        // PUBLIC photo albums (/albums, /albums/{slug} on the site) — gallery
        // rows with no convention. Same token-less reasoning as the NATCON
        // reads above: SSR and Googlebot are the consumers.
        Route::get('/albums', [NatconGalleryController::class, 'publicAlbums']);
        Route::get('/albums/{slug}', [NatconGalleryController::class, 'publicAlbum'])
            ->where('slug', '[a-z0-9-]+');
        // Decorative frames a visitor can lay over an album's photos —
        // token-less like the reads above (the frame picker is public UI).
        Route::get('/albums/{slug}/frames', [NatconGalleryController::class, 'publicAlbumFrames'])
            ->where('slug', '[a-z0-9-]+');
        // Reaction TALLIES, outside the token group for the same reason as the
        // feed: the caller is the frontend's caching proxy, which runs
        // server-side and carries no guest token. Counts only — no visitor is
        // identifiable in the response, because that response is shared.
        Route::get('/natcon/{year}/reactions', [NatconReactionController::class, 'index'])
            ->whereNumber('year');

        // Everything token-bound goes behind verify.guest.token. That is a bot
        // speed bump, not a security control — POST /api/guest-token is itself
        // public — but it's free, since the frontend axios instance attaches the
        // header automatically. The real control is the per-recipient token.
        Route::middleware('verify.guest.token')->group(function () {
            Route::get('/natcon/profile', [NatconPublicController::class, 'profile']);
            Route::post('/natcon/respond', [NatconPublicController::class, 'respond'])
                ->middleware('throttle:20,1');
            Route::post('/natcon/photo', [NatconPublicController::class, 'photo'])
                ->middleware('throttle:natcon-upload');
            // Removing a photo to free a slot. Cheaper than an upload, so it takes
            // the ordinary limit rather than the upload throttle — but it still
            // writes, so it is not on the profile read's budget either.
            Route::delete('/natcon/photo', [NatconPublicController::class, 'deletePhoto'])
                ->middleware('throttle:20,1');
            // Which of the photos already on file they are keeping. Declarative:
            // the body is the whole set, not a delta.
            Route::post('/natcon/photos/keep', [NatconPublicController::class, 'keepPhotos'])
                ->middleware('throttle:20,1');

            Route::post('/natcon/form', [NatconPublicController::class, 'form'])
                ->middleware('throttle:20,1');
            // Deliberately a useless oracle — same body either way. Tight limit
            // because it's the one endpoint keyed by email rather than by token.
            Route::post('/natcon/resend-link', [NatconPublicController::class, 'resendLink'])
                ->middleware('throttle:3,60');

            // Reacting to an announcement. Anonymous — the actor is the browser's
            // persistent visitor id, not a login — so the guest token is the only
            // bot speed bump available and the throttle does the real work.
            Route::post('/natcon/announcements/{announcement}/reactions',
                [NatconReactionController::class, 'store'])
                ->middleware('throttle:natcon-react');

            // "Join the raffle" from the live page — the viewer's own name/email/phone (no platform gives us those).
            Route::post('/natcon/live/join', [NatconLiveEntryController::class, 'store'])
                ->middleware('throttle:10,1');
            Route::get('/natcon/live/join/status', [NatconLiveEntryController::class, 'status'])
                ->middleware('throttle:30,1');
            Route::get('/natcon/live/contest', [NatconLiveEntryController::class, 'contest'])
                ->middleware('throttle:60,1');
            Route::get('/natcon/live/join/status', [NatconLiveEntryController::class, 'status'])
                ->middleware('throttle:30,1');

            // "Find my photos" on /albums — selfies in, live public-album
            // photos out. Each hit is up to 5 Rekognition calls, so a tight
            // per-IP throttle on top of the guest token.
            Route::post('/albums/face-search', [NatconGalleryController::class, 'publicFaceSearch'])
                ->middleware('throttle:10,1');

            // "Find my photos" on /natcon/gallery — the same probe over ONE
            // convention's collection, live photos only. Same cost profile as
            // the albums search above, so the same throttle.
            Route::post('/natcon/{year}/gallery/face-search', [NatconGalleryController::class, 'publicNatconFaceSearch'])
                ->whereNumber('year')
                ->middleware('throttle:10,1');

            // Sign up on a company event's public page — name, mobile, email,
            // address, a note. One seat per mobile number; refusals are 422
            // sentences the form shows as-is. Tight per-IP throttle: it writes.
            Route::post('/events/{slug}/register', [CompanyEventController::class, 'register'])
                ->where('slug', '[a-z0-9-]+')
                ->middleware('throttle:10,1');

            // ── Photographer upload invites ─────────────────────────────────
            // Hired photographers upload event photos through a tokenized
            // link (t) minted from the admin Gallery tab — no account. Same
            // contract as the awardee routes above: link problems are 404/410,
            // validation 422, NEVER 401, and no GET mutates (SafeLinks). The
            // literal 'upload-invite' segment can't collide with /natcon/{year}
            // — that route is whereNumber'd.
            Route::get('/natcon/upload-invite', [NatconPhotographerController::class, 'state']);
            Route::post('/natcon/upload-invite/albums', [NatconPhotographerController::class, 'storeAlbum'])
                ->middleware('throttle:60,1');
            Route::patch('/natcon/upload-invite/albums/{album}', [NatconPhotographerController::class, 'updateAlbum'])
                ->middleware('throttle:60,1');
            // Sized for throughput, not suspicion — hundreds of files per
            // session is the NORMAL case on event day.
            Route::post('/natcon/upload-invite/photos', [NatconPhotographerController::class, 'storePhoto'])
                ->middleware('throttle:gallery-invite-upload');
            Route::patch('/natcon/upload-invite/photos/{photo}', [NatconPhotographerController::class, 'updatePhoto'])
                ->middleware('throttle:60,1');
            Route::delete('/natcon/upload-invite/photos/{photo}', [NatconPhotographerController::class, 'destroyPhoto'])
                ->middleware('throttle:60,1');
            // Cull a selection in one go — event day produces hundreds of
            // near-identical frames. POST because a DELETE carrying a body of
            // ids is not reliably forwarded. Registered after /{photo} is
            // harmless: 'bulk-delete' is a POST and /{photo} is a DELETE.
            Route::post('/natcon/upload-invite/photos/bulk-delete', [NatconPhotographerController::class, 'bulkDestroyPhotos'])
                ->middleware('throttle:60,1');
            // Hide or show a selection in one go (same scope as the single update).
            Route::post('/natcon/upload-invite/photos/bulk-visibility', [NatconPhotographerController::class, 'bulkSetVisibility'])
                ->middleware('throttle:60,1');
            // Drag-to-reorder within one album: the album's photos in the order given.
            Route::post('/natcon/upload-invite/photos/reorder', [NatconPhotographerController::class, 'reorderPhotos'])
                ->middleware('throttle:60,1');
        });
        Route::get('/offices/{slug}', [OfficeController::class, 'show']);
        Route::get('/__dev__/__admins__', [AgentController::class, 'admins']);

        // Lightweight sitemap endpoints
        Route::get('sitemap/listings', [SitemapController::class, 'listings']);
        Route::get('sitemap/agents', [SitemapController::class, 'agents']);
        Route::get('sitemap/blogs', [SitemapController::class, 'blogs']);
        Route::get('sitemap/listing-images', [SitemapController::class, 'listingImages']);
        Route::get('sitemap/blog-images', [SitemapController::class, 'blogImages']);
        Route::get('sitemap/agent-images', [SitemapController::class, 'agentImages']);
        Route::get('sitemap/search-locations', [ListingController::class, 'sitemapSearchLocations']);
        Route::get('sitemap/location-counts', [SitemapController::class, 'locationCounts']);
        Route::get('sitemap/modifier-thresholds', [SitemapController::class, 'modifierThresholds']);
        Route::get('sitemap/query-counts', [SitemapController::class, 'queryCounts']);
        Route::get('sitemap/facility-counts', [SitemapController::class, 'facilityCounts']);
        Route::get('sitemap/barangay-counts', [SitemapController::class, 'barangayCounts']);
        Route::get('sitemap/market-stats', [SitemapController::class, 'marketStats']);
        Route::get('sitemap/market-stats-history', [SitemapController::class, 'marketStatsHistory']);
        Route::get('facilities', [SitemapController::class, 'facilities']);

        // Public HomesPhNews proxy (server-side X-Site-Key, avoids CORS for browsers)
        Route::get('news', [HomesPhNewsController::class, 'index']);
        Route::get('news/{identifier}', [HomesPhNewsController::class, 'show']);
        Route::post('news/{identifier}/impression', [HomesPhNewsController::class, 'trackImpression']);
        Route::post('news/{identifier}/click', [HomesPhNewsController::class, 'trackClick']);

        // Editors as well as admins: refreshing a news article's cache after
        // an upstream edit is editorial housekeeping, not the send machinery.
        Route::post('news/{identifier}/purge-cache', [HomesPhNewsController::class, 'purgeCache'])
            ->middleware(['auth:sanctum', RoleMiddleware::class.':admin,editor']);

        // Public magazine routes
        Route::get('magazines', [MagazineController::class, 'index']);
        Route::get('magazines/years', [MagazineController::class, 'years']);
        Route::get('magazines/cities', [MagazineController::class, 'cities']);
        Route::get('magazines/{magazine}', [MagazineController::class, 'show']);
        Route::get('magazines/{magazine}/pdf', [MagazineController::class, 'streamPdf']);

        // Public ad routes
        Route::get('/ads/section/{key}', [PublicAdController::class, 'show']);
        Route::post('/ads/{id}/impression', [PublicAdController::class, 'trackImpression']);
        Route::post('/ads/{id}/click', [PublicAdController::class, 'trackClick']);

        Route::middleware(['auth:sanctum', 'agent.active'])->group(function () {
            // A team leader's secretaries (the leader's own page; an admin may use the same calls for any team).
            Route::get('/team-secretaries', [\App\Http\Controllers\TeamSecretaryController::class, 'index']);
            Route::get('/team-secretaries/activity', [\App\Http\Controllers\TeamSecretaryController::class, 'activity']);
            Route::post('/team-secretaries', [\App\Http\Controllers\TeamSecretaryController::class, 'store'])
                ->middleware('throttle:10,60,team-secretary-invite');
            Route::post('/team-secretaries/{id}/resend', [\App\Http\Controllers\TeamSecretaryController::class, 'resend'])
                ->middleware('throttle:10,60,team-secretary-resend')->whereNumber('id');
            Route::post('/team-secretaries/{id}/cancel', [\App\Http\Controllers\TeamSecretaryController::class, 'cancel'])->whereNumber('id');
            Route::post('/team-secretaries/{id}/remove', [\App\Http\Controllers\TeamSecretaryController::class, 'remove'])->whereNumber('id');
            Route::get('/client-logins', [UserController::class, 'getClients']);
            Route::get('/authenticate', [UserController::class, 'authenticate']);

            // A deactivated agent asks an admin to switch the account back on.
            // Both paths are in EnsureAgentActive::ALLOWED — the agent is blocked.
            Route::get('/agent/reactivation-request', [\App\Http\Controllers\ReactivationRequestController::class, 'mine']);
            Route::post('/agent/reactivation-request', [\App\Http\Controllers\ReactivationRequestController::class, 'store']);

            // Connecting a person's Claude to their account: whether they can, the page that asks them to
            // confirm (the answer to Claude's sign-in request), and the connections they hold. docs/mcp.md.
            // Never a 401 for a sign-in that is wrong: the website signs a person out on one.
            // The listings Claude prepared for this person, to finish in the create form (docs/mcp.md, "Prepared
            // listings"). Never a 401 for one that is missing or over: the website signs a person out on one.
            Route::get('/listing-drafts', [\App\Http\Controllers\ListingDraftController::class, 'index']);
            Route::get('/listing-drafts/{id}', [\App\Http\Controllers\ListingDraftController::class, 'show'])->where('id', '[A-Za-z]{32}');
            Route::delete('/listing-drafts/{id}', [\App\Http\Controllers\ListingDraftController::class, 'destroy'])->where('id', '[A-Za-z]{32}');

            // "What's new": the updates written for agents, secretaries and admins, and what the reader does with them
            // (seen, "Got it", thumbs up, "Try it"). An entry that is not theirs to see is a 404, never a 401: the website
            // signs a person out on one. Everything in SiteUpdateController; the admin side is under /admin/updates.
            Route::prefix('updates')->group(function () {
                Route::get('/summary', [\App\Http\Controllers\SiteUpdateController::class, 'summary']);
                Route::get('/', [\App\Http\Controllers\SiteUpdateController::class, 'index']);
                Route::post('/seen', [\App\Http\Controllers\SiteUpdateController::class, 'seen'])->middleware('throttle:60,1,site-update-seen');
                Route::post('/{id}/got-it', [\App\Http\Controllers\SiteUpdateController::class, 'gotIt'])->whereNumber('id')->middleware('throttle:60,1,site-update-react');
                Route::post('/{id}/like', [\App\Http\Controllers\SiteUpdateController::class, 'like'])->whereNumber('id')->middleware('throttle:60,1,site-update-react');
                Route::post('/{id}/tried', [\App\Http\Controllers\SiteUpdateController::class, 'tried'])->whereNumber('id')->middleware('throttle:60,1,site-update-react');
                Route::get('/{id}/team', [\App\Http\Controllers\SiteUpdateController::class, 'team'])->whereNumber('id');
            });

            // The changes Claude prepared for this person to confirm on the website (docs/mcp.md, "Changes"). Never a
            // 401 for one that is missing, over or not theirs to confirm: the website signs a person out on one.
            Route::prefix('mcp/actions')->group(function () {
                Route::get('/', [\App\Http\Controllers\Mcp\ActionController::class, 'index']);
                Route::get('/{id}', [\App\Http\Controllers\Mcp\ActionController::class, 'show'])->where('id', '[A-Za-z0-9]{32}');
                Route::post('/{id}/confirm', [\App\Http\Controllers\Mcp\ActionController::class, 'confirm'])->where('id', '[A-Za-z0-9]{32}')->middleware('throttle:10,1,mcp-action-confirm');
                Route::post('/{id}/decline', [\App\Http\Controllers\Mcp\ActionController::class, 'decline'])->where('id', '[A-Za-z0-9]{32}')->middleware('throttle:20,1,mcp-action-decline');
                Route::post('/{id}/used', [\App\Http\Controllers\Mcp\ActionController::class, 'used'])->where('id', '[A-Za-z0-9]{32}')->middleware('throttle:30,1,mcp-action-used');
            });

            Route::prefix('mcp/connect')->group(function () {
                Route::get('/status', [\App\Http\Controllers\Mcp\ConnectController::class, 'status']);
                Route::get('/requests/{handle}', [\App\Http\Controllers\Mcp\ConnectController::class, 'describe'])->where('handle', '[A-Za-z0-9]{43}');
                Route::post('/requests/{handle}/approve', [\App\Http\Controllers\Mcp\ConnectController::class, 'approve'])->where('handle', '[A-Za-z0-9]{43}')->middleware('throttle:10,1,mcp-approve');
                Route::post('/requests/{handle}/deny', [\App\Http\Controllers\Mcp\ConnectController::class, 'deny'])->where('handle', '[A-Za-z0-9]{43}')->middleware('throttle:20,1,mcp-deny');
                Route::delete('/connections/{id}', [\App\Http\Controllers\Mcp\ConnectController::class, 'disconnect'])->whereNumber('id');
            });

            // Expo push tokens + in-app notification feed (mobile app)
            Route::post('/device-tokens', [DeviceTokenController::class, 'store']);
            Route::get('/notifications', [NotificationController::class, 'index']);
            Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
            Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead']);
            Route::get('/notification-preferences', [NotificationController::class, 'preferences']);
            Route::patch('/notification-preferences', [NotificationController::class, 'updatePreferences']);
            Route::get('/notifications/{notification}', [NotificationController::class, 'show']);
            Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
            Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy']);

            // Recipient-facing announcements the caller received. The list route
            // is declared before the {announcement} param route so "/announcements"
            // isn't swallowed as an id.
            Route::get('/announcements', [AnnouncementController::class, 'indexForRecipient']);
            Route::get('/announcements/{announcement}', [AnnouncementController::class, 'showForRecipient']);

            Route::post('/user/session-ping', [UserController::class, 'sessionPing']);
            // Admin-only self toggle: hide me from the Online now staff list.
            Route::patch('/user/presence-visibility', [UserController::class, 'updatePresenceVisibility']);
            // Everyone online across all roles (chat/messaging strip).
            Route::get('/online-users', [UserController::class, 'onlineUsers']);
            Route::get('/users/search', [UserController::class, 'searchUsers']);
            Route::get('/openai/parse-listing-query', [OpenAIController::class, 'parseListingQuery']);
            Route::post('/openai/classify-photos', [OpenAIController::class, 'classifyListingPhotos']);
            Route::post('/openai/improve-title', [OpenAIController::class, 'improveListingTitle']);
            Route::apiResource('users', UserController::class);
            Route::get('/teams/monthly-listings', [TeamController::class, 'monthlyListings']);
            // Reading teams and who is on them is open to a signed-in agent; changing either is admin-only (below).
            Route::apiResource('teams', TeamController::class)->only(['index', 'show']);
            Route::apiResource('team-agents', TeamAgentController::class)->only(['index', 'show']);
            // Reading is open to a signed-in agent; writing a property's attributes is the listing form's own job
            // (POST /full-listing), and here an admin's.
            Route::apiResource('property_attributes', PropertyAttributesController::class)->only(['index', 'show']);
            Route::post('/property_attributes', [PropertyAttributesController::class, 'store'])->middleware(RoleMiddleware::class.':admin');
            // Every property, with its ATS file and remarks, private listings' included: nothing in the website calls it,
            // and reading all of them is an admin's.
            Route::apiResource('properties', PropertyController::class)->only(['index', 'show'])->middleware(RoleMiddleware::class.':admin');
            Route::apiResource('listings', ListingController::class)->only(['store', 'update', 'destroy']);
            Route::post('/listings/{id}/restore', [ListingController::class, 'restore']);
            // Manually input photos for a removed (photo-migration soft-deleted)
            // listing. Saves to listing.featured_photo + property.photos; the
            // listing stays soft-deleted/removed.
            Route::patch('/listings/{id}/removed-photos', [ListingController::class, 'updateRemovedPhotos']);
            Route::apiResource('full-listing', FullListingController::class)->only(['store', 'show', 'update', 'destroy'])->parameters(['full-listing' => 'listing']);
            Route::patch('/listings/{listing}/visibility', [ListingController::class, 'updateVisibility']);
            // Agent-promoted flyer capture as the listing's og:image (null = default card).
            Route::patch('/listings/{listing}/share-thumbnail', [ListingController::class, 'updateShareThumbnail']);
            Route::patch('/listings/{listing}/status', [ListingController::class, 'updateStatus']);
            // "You replied 'sold na' on this listing. Is it sold?": the agent's own listings to ask about, and the
            // "Still available" answer ("Mark sold" is the status route above). See ListingSoldClaimController.
            Route::get('/my-listings/sold-claims', [\App\Http\Controllers\ListingSoldClaimController::class, 'index']);
            Route::post('/listings/{listing}/sold-claims/dismiss', [\App\Http\Controllers\ListingSoldClaimController::class, 'dismiss']);
            Route::patch('/listings/{listing}/featured', [ListingController::class, 'updateIsFeatured']);
            Route::patch('/listings/{listing}/verify', [ListingController::class, 'updateVerification']);
            // "Price on request" prompt: an agent's listings whose price cannot be shown as an asking price,
            // and the two ways out (confirm an unusual price / enter the right one). See ListingPriceController.
            Route::get('/my-listings/price-issues', [ListingPriceController::class, 'issues']);
            Route::post('/listings/{listing}/price/confirm', [ListingPriceController::class, 'confirm']);
            Route::post('/listings/{listing}/price/correct', [ListingPriceController::class, 'correct']);
            // "Does this price look right?", asked by the listing form while the agent types and again before it
            // saves (a ₱4.5B condo, a rent typed as 25). Advice only: nothing is saved and no listing is needed.
            Route::post('/listings/price/check', [ListingPriceController::class, 'check'])->middleware('throttle:60,1,listing-price-check');
            // "Needs improvement": listings that fall short on quality or SEO, found from their own data (no edit
            // or audit needed), and an AI-suggested title/description for one. Scoped like the audit queue, plus
            // every agent's own. See ListingImprovementController.
            Route::get('/listing-improvements', [ListingImprovementController::class, 'index']);
            Route::post('/listing-improvements/{listing}/suggest', [ListingImprovementController::class, 'suggest'])->middleware('throttle:20,1');
            // Per-listing audit history (admin + team leader of that listing).
            // NOTE: the audit-queue list route lives up in the guest-token group
            // (before `/listings/{slug}`) so its literal segment isn't read as a
            // slug. This two-segment route can't collide, so it stays here.
            Route::get('/listings/{listing}/activity', [ListingController::class, 'activity']);

            // Activity logs (admin-only — enforced in controller)
            Route::get('/activity-logs', [ActivityLogController::class, 'index']);
            Route::get('/activity-logs/categories', [ActivityLogController::class, 'categories']);
            Route::get('/activity-logs/overview-stats', [ActivityLogController::class, 'overviewStats']);
            Route::get('/activity-logs/storage', [ActivityLogController::class, 'storageOverview']);
            Route::get('/activity-logs/export', [ActivityLogController::class, 'exportLogs']);
            // Single-row detail (incl. captured email body). Numeric-constrained
            // so it never shadows the literal /activity-logs/* routes above.
            Route::get('/activity-logs/{audit}', [ActivityLogController::class, 'show'])->whereNumber('audit');
            Route::post('/activity-logs/clear', [ActivityLogController::class, 'clearOldLogs']);

            // Boosting a listing (admins only, for 7 / 14 / 30 days) and the agents' Promotion Wishlist: which of
            // their own listings they would like boosted. These replace the feature tokens agents used to spend.
            // See PromotionController. The lists themselves are /all-listings and /my-listings with `promotion`.
            Route::post('/listings/{listing}/boost', [PromotionController::class, 'boost']);
            Route::delete('/listings/{listing}/boost', [PromotionController::class, 'unboost']);
            Route::get('/promotion-wishlist', [PromotionController::class, 'wishlist']);
            Route::put('/promotion-wishlist/{listing}', [PromotionController::class, 'wish']);
            Route::delete('/promotion-wishlist/{listing}', [PromotionController::class, 'unwish']);

            // Admin "login as agent" (impersonation). `start` is admin-only
            // (enforced in the controller); `stop` is called by the impersonated
            // session itself, so it only requires auth:sanctum.
            Route::post('/admin/agents/{agent}/impersonate', [ImpersonationController::class, 'start']);
            // Open ANY user's account by id (System Users "Open account"). Also
            // admin-only in the controller; not limited to agents.
            Route::post('/admin/users/{user}/impersonate', [ImpersonationController::class, 'startForUser']);
            Route::post('/admin/impersonate/stop', [ImpersonationController::class, 'stop']);
            Route::get('/my-listings', [ListingController::class, 'myListings']);
            Route::get('/all-listings', [ListingController::class, 'allListings']);
            // Stale inquiries (approved, unanswered, agent not seen for 14 days or no reply in 24 hours): an admin reads every
            // region, a secretary their own, and either can hand one to another active agent. Role is checked in the service.
            Route::get('/inquiries/stale', [\App\Http\Controllers\StaleInquiryController::class, 'index']);
            Route::get('/inquiries/stale/count', [\App\Http\Controllers\StaleInquiryController::class, 'count']);
            Route::get('/inquiries/stale/agents', [\App\Http\Controllers\StaleInquiryController::class, 'agents']);
            Route::post('/inquiries/stale/reassign-bulk', [\App\Http\Controllers\StaleInquiryController::class, 'reassignMany']);
            Route::get('/inquiries/stale/{conversation}', [\App\Http\Controllers\StaleInquiryController::class, 'show'])->whereNumber('conversation');
            Route::get('/inquiries/stale/{conversation}/candidates', [\App\Http\Controllers\StaleInquiryController::class, 'candidates'])->whereNumber('conversation');
            Route::post('/inquiries/stale/{conversation}/reassign', [\App\Http\Controllers\StaleInquiryController::class, 'reassign'])->whereNumber('conversation');
            Route::get('/team-secretary/activity', [\App\Http\Controllers\TeamSecretaryActivityController::class, 'show']);
            Route::post('/inquiries/stale/{conversation}/reply', [\App\Http\Controllers\StaleInquiryController::class, 'reply'])->whereNumber('conversation')
                ->middleware('throttle:20,1,stale-reply');
            // Reel Maker usage tracking (video is built client-side; this only
            // records open/preview/generate/share into the audit trail).
            Route::post('/reels/events', [ReelController::class, 'logEvent']);
            Route::get('/all-listings/map-markers', [ListingController::class, 'mapMarkers']);
            Route::get('/admin/map-boundaries', [BoundaryController::class, 'index']);
            Route::get('/user/dashboard', [ListingController::class, 'dashboard']);
            // The agent dashboard's cards, one request each — always the caller's own listings and inquiries.
            Route::get('/user/dashboard/pulse/{section}', \App\Http\Controllers\AgentPulseController::class)
                ->whereIn('section', \App\Services\Dashboard\AgentPulseService::SECTIONS);
            Route::get('/user/status-by-date', [ListingController::class, 'dashboardStatusByDate']);
            Route::get('/user/agent-demographics', [ListingController::class, 'dashboardAgentDemographics']);
            Route::get('/user/users-by-date', [UserController::class, 'dashboardUsersByDate']);
            Route::get('/user/profile', [UserController::class, 'profile']);
            Route::get('/user/settings', [UserController::class, 'userSettings']);
            Route::post('agents', [AgentController::class, 'store']);
            Route::get('/agent/profile', [AgentController::class, 'profile']);
            // Agent-facing rankings: public-safe top board + the caller's own
            // rank. Open to any authenticated agent (NOT admin-gated), unlike
            // the admin leaderboards/teams/trends endpoints.
            Route::get('/agent/leaderboard', [AgentReviewController::class, 'agentLeaderboard']);
            Route::post('/user/email-change/initiate', [EmailChangeController::class, 'initiateUserEmail']);
            Route::post('/user/email-change/confirm', [EmailChangeController::class, 'confirmUserEmail']);
            Route::post('/agent/lr-email-change/initiate', [EmailChangeController::class, 'initiateLrEmail']);
            Route::post('/agent/lr-email-change/confirm', [EmailChangeController::class, 'confirmLrEmail']);
            // An agent's numbers and activity (sign-in history, the clients who wrote to them): signed in, and
            // only for the people who look after that agent (the controller says who).
            Route::get('agents/{id}/statistics', [AgentController::class, 'statistics']);
            Route::get('agents/{id}/activity', [AgentController::class, 'activity']);
            Route::patch('agents/{id}/status', [AgentController::class, 'updateStatus']);
            Route::delete('agents/{id}', [AgentController::class, 'destroy']);
            Route::post('agents/{id}/restore', [AgentController::class, 'restore']);
            // Email a Top-10 leaderboard certificate (PNG uploaded by admin) to
            // the agent. Admin-gated in the controller.
            Route::post('agents/{id}/send-certificate', [AgentController::class, 'sendCertificate']);
            // The website's nearby scan checks the person is signed in here before it spends Google money (limit per person).
            Route::get('/maps/scan-access', [\App\Http\Controllers\MapSettingsController::class, 'scanAccess'])->middleware('throttle:40,1');
            Route::get('/projects', [ProjectController::class, 'index']);
            Route::get('/project-list', [ProjectController::class, 'projects']);
            Route::get('/projects/by-province', [ProjectController::class, 'byProvince']);
            Route::get('/projects/insights/by-name', [ProjectController::class, 'byName']);
            Route::get('/projects/insights/detail/{projectKey}', [ProjectController::class, 'insightsDetail'])
                ->where('projectKey', '(project|property):\d+');
            Route::get('/listings/insights/by-province', [ListingController::class, 'insightsByProvince']);
            // Price Insights: asking prices and ₱/sqm by place — see ListingPriceInsightsService.
            Route::get('/listings/insights/prices', [ListingController::class, 'insightsPrices']);
            Route::get('/listings/insights/prices/summary', [ListingController::class, 'insightsPricesSummary']);
            Route::get('/listings/insights/prices/listings', [ListingController::class, 'insightsPricesListings']);
            Route::get('/listings/insights/prices/by-type', [ListingController::class, 'insightsPricesByType']);
            Route::get('/listings/insights/agents', [ListingController::class, 'insightsAgents']);
            Route::get('/listings/insights/agents/summary', [ListingController::class, 'insightsAgentsSummary']);
            Route::get('/listings/insights/agents/demographics', [ListingController::class, 'insightsAgentsDemographics']);
            Route::get('/listings/insights/agents/activity', [ListingController::class, 'insightsAgentsActivity']);
            Route::get('/listings/insights/by-status', [ListingController::class, 'insightsByStatus']);
            Route::get('/listings/insights/by-type', [ListingController::class, 'insightsByType']);
            Route::get('/listings/insights/created', [ListingController::class, 'insightsCreated']);
            Route::get('/listings/insights/summary', [ListingController::class, 'insightsSummary']);
            // Listing Insights dashboard sections: quality (ATS + completeness), deals closed
            // in the window, and demand (views, inquiries, saves in the window).
            Route::get('/listings/insights/quality', [ListingController::class, 'insightsQuality']);
            Route::get('/listings/insights/deals', [ListingController::class, 'insightsDeals']);
            Route::get('/listings/insights/demand', [ListingController::class, 'insightsDemand']);
            Route::get('/listings/insights/clusters', [ListingController::class, 'insightsClusters']);
            // Listings Heatmap page: shaded counts per area, and the polygons
            // they are painted onto. Split because counts refresh every minute
            // while the geometry only changes on a boundary re-import.
            Route::get('/listings/insights/heatmap', [ListingController::class, 'insightsHeatmap']);
            Route::get('/listings/insights/heatmap/boundaries', [ListingController::class, 'insightsHeatmapBoundaries']);
            // One clicked area's typical prices + agent count (the details card).
            Route::get('/listings/insights/heatmap/area', [ListingController::class, 'insightsHeatmapArea']);
            // Admin "Top Listing Creators" tile (admin-gated in the controller).
            Route::get('/listings/insights/top-creators', [ListingController::class, 'insightsTopCreators']);
            Route::get('/listings/insights/status/{status}', [ListingController::class, 'insightsListingsForStatus'])
                ->where('status', '[a-z_-]+');
            Route::get('/listings/insights/by-city/{city}/ats', [ListingController::class, 'insightsCityAtsListings'])
                ->where('city', '[0-9]+');
            Route::get('/projects/deleted', [ProjectController::class, 'deletedProjects']);
            // Project tagging: listings whose title names a development they are not tagged to
            // (admins), and the detector the listing form uses to suggest one (any agent).
            Route::get('/projects/tagging', [ProjectTaggingController::class, 'index']);
            Route::post('/projects/tagging/{listing}/tag', [ProjectTaggingController::class, 'tag']);
            Route::post('/projects/tagging/{listing}/dismiss', [ProjectTaggingController::class, 'dismiss']);
            Route::get('/projects/detect', [ProjectTaggingController::class, 'detect']);
            Route::post('/projects', [ProjectController::class, 'store']);
            Route::post('/projects/{id}/link-unassociated', [ProjectController::class, 'linkUnassociatedProperty']);
            Route::post('/projects/{id}/link-deleted-properties', [ProjectController::class, 'linkDeletedProjectProperties']);
            Route::post('/projects/{id}/restore', [ProjectController::class, 'restore']);
            Route::patch('/projects/{id}', [ProjectController::class, 'update']);
            Route::delete('/projects/{id}', [ProjectController::class, 'destroy']);
            Route::post('/upload', [ImageUploadController::class, 'upload']);
            // High-quality uploader (2560px WebP q88, no byte cap) for the
            // page builder's photography — /upload's 50KB budget is for
            // logos/small assets and crushes banners and portraits.
            Route::post('/upload-hq', [ImageUploadController::class, 'uploadHq']);
            // Re-host a recovered photo from a remote URL (or file). Separate
            // from /upload so the public uploader stays untouched.
            Route::post('/upload-from-url', [RemovedPhotoUploadController::class, 'upload']);
            // ATS-specific upload: preserves originals ≤5MB, compresses
            // larger files to JPEG ≤5MB without downscaling.
            Route::post('/upload-ats', [ImageUploadController::class, 'uploadAts']);
            Route::post('/upload-pdf', [FileUploadController::class, 'uploadFile']);
            // No-compression uploader (GIF + photos), stored as-is. Used by ads.
            Route::post('/upload-gif', [GifUploadController::class, 'upload']);
            Route::post('/logout', [UserController::class, 'logout']);
            Route::post('/logout-all', [UserController::class, 'logoutAll']);

            // Active login sessions ("Manage devices")
            Route::get('/sessions', [SessionController::class, 'index']);
            Route::delete('/sessions/{id}', [SessionController::class, 'destroy']);
            Route::post('/generate-description', [GenerateDescriptionController::class, 'generate']);
            Route::post('/agent/profile', [AgentController::class, 'store']);
            Route::post('/favorites/sync', [FavoriteController::class, 'sync']);
            Route::post('/favorites/{listingId}', [FavoriteController::class, 'toggle']);
            Route::get('/favorites', [FavoriteController::class, 'index']);
            Route::post('/admin/maintenance-toggle', [MaintenanceController::class, 'toggle']);
            // Bank / Pag-IBIG rates behind the For Assume computation. Editable
            // here because the Pag-IBIG promo rate expires 31 Dec 2026. Admin only:
            // they are the site's own rates, every For Assume estimate uses them.
            Route::get('/admin/assume-settings', [AssumeSettingsController::class, 'show'])->middleware(RoleMiddleware::class.':admin');
            Route::put('/admin/assume-settings', [AssumeSettingsController::class, 'update'])->middleware(RoleMiddleware::class.':admin');
            Route::post('/page/agents', [PageBuilderController::class, 'store']);
            Route::patch('/page/agents/{id}', [PageBuilderController::class, 'update']);
            Route::delete('/page/agents/{id}', [PageBuilderController::class, 'destroy']);

            Route::post('/page/agents/{id}/restore', [PageBuilderController::class, 'restore']);
            // "Hide cover on AgentPages" (admin): the listing card shows the branded cover instead of the banner.
            Route::patch('/admin/page/agents/{id}/cover', [PageBuilderController::class, 'setCoverHidden'])
                ->whereNumber('id')
                ->middleware(RoleMiddleware::class.':admin');

            // Buyer Form (Open House) — agent-created registration forms + client submissions.
            // The client "register" POST sits behind auth:sanctum so only logged-in users can
            // submit (anti-spam); identity (name/email) is taken from the token, not the body.
            Route::get('/buyer-forms', [BuyerFormController::class, 'index']);
            Route::post('/buyer-forms', [BuyerFormController::class, 'store']);
            Route::get('/buyer-forms/{id}/registrations', [BuyerFormController::class, 'registrations']);
            Route::delete('/buyer-forms/{id}', [BuyerFormController::class, 'destroy']);
            Route::post('/buyer-forms/{slug}/register', [BuyerFormController::class, 'register']);

            // Buyers & Sellers Link — the agent's own link (created on first use)
            // and the briefs sent through it; admins read every agent's.
            Route::post('/agent/brief-link', [BriefLinkController::class, 'myLink']);
            Route::get('/agent/briefs', [BriefLinkController::class, 'myBriefs']);
            Route::post('/agent/briefs/{brief}/listing', [BriefLinkController::class, 'attachListing'])->whereNumber('brief');
            Route::get('/admin/briefs', [BriefLinkController::class, 'adminBriefs']);

            // ── Company Events — an agent's own: the agent dashboard's Events page lists, creates and edits
            //    the events the agent made (CompanyEventController holds every call to its own events), adds
            //    and removes their photos, and reads their sign-ups. Deleting stays with admins.
            Route::middleware(RoleMiddleware::class.':agent')->prefix('/agent/events')->group(function () {
                Route::get('/', [CompanyEventController::class, 'index']);
                Route::post('/', [CompanyEventController::class, 'store']);
                Route::post('/photos', [CompanyEventController::class, 'storePhoto'])->middleware('throttle:120,1');
                Route::delete('/photos/{photo}', [CompanyEventController::class, 'destroyPhoto']);
                Route::patch('/{event}', [CompanyEventController::class, 'update']);
                Route::get('/{event}/registrations', [CompanyEventController::class, 'registrations']);
            });

            // Convention gallery READS + face search — agents too: the FH
            // agent dashboard (/agent/natcon/gallery) shows the same album
            // browser and find-my-photos as the admin Gallery tab, minus
            // every write. Hidden photos stay hidden for non-admins
            // (GalleryController::viewerIsAdmin). Registered BEFORE the
            // admin group's /gallery/{photo} routes so "albums" and
            // "face-search" are never bound as a photo id.
            Route::middleware(RoleMiddleware::class.':admin,editor,agent')->group(function () {
                // Convention years, for the gallery's year switcher. Agents get
                // the trimmed shape (AdminController::events).
                Route::get('/admin/natcon/events', [NatconAdminController::class, 'events']);
                Route::get('/admin/natcon/gallery', [NatconGalleryController::class, 'adminGallery']);
                Route::post('/admin/natcon/gallery/face-search', [NatconGalleryController::class, 'faceSearch']);
                Route::get('/admin/natcon/gallery/albums', [NatconGalleryController::class, 'albums']);
                Route::get('/admin/natcon/gallery/albums/{album}/frames', [NatconGalleryController::class, 'albumFrames']);
                // The signed-in agent's own award + the frames reserved for that segment.
                Route::get('/natcon/my-awardee', [NatconGalleryController::class, 'myAwardee']);
                Route::get('/natcon/my-awardee/frames', [NatconGalleryController::class, 'myAwardeeFrames']);
                Route::get('/natcon/my-vvip', [VvipController::class, 'myEntries']);
                Route::get('/natcon/my-vvip/frames', [VvipController::class, 'myFrames']);
            });

            // Admin-only: Get In Touch / Contact Us inquiry inbox + replies.
            // GET /admin/inquiries          → paginated list with replies
            // GET /admin/inquiries/{id}     → single inquiry with thread
            // POST /admin/inquiries/{id}/reply → send a reply from info@
            Route::middleware(RoleMiddleware::class.':admin')->group(function () {
                // Creating, renaming and deleting teams, and who is on them and who leads: the pages that do it are
                // admin pages, and a team's leader is what decides who sees the team's numbers and inquiries.
                Route::apiResource('teams', TeamController::class)->only(['store', 'update', 'destroy']);
                Route::apiResource('team-agents', TeamAgentController::class)->only(['store', 'update', 'destroy']);

                // Configure an agent (admin Agents page): profile, sign-in and Leuterio Realty email, region, moving listings and
                // inquiries to another agent, access, and merging a second account of the same person into this one.
                Route::prefix('admin/agents/{agent}/config')->whereNumber('agent')->group(function () {
                    $c = \App\Http\Controllers\Admin\AgentConfigController::class;
                    Route::get('/', [$c, 'show']);
                    Route::patch('/profile', [$c, 'profile']);
                    Route::patch('/email', [$c, 'email'])->middleware('throttle:20,1,agent-config-email');
                    Route::patch('/lr-email', [$c, 'lrEmail'])->middleware('throttle:20,1,agent-config-lr-email');
                    Route::patch('/region', [$c, 'region']);
                    Route::get('/transfer', [$c, 'transferPreview']);
                    Route::post('/transfer-listings', [$c, 'transferListings'])->middleware('throttle:10,1,agent-config-transfer');
                    Route::post('/transfer-inquiries', [$c, 'transferInquiries'])->middleware('throttle:10,1,agent-config-transfer');
                    Route::post('/sign-out', [$c, 'signOut'])->middleware('throttle:10,1,agent-config-signout');
                    Route::post('/send-code', [$c, 'sendCode'])->middleware('throttle:5,1,agent-config-code');
                    Route::get('/merge-suggestions', [$c, 'mergeSuggestions']);
                    Route::get('/merge-preview', [$c, 'mergePreview']);
                    Route::post('/merge', [$c, 'merge'])->middleware('throttle:5,1,agent-config-merge');
                });

                // Reactivation requests from deactivated agents (accept / decline).
                Route::get('/admin/reactivation-requests', [\App\Http\Controllers\ReactivationRequestController::class, 'index']);
                Route::get('/admin/reactivation-requests/pending-count', [\App\Http\Controllers\ReactivationRequestController::class, 'pendingCount']);
                Route::post('/admin/reactivation-requests/{id}/approve', [\App\Http\Controllers\ReactivationRequestController::class, 'approve'])->whereNumber('id');
                Route::post('/admin/reactivation-requests/{id}/decline', [\App\Http\Controllers\ReactivationRequestController::class, 'decline'])->whereNumber('id');

                // "What people ask ASA" — questions, intents, places, outcomes, the unanswered ones.
                Route::get('/admin/asa/insights', [\App\Http\Controllers\AsaInsightsController::class, 'index']);
                Route::get('/admin/asa/data-quality', [\App\Http\Controllers\AsaDataQualityController::class, 'index']);

                // Partner Listings Feed — what GET /fh-agent/listings hands to
                // other websites (System Settings card; PartnerFeedService).
                Route::get('/admin/partner-feed', [PartnerFeedSettingsController::class, 'show']);
                Route::put('/admin/partner-feed', [PartnerFeedSettingsController::class, 'update']);
                // Top Listing Creators → Certificate Template: a library of templates per kind (agent / team) and
                // the one in use. Upload the image, add / save / delete a template, pick the active one.
                Route::post('/admin/certificate-templates/upload', [\App\Http\Controllers\CertificateTemplateController::class, 'upload']);
                Route::put('/admin/certificate-templates/{kind}/schedule', [\App\Http\Controllers\CertificateTemplateController::class, 'schedule'])->where('kind', 'agent|team');
                Route::post('/admin/certificate-templates/{kind}', [\App\Http\Controllers\CertificateTemplateController::class, 'store'])->where('kind', 'agent|team');
                Route::put('/admin/certificate-templates/{kind}/{id}', [\App\Http\Controllers\CertificateTemplateController::class, 'update'])->where('kind', 'agent|team');
                Route::delete('/admin/certificate-templates/{kind}/{id}', [\App\Http\Controllers\CertificateTemplateController::class, 'destroy'])->where('kind', 'agent|team');

                // ── NATCON 2026 campaign admin ──────────────────────────────
                // ⚠️ /send-invites does NOT send. It writes natcon_outbox rows
                //    and returns; natcon:drain-outbox does the sending, paced by
                //    the scheduler. Sending inline would 524 behind Cloudflare
                //    partway through and the admin would click Send again.
                // Start a new convention year (clones the previous year's questions).
                Route::post('/admin/natcon/events', [NatconAdminController::class, 'storeEvent']);
                Route::patch('/admin/natcon/events/{event}', [NatconAdminController::class, 'updateEvent']);
                // Refuses while the year holds awardees, photos, albums,
                // announcements, sponsors or committees — see destroyEvent.
                Route::delete('/admin/natcon/events/{event}', [NatconAdminController::class, 'destroyEvent']);
                Route::get('/admin/natcon/stats', [NatconAdminController::class, 'stats']);

                Route::get('/admin/natcon/recipients', [NatconAdminController::class, 'recipients']);
                Route::post('/admin/natcon/recipients', [NatconAdminController::class, 'storeRecipients']);
                // Pulls the awardee roster from LR's qualifiers list. Throttled
                // low: it is a ~288KB external fetch and nobody needs it often.
                Route::post('/admin/natcon/recipients/sync-lr', [NatconAdminController::class, 'syncQualifiers'])
                    ->middleware('throttle:6,1');
                Route::get('/admin/natcon/recipients/{recipient}', [NatconAdminController::class, 'showRecipient']);
                Route::patch('/admin/natcon/recipients/{recipient}', [NatconAdminController::class, 'updateRecipient']);
                Route::delete('/admin/natcon/recipients/{recipient}', [NatconAdminController::class, 'destroyRecipient']);
                Route::post('/admin/natcon/recipients/{recipient}/refresh-lr', [NatconAdminController::class, 'refreshLr'])
                    ->middleware('throttle:30,1');
                // Reads the link the awardee was already emailed. Rotates
                // NOTHING, which is what a support call needs.
                Route::post('/admin/natcon/recipients/{recipient}/current-link', [NatconAdminController::class, 'currentLink'])
                    ->middleware('throttle:30,1');
                // Rotates the token — any previously emailed link stops working.
                Route::post('/admin/natcon/recipients/{recipient}/issue-link', [NatconAdminController::class, 'issueLink'])
                    ->middleware('throttle:20,1');
                // Clears send history + response so an invite can go out again.
                // Throttled low: this is a testing and correction tool, and a
                // loop hitting it would be wiping response data, not reading it.
                Route::post('/admin/natcon/recipients/{recipient}/reset', [NatconAdminController::class, 'resetRecipient'])
                    ->middleware('throttle:20,1');
                // Rules the photo on file unusable, forcing a fresh submission.
                // The only way a finished awardee's answers can change:
                // their own page is read-only once they are done.
                Route::patch('/admin/natcon/recipients/{recipient}/answers', [NatconAdminController::class, 'updateAnswers'])
                    ->middleware('throttle:30,1');
                Route::post('/admin/natcon/recipients/{recipient}/photo-policy', [NatconAdminController::class, 'setPhotoPolicy'])
                    ->middleware('throttle:30,1');

                // Add / replace / remove an awardee's photo from the admin, for
                // the half of them who send it on Viber instead. No deadline
                // check — fixing a photo late is the point. Admin-only by
                // virtue of this group; the awardee's own routes are separate.
                Route::post('/admin/natcon/recipients/{recipient}/photos', [NatconAdminController::class, 'storePhoto'])
                    ->middleware('throttle:60,1');
                Route::delete('/admin/natcon/recipients/{recipient}/photos/{submission}', [NatconAdminController::class, 'destroyPhoto'])
                    ->middleware('throttle:60,1');

                Route::post('/admin/natcon/preflight', [NatconAdminController::class, 'preflight']);
                Route::post('/admin/natcon/send-invites', [NatconAdminController::class, 'sendInvites'])
                    ->middleware('throttle:6,1');
                Route::get('/admin/natcon/batches/{batchId}', [NatconAdminController::class, 'batch']);

                Route::get('/admin/natcon/submissions', [NatconAdminController::class, 'submissions']);
                Route::patch('/admin/natcon/photo-submissions/{submission}', [NatconAdminController::class, 'reviewPhoto']);
                Route::get('/admin/natcon/suppressions', [NatconAdminController::class, 'suppressions']);
                Route::post('/admin/natcon/suppressions', [NatconAdminController::class, 'suppress']);

                // Form builder — edit the questions/choices the awardee page renders.
                // Reorder is registered BEFORE /{field} so "reorder" is never bound
                // as a model id.
                Route::get('/admin/natcon/form-fields', [NatconFormFieldController::class, 'index']);
                Route::post('/admin/natcon/form-fields', [NatconFormFieldController::class, 'store']);
                Route::post('/admin/natcon/form-fields/reorder', [NatconFormFieldController::class, 'reorder']);
                Route::patch('/admin/natcon/form-fields/{field}', [NatconFormFieldController::class, 'update']);
                Route::delete('/admin/natcon/form-fields/{field}', [NatconFormFieldController::class, 'destroy']);

                // AI sponsor thank-you caption for the poster tool. Admin-only. Throttled:
                // each hit is a real Claude call.
                Route::post('/admin/natcon/sponsor-caption', [NatconSponsorCaptionController::class, 'generate'])
                    ->middleware('throttle:15,1');

                // ── Landing-page content ─────────────────────────────────────
                // Editors as well as admins: this is marketing copy and a list
                // of video links, not the send machinery. Kept inside the same
                // auth group and re-gated on the line below.
                Route::middleware(RoleMiddleware::class.':admin,editor')->group(function () {
                    // VVIP honourees imported from the awards sheet, per convention.
                    // Who commented on the live stream (collected while live, for the raffle) — see LiveChatController.
                    Route::get('/admin/natcon/live/commenters', [NatconLiveChatController::class, 'commenters']);
                    Route::get('/admin/natcon/live/commenters/export', [NatconLiveChatController::class, 'export']);
                    Route::get('/admin/natcon/live/commenters/{channelId}/comments', [NatconLiveChatController::class, 'comments']);
                    Route::delete('/admin/natcon/live/commenters', [NatconLiveChatController::class, 'clear']);
                    Route::post('/admin/natcon/live/commenters/collect', [NatconLiveChatController::class, 'collectNow']);
                    // The live page's replays (earlier streams) — recorded by the event save; named or dropped here.
                    Route::get('/admin/natcon/live/replays', [NatconLiveReplayController::class, 'index']);
                    Route::post('/admin/natcon/live/replays', [NatconLiveReplayController::class, 'store']);
                    Route::patch('/admin/natcon/live/replays/{replay}', [NatconLiveReplayController::class, 'update']);
                    Route::delete('/admin/natcon/live/replays/{replay}', [NatconLiveReplayController::class, 'destroy']);
                    // Raffle entries from the live page's form — see LiveEntryController.
                    Route::get('/admin/natcon/live/entries', [NatconLiveEntryController::class, 'index']);
                    Route::get('/admin/natcon/live/entries/export', [NatconLiveEntryController::class, 'export']);
                    Route::delete('/admin/natcon/live/entries', [NatconLiveEntryController::class, 'clear']);
                    // Several contests per convention, one open at a time; each ended by the admin.
                    Route::get('/admin/natcon/live/contests', [NatconLiveEntryController::class, 'contests']);
                    Route::post('/admin/natcon/live/contests', [NatconLiveEntryController::class, 'storeContest']);
                    Route::patch('/admin/natcon/live/contests/{contest}', [NatconLiveEntryController::class, 'updateContest']);
                    Route::post('/admin/natcon/live/contests/{contest}/start', [NatconLiveEntryController::class, 'startContest']);
                    Route::post('/admin/natcon/live/contests/{contest}/end', [NatconLiveEntryController::class, 'endContest']);
                    Route::delete('/admin/natcon/live/contests/{contest}', [NatconLiveEntryController::class, 'destroyContest']);
                    Route::get('/admin/natcon/vvip', [VvipController::class, 'index']);
                    Route::get('/admin/natcon/vvip/simplified', [VvipController::class, 'simplified']);
                    Route::get('/admin/natcon/vvip/check', [VvipController::class, 'check']);
                    // The Frames preview: every awardee as the frames see them, with the frames they get.
                    Route::get('/admin/natcon/frames/preview', [VvipController::class, 'framesPreview']);
                    Route::post('/admin/natcon/vvip/import', [VvipController::class, 'import']);
                    Route::delete('/admin/natcon/vvip', [VvipController::class, 'clear']);
                    Route::get('/admin/natcon/announcements', [NatconLandingController::class, 'adminAnnouncements']);
                    Route::post('/admin/natcon/announcements', [NatconLandingController::class, 'storeAnnouncement']);
                    Route::patch('/admin/natcon/announcements/{announcement}', [NatconLandingController::class, 'updateAnnouncement']);
                    Route::delete('/admin/natcon/announcements/{announcement}', [NatconLandingController::class, 'destroyAnnouncement']);

                    Route::get('/admin/natcon/recaps', [NatconLandingController::class, 'adminRecaps']);
                    Route::post('/admin/natcon/recaps', [NatconLandingController::class, 'storeRecap']);
                    Route::patch('/admin/natcon/recaps/{recap}', [NatconLandingController::class, 'updateRecap']);
                    Route::delete('/admin/natcon/recaps/{recap}', [NatconLandingController::class, 'destroyRecap']);

                    Route::get('/admin/natcon/sponsors', [NatconLandingController::class, 'adminSponsors']);
                    Route::post('/admin/natcon/sponsors', [NatconLandingController::class, 'storeSponsor']);
                    Route::patch('/admin/natcon/sponsors/{sponsor}', [NatconLandingController::class, 'updateSponsor']);
                    Route::delete('/admin/natcon/sponsors/{sponsor}', [NatconLandingController::class, 'destroySponsor']);

                    // Organizers chart — committee cards saved WITH their people.
                    // Reorder is registered BEFORE /{committee} so "reorder" is
                    // never bound as a model id.
                    Route::get('/admin/natcon/organizers', [NatconOrganizerController::class, 'adminIndex']);
                    Route::post('/admin/natcon/organizers', [NatconOrganizerController::class, 'store']);
                    Route::post('/admin/natcon/organizers/reorder', [NatconOrganizerController::class, 'reorder']);
                    Route::patch('/admin/natcon/organizers/{committee}', [NatconOrganizerController::class, 'update']);
                    Route::delete('/admin/natcon/organizers/{committee}', [NatconOrganizerController::class, 'destroy']);

                    // Live raffle winners per convention — kept so next year's
                    // admin can still see this year's. 'years' and 'clear' are
                    // registered BEFORE /winners/{winner} so neither is bound as an id.
                    Route::get('/admin/natcon/raffle/years', [NatconRaffleController::class, 'years']);
                    Route::get('/admin/natcon/raffle/winners', [NatconRaffleController::class, 'winners']);
                    Route::post('/admin/natcon/raffle/winners', [NatconRaffleController::class, 'storeWinner']);
                    Route::post('/admin/natcon/raffle/winners/clear', [NatconRaffleController::class, 'clearWinners']);
                    Route::delete('/admin/natcon/raffle/winners/{winner}', [NatconRaffleController::class, 'destroyWinner']);

                    // Photographer upload invites: mint/copy/rotate/revoke the
                    // tokenized links the portal above consumes, plus edit and
                    // delete. Registered BEFORE /gallery/{photo} so 'invites'
                    // is never bound as a photo id.
                    Route::get('/admin/natcon/gallery/invites', [NatconGalleryController::class, 'invites']);
                    Route::post('/admin/natcon/gallery/invites', [NatconGalleryController::class, 'storeInvite']);
                    Route::patch('/admin/natcon/gallery/invites/{invite}', [NatconGalleryController::class, 'updateInvite']);
                    Route::delete('/admin/natcon/gallery/invites/{invite}', [NatconGalleryController::class, 'destroyInvite']);
                    Route::post('/admin/natcon/gallery/invites/{invite}/link', [NatconGalleryController::class, 'inviteLink']);
                    Route::post('/admin/natcon/gallery/invites/{invite}/reissue', [NatconGalleryController::class, 'reissueInvite']);
                    Route::post('/admin/natcon/gallery/invites/{invite}/revoke', [NatconGalleryController::class, 'revokeInvite']);
                    // One photographer's trail, read back out of the audit log.
                    Route::get('/admin/natcon/gallery/invites/{invite}/history', [NatconGalleryController::class, 'inviteHistory']);

                    // Trash: the deleted photos of this scope, restore, and the
                    // one place in the module that removes a row and its S3
                    // object for good. Literal 'trash' before /gallery/{photo}
                    // so it is never bound as a photo id.
                    Route::get('/admin/natcon/gallery/trash', [NatconGalleryController::class, 'trash']);
                    Route::post('/admin/natcon/gallery/trash/restore', [NatconGalleryController::class, 'restorePhotos']);
                    Route::post('/admin/natcon/gallery/trash/purge', [NatconGalleryController::class, 'purgePhotos']);
                    Route::post('/admin/natcon/gallery/trash/empty', [NatconGalleryController::class, 'emptyTrash']);
                    // Secondary albums (folders) inside one convention's
                    // gallery — the convention is the primary album; these are
                    // the single level under it (per photographer/company).
                    // Registered BEFORE /gallery/{photo} so "albums" is never
                    // bound as a photo id.
                    // Face search over the curated gallery (its own Rekognition
                    // collection — see NatconEvent::galleryCollectionId()).
                    // Also registered before /gallery/{photo}.
                    Route::post('/admin/natcon/gallery/albums', [NatconGalleryController::class, 'storeAlbum']);
                    Route::patch('/admin/natcon/gallery/albums/{album}', [NatconGalleryController::class, 'updateAlbum']);
                    Route::delete('/admin/natcon/gallery/albums/{album}', [NatconGalleryController::class, 'destroyAlbum']);
                    // Frames on convention albums — same controller methods as
                    // the public-albums set below; guardScope() keeps each route
                    // family on its own rows.
                    // Convention-level frames — managed once at the "NATCON {year}"
                    // root, offered on every photo of that year (framesFor()).
                    Route::get('/admin/natcon/gallery/frames', [NatconGalleryController::class, 'eventFrames']);
                    Route::post('/admin/natcon/gallery/frames', [NatconGalleryController::class, 'storeEventFrame'])
                        ->middleware('throttle:30,1');
                    Route::patch('/admin/natcon/gallery/frames/{frame}', [NatconGalleryController::class, 'updateAlbumFrame']);
                    Route::delete('/admin/natcon/gallery/frames/{frame}', [NatconGalleryController::class, 'destroyAlbumFrame']);
                    Route::post('/admin/natcon/gallery/albums/{album}/frames', [NatconGalleryController::class, 'storeAlbumFrame'])
                        ->middleware('throttle:30,1');
                    // Throttled: each hit is a real image encode plus two S3
                    // writes. The natcon-upload limiter is keyed on the guest
                    // token and everyone here is authed without one, so it
                    // would funnel every admin into a single 'anon' bucket.
                    // 120/min: the admin uploader runs 5 photos in parallel and
                    // retries a 429 after Retry-After, so this is a ceiling on
                    // sustained abuse, not the pace of a normal bulk upload.
                    Route::post('/admin/natcon/gallery', [NatconGalleryController::class, 'storeGalleryPhoto'])
                        ->middleware('throttle:120,1');
                    Route::post('/admin/natcon/gallery/{photo}/reindex', [NatconGalleryController::class, 'reindexGalleryPhoto']);
                    Route::patch('/admin/natcon/gallery/{photo}', [NatconGalleryController::class, 'updateGalleryPhoto']);
                    Route::delete('/admin/natcon/gallery/{photo}', [NatconGalleryController::class, 'destroyGalleryPhoto']);

                    // PUBLIC albums admin — the same controller, the same
                    // album/photo rules, but `scope=public` makes resolveEvent()
                    // yield null so every read/write hits rows with no
                    // convention (see GalleryController::guardScope). Literal
                    // segments (photos, face-search) are registered before
                    // /{album} so they are never bound as an album id.
                    Route::group(['prefix' => '/admin/albums'], function () {
                        $scope = ['scope' => 'public'];
                        Route::get('/photos', [NatconGalleryController::class, 'adminGallery'])->setDefaults($scope);
                        // Trash — literal segments before /photos/{photo}.
                        Route::get('/photos/trash', [NatconGalleryController::class, 'trash'])->setDefaults($scope);
                        Route::post('/photos/trash/restore', [NatconGalleryController::class, 'restorePhotos'])->setDefaults($scope);
                        Route::post('/photos/trash/purge', [NatconGalleryController::class, 'purgePhotos'])->setDefaults($scope);
                        Route::post('/photos/trash/empty', [NatconGalleryController::class, 'emptyTrash'])->setDefaults($scope);
                        // Same 120/min ceiling as the NATCON gallery upload above.
                        Route::post('/photos', [NatconGalleryController::class, 'storeGalleryPhoto'])
                            ->middleware('throttle:120,1')->setDefaults($scope);
                        Route::post('/photos/{photo}/reindex', [NatconGalleryController::class, 'reindexGalleryPhoto'])->setDefaults($scope);
                        Route::patch('/photos/{photo}', [NatconGalleryController::class, 'updateGalleryPhoto'])->setDefaults($scope);
                        Route::delete('/photos/{photo}', [NatconGalleryController::class, 'destroyGalleryPhoto'])->setDefaults($scope);
                        Route::post('/face-search', [NatconGalleryController::class, 'faceSearch'])->setDefaults($scope);
                        // Frames — decorative PNG overlays visitors can put on
                        // an album's photos. 'frames/{frame}' (two segments)
                        // can never bind as /{album} (one segment), but it
                        // stays with the literals above the wildcard per
                        // house style.
                        Route::patch('/frames/{frame}', [NatconGalleryController::class, 'updateAlbumFrame'])->setDefaults($scope);
                        Route::delete('/frames/{frame}', [NatconGalleryController::class, 'destroyAlbumFrame'])->setDefaults($scope);
                        Route::get('/{album}/frames', [NatconGalleryController::class, 'albumFrames'])->setDefaults($scope);
                        Route::post('/{album}/frames', [NatconGalleryController::class, 'storeAlbumFrame'])
                            ->middleware('throttle:30,1')->setDefaults($scope);
                        Route::get('/', [NatconGalleryController::class, 'albums'])->setDefaults($scope);
                        Route::post('/', [NatconGalleryController::class, 'storeAlbum'])->setDefaults($scope);
                        Route::patch('/{album}', [NatconGalleryController::class, 'updateAlbum'])->setDefaults($scope);
                        Route::delete('/{album}', [NatconGalleryController::class, 'destroyAlbum'])->setDefaults($scope);
                    });
                });

                // Manual "send me today's report" from System Users — a test
                // hook for the boss activity digest; no schedule sends it yet.
                Route::post('/admin/reports/activity/send', [AdminReportController::class, 'sendActivityReport'])
                    ->middleware('throttle:10,1');

                Route::get('/admin/inquiries', [InquiryController::class, 'index']);
                Route::get('/admin/inquiries-unread-count', [InquiryController::class, 'unreadCount']);
                Route::post('/admin/inquiries/mark-all-read', [InquiryController::class, 'markAllRead']);
                Route::post('/admin/inquiries/read', [InquiryController::class, 'setReadMany']);

                // Automatic Inquiry Approver — settings KV behind
                // InquiryAutoApprovalService; consumed by the scheduled
                // `inquiries:auto-approve` command (routes/console.php).
                // MUST stay registered before the GET {inquiry} wildcard
                // below: Laravel matches routes in registration order, and
                // {inquiry} has an implicit model binding that would
                // otherwise swallow "auto-approval" as an Inquiry id lookup
                // and 404 with "No query results for model [Inquiry]
                // auto-approval" (same reason mark-all-read above is also
                // literal-before-wildcard).
                Route::get('/admin/inquiries/auto-approval', [InquiryAutoApprovalController::class, 'show']);
                Route::put('/admin/inquiries/auto-approval', [InquiryAutoApprovalController::class, 'update']);
                Route::post('/admin/inquiries/auto-approval/preview', [InquiryAutoApprovalController::class, 'preview'])
                    ->middleware('throttle:20,1');

                // Inquiry Filipinohomes Assistant — settings KV behind InquiryAiReplyService;
                // consumed by `inquiries:ai-reply` (routes/console.php). Same
                // literal-before-{inquiry}-wildcard rule as auto-approval above.
                // Preview may call Claude, hence the tighter throttle.
                // Unanswered Inquiries (admin sidebar): approved listing
                // inquiries no person has replied to. Literal before {inquiry}.
                Route::get('/admin/inquiries/unanswered', [UnansweredInquiryController::class, 'index']);
                // Deleted Inquiries (admin sidebar, System): every soft-deleted listing inquiry. It shows clients' contact
                // details, so it is for admins only, whoever else this group lets in. Literal before {inquiry}.
                Route::get('/admin/inquiries/deleted', [\App\Http\Controllers\DeletedInquiryController::class, 'index'])
                    ->middleware(RoleMiddleware::class.':admin');
                Route::post('/admin/inquiries/deleted/{chat}/restore', [\App\Http\Controllers\DeletedInquiryController::class, 'restore'])
                    ->whereNumber('chat')
                    ->middleware([RoleMiddleware::class.':admin', 'throttle:60,1']);
                // Designated Agent (admin sidebar, under Reassign Inquiries): who inactive agents' new listing
                // inquiries are forwarded to, and those forwarded so far. Literal before {inquiry}.
                Route::get('/admin/inquiries/designated-agent', [\App\Http\Controllers\DesignatedAgentController::class, 'show']);
                Route::put('/admin/inquiries/designated-agent', [\App\Http\Controllers\DesignatedAgentController::class, 'update'])
                    ->middleware('throttle:20,1');
                Route::get('/admin/inquiries/ai-reply', [InquiryAiReplyController::class, 'show']);
                Route::put('/admin/inquiries/ai-reply', [InquiryAiReplyController::class, 'update']);
                Route::post('/admin/inquiries/ai-reply/preview', [InquiryAiReplyController::class, 'preview'])
                    ->middleware('throttle:10,1');

                Route::get('/admin/inquiries/{inquiry}', [InquiryController::class, 'show']);
                Route::patch('/admin/inquiries/{inquiry}/read', [InquiryController::class, 'setRead']);
                Route::patch('/admin/inquiries/{inquiry}/done', [InquiryController::class, 'setDone']);
                Route::post('/admin/inquiries/{inquiry}/reply', [InquiryController::class, 'reply']);

                // ── Mailbox — the info@filipinohomes.com inbox (IMAP/SMTP on
                //    Hostinger, own MAILBOX_* credentials; see config/mailbox.php).
                Route::group(['prefix' => '/admin/mailbox'], function () {
                    Route::get('/folders', [\App\Http\Controllers\Admin\MailboxController::class, 'folders']);
                    Route::get('/categories', [\App\Http\Controllers\Admin\MailboxController::class, 'categories']);
                    Route::post('/sync', [\App\Http\Controllers\Admin\MailboxController::class, 'sync'])->middleware('throttle:6,1');
                    Route::get('/messages', [\App\Http\Controllers\Admin\MailboxController::class, 'index']);
                    Route::get('/messages/{uid}', [\App\Http\Controllers\Admin\MailboxController::class, 'show'])->whereNumber('uid');
                    Route::get('/messages/{uid}/attachments/{index}', [\App\Http\Controllers\Admin\MailboxController::class, 'attachment'])
                        ->whereNumber('uid')->whereNumber('index');
                    Route::post('/flag', [\App\Http\Controllers\Admin\MailboxController::class, 'flag']);
                    Route::post('/move', [\App\Http\Controllers\Admin\MailboxController::class, 'move']);
                    Route::post('/delete', [\App\Http\Controllers\Admin\MailboxController::class, 'delete']);
                    Route::post('/send', [\App\Http\Controllers\Admin\MailboxController::class, 'send'])
                        ->middleware('throttle:30,1');
                });

                // ── Company Events — the dashboard's event manager (title,
                //    time, place, pictures). Uploads share the gallery's
                //    120/min ceiling; literal /photos registered before the
                //    /{event} wildcard, house style.
                Route::group(['prefix' => '/admin/events'], function () {
                    Route::get('/', [CompanyEventController::class, 'index']);
                    Route::post('/', [CompanyEventController::class, 'store']);
                    Route::post('/photos', [CompanyEventController::class, 'storePhoto'])
                        ->middleware('throttle:120,1');
                    Route::delete('/photos/{photo}', [CompanyEventController::class, 'destroyPhoto']);
                    Route::patch('/{event}', [CompanyEventController::class, 'update']);
                    Route::delete('/{event}', [CompanyEventController::class, 'destroy']);
                    // The public page's sign-ups: read them, drop one.
                    Route::get('/{event}/registrations', [CompanyEventController::class, 'registrations']);
                    Route::delete('/{event}/registrations/{registration}', [CompanyEventController::class, 'destroyRegistration']);
                });

                // Client Demographics — gender + age brackets of registered
                // clients (admin-only; agents have their own non-gated stat).
                Route::get('/user/client-demographics', [ListingController::class, 'dashboardClientDemographics']);
                // Registered-agent counterpart for the unified Demographics
                // page (ALL non-deleted agents by registration date — distinct
                // from /user/agent-demographics, which covers transacting
                // agents only).
                Route::get('/user/agent-demographics-registered', [ListingController::class, 'dashboardAgentDemographicsRegistered']);
                // The individuals behind the aggregates — "View list" modal.
                Route::get('/user/demographics-people', [ListingController::class, 'dashboardDemographicsPeople']);

                // Inquiry Analytics — deep drill-down over listing inquiries
                // (chats type='listing'): overview breakdowns, hierarchical
                // location drill-down, and top inquiring clients.
                Route::get('/admin/inquiry-analytics/overview', [InquiryAnalyticsController::class, 'overview']);
                Route::get('/admin/inquiry-analytics/locations', [InquiryAnalyticsController::class, 'locations']);
                Route::get('/admin/inquiry-analytics/origins', [InquiryAnalyticsController::class, 'origins']);
                Route::get('/admin/inquiry-analytics/channels', [InquiryAnalyticsController::class, 'channels']);
                Route::get('/admin/inquiry-analytics/clients', [InquiryAnalyticsController::class, 'clients']);
                Route::get('/admin/inquiry-analytics/agents', [InquiryAnalyticsController::class, 'agents']);
                Route::get('/admin/inquiry-analytics/heatmap', [InquiryAnalyticsController::class, 'heatmap']);
                Route::get('/admin/inquiry-analytics/clusters', [InquiryAnalyticsController::class, 'clusters']);
                Route::get('/admin/inquiry-analytics/inquiries', [InquiryAnalyticsController::class, 'inquiries']);
                Route::get('/admin/inquiry-analytics/listings', [InquiryAnalyticsController::class, 'listings']);
                Route::get('/admin/inquiry-analytics/listing-inquiries', [InquiryAnalyticsController::class, 'listingInquiries']);

                // Audience Insights — client/visitor counts (admin-only).
                Route::get('/user/audience-insights', [AudienceInsightsController::class, 'show']);
                // Geography breakdown (own date range so the card filters independently).
                Route::get('/user/audience-insights/geography', [AudienceInsightsController::class, 'geographyShow']);
                // AI Visibility — assistant views / clicks / crawls per page (admin-only).
                Route::get('/admin/ai-visibility', [AiVisibilityController::class, 'report']);

                // App version download links (CRUD for the web downloads page).
                Route::post('/admin/app-versions', [AppVersionController::class, 'store']);
                Route::patch('/admin/app-versions/{id}', [AppVersionController::class, 'update']);
                Route::delete('/admin/app-versions/{id}', [AppVersionController::class, 'destroy']);

                // AI access (MCP) keys: made, listed and switched off here; docs/mcp.md.
                Route::get('/admin/mcp-keys', [\App\Http\Controllers\Admin\McpKeyController::class, 'index']);
                Route::post('/admin/mcp-keys', [\App\Http\Controllers\Admin\McpKeyController::class, 'store'])->middleware('throttle:10,1,mcp-key-make');
                Route::get('/admin/mcp-keys/people', [\App\Http\Controllers\Admin\McpKeyController::class, 'people']);
                Route::delete('/admin/mcp-keys/{id}', [\App\Http\Controllers\Admin\McpKeyController::class, 'destroy'])->whereNumber('id');
                Route::get('/admin/mcp-calls', [\App\Http\Controllers\Admin\McpKeyController::class, 'calls']);
                Route::get('/admin/mcp-calls/{id}', [\App\Http\Controllers\Admin\McpKeyController::class, 'call'])->whereNumber('id');

                // The switch that lets Claude prepare listings, and how much it is used; docs/mcp.md ("Prepared listings").
                Route::get('/admin/mcp-drafts', [\App\Http\Controllers\Admin\McpDraftSwitchController::class, 'show']);
                Route::put('/admin/mcp-drafts', [\App\Http\Controllers\Admin\McpDraftSwitchController::class, 'update'])->middleware('throttle:20,1,mcp-drafts-switch');

                // What the AI may do beyond reading numbers, one switch each; docs/mcp.md ("What the AI can do").
                Route::get('/admin/mcp-capabilities', [\App\Http\Controllers\Admin\McpCapabilityController::class, 'index']);
                Route::put('/admin/mcp-capabilities/{key}', [\App\Http\Controllers\Admin\McpCapabilityController::class, 'update'])->where('key', '[a-z]+')->middleware('throttle:20,1,mcp-capability-switch');

                // People's Claude connections and the switch that lets them be made; docs/mcp.md ("Sign-in").
                Route::get('/admin/mcp-oauth', [\App\Http\Controllers\Admin\McpConnectionController::class, 'show']);
                Route::put('/admin/mcp-oauth', [\App\Http\Controllers\Admin\McpConnectionController::class, 'update'])->middleware('throttle:20,1,mcp-oauth-switch');
                Route::put('/admin/mcp-oauth/providers/{provider}', [\App\Http\Controllers\Admin\McpConnectionController::class, 'updateProvider'])->middleware('throttle:20,1,mcp-oauth-switch');
                Route::post('/admin/mcp-oauth/notify-address-change', [\App\Http\Controllers\Admin\McpConnectionController::class, 'notifyAddressChange'])->middleware('throttle:3,1,mcp-address-notify');
                Route::get('/admin/mcp-connections', [\App\Http\Controllers\Admin\McpConnectionController::class, 'index']);
                // Grouped by person (the Connections table), one person in full (View details), and ending all of one person's.
                Route::get('/admin/mcp-connections/people', [\App\Http\Controllers\Admin\McpConnectionController::class, 'people']);
                Route::get('/admin/mcp-connections/people/{userId}', [\App\Http\Controllers\Admin\McpConnectionController::class, 'person'])->whereNumber('userId');
                Route::post('/admin/mcp-connections/people/{userId}/disconnect', [\App\Http\Controllers\Admin\McpConnectionController::class, 'disconnectPerson'])->whereNumber('userId')->middleware('throttle:20,1,mcp-disconnect-person');
                Route::delete('/admin/mcp-connections/{id}', [\App\Http\Controllers\Admin\McpConnectionController::class, 'destroy'])->whereNumber('id');
                Route::post('/admin/mcp-connections/disconnect-all', [\App\Http\Controllers\Admin\McpConnectionController::class, 'disconnectAll'])->middleware('throttle:3,1,mcp-disconnect-all');

                // Broadcast push notifications (announcement / maintenance /
                // custom) to a fleet segment, with per-announcement read +
                // device analytics.
                Route::get('/admin/announcements', [AnnouncementController::class, 'index']);
                Route::post('/admin/announcements', [AnnouncementController::class, 'store']);
                Route::get('/admin/announcements/{announcement}', [AnnouncementController::class, 'show']);
                Route::get('/admin/announcements/{announcement}/stats', [AnnouncementController::class, 'stats']);

                // "Updates" (What's new): every entry written for agents and the admin record of each change, its
                // pictures, and who has seen it. The reader's side is /updates (SiteUpdateController). The picture routes
                // come first: "images" is not a number, so they never meet the {id} ones.
                Route::prefix('admin/updates')->group(function () {
                    $c = \App\Http\Controllers\Admin\SiteUpdateAdminController::class;
                    Route::put('/images/{image}', [$c, 'updateImage'])->whereNumber('image');
                    Route::delete('/images/{image}', [$c, 'destroyImage'])->whereNumber('image');
                    Route::get('/', [$c, 'index']);
                    Route::post('/', [$c, 'store']);
                    Route::get('/{id}', [$c, 'show'])->whereNumber('id');
                    Route::put('/{id}', [$c, 'update'])->whereNumber('id');
                    Route::delete('/{id}', [$c, 'destroy'])->whereNumber('id');
                    Route::post('/{id}/publish', [$c, 'publish'])->whereNumber('id');
                    Route::post('/{id}/unpublish', [$c, 'unpublish'])->whereNumber('id');
                    Route::post('/{id}/archive', [$c, 'archive'])->whereNumber('id');
                    Route::post('/{id}/images', [$c, 'storeImage'])->whereNumber('id')->middleware('throttle:60,1,site-update-images');
                    Route::post('/{id}/images/reorder', [$c, 'reorderImages'])->whereNumber('id');
                    Route::get('/{id}/people', [$c, 'people'])->whereNumber('id');
                    Route::get('/{id}/people/export', [$c, 'export'])->whereNumber('id')->middleware('throttle:10,1,site-update-export');
                });

                // Mobile Statistics page — who's on the Expo app, their devices,
                // and their push/email config (which admins can edit here).
                Route::get('/admin/mobile-stats', [MobileStatisticsController::class, 'stats']);
                Route::get('/admin/mobile-users', [MobileStatisticsController::class, 'users']);
                Route::patch('/admin/users/{user}/notification-preferences', [NotificationController::class, 'adminUpdatePreferences']);

                // ── SEO Manage page (admin) ─────────────────────────────
                // Overview inventory (per-tier counts + freshness, cached).
                Route::get('/admin/seo/overview', [SeoInventoryController::class, 'overview']);

                // Curated "near {facility}" registry CRUD. Slug is server-
                // generated; renames go through /rebrand (alias + 301
                // invariant); DELETE soft-retires (never hard-deletes).
                Route::get('/admin/seo/facilities', [FacilityAdminController::class, 'index']);
                Route::post('/admin/seo/facilities', [FacilityAdminController::class, 'store']);
                Route::post('/admin/seo/facilities/preview-count', [FacilityAdminController::class, 'previewCount']);
                Route::get('/admin/seo/facilities/{facility}', [FacilityAdminController::class, 'show']);
                Route::patch('/admin/seo/facilities/{facility}', [FacilityAdminController::class, 'update']);
                Route::delete('/admin/seo/facilities/{facility}', [FacilityAdminController::class, 'deactivate']);
                Route::post('/admin/seo/facilities/{facility}/activate', [FacilityAdminController::class, 'activate']);
                Route::post('/admin/seo/facilities/{facility}/rebrand', [FacilityAdminController::class, 'rebrand']);
                Route::post('/admin/seo/facilities/{facility}/recompute', [FacilityAdminController::class, 'recompute']);
                Route::post('/admin/seo/facilities/{facility}/ping-indexnow', [FacilityAdminController::class, 'pingIndexNow']);
                Route::post('/admin/seo/facilities/{facility}/geocode', [FacilityAdminController::class, 'geocode'])
                    ->middleware('throttle:10,1'); // Google bills per lookup

                // Scanner-discovered candidates review queue (approve creates
                // a live Facility + recompute; dismiss reversible via restore).
                Route::get('/admin/seo/facility-candidates', [FacilityCandidateController::class, 'index']);
                Route::get('/admin/seo/facility-candidates/map', [FacilityCandidateController::class, 'mapData']);
                Route::post('/admin/seo/facility-candidates/bulk', [FacilityCandidateController::class, 'bulk']);
                Route::post('/admin/seo/facility-candidates/{candidate}/approve', [FacilityCandidateController::class, 'approve']);
                Route::post('/admin/seo/facility-candidates/{candidate}/dismiss', [FacilityCandidateController::class, 'dismiss']);
                Route::post('/admin/seo/facility-candidates/{candidate}/restore', [FacilityCandidateController::class, 'restore']);

                // SEO pipeline commands: registry + last/next runs, queued
                // manual trigger (RunSeoCommand — never synchronous), history.
                Route::get('/admin/seo/commands', [SeoCommandController::class, 'index']);
                Route::post('/admin/seo/commands/{command}/run', [SeoCommandController::class, 'trigger'])
                    ->middleware('throttle:6,1');
                Route::get('/admin/seo/runs', [SeoCommandController::class, 'runs']);
                Route::get('/admin/seo/runs/{run}', [SeoCommandController::class, 'showRun']);

                // ── Website Analytics (GA4) dashboard ───────────────────
                // Server-cached GA Data API reports (10 min; realtime 45 s).
                // System Settings → Agents' events: where agents' events appear (their own page only, or where each agent chooses).
                Route::get('/admin/event-settings', [\App\Http\Controllers\Admin\EventSettingsController::class, 'show']);
                Route::put('/admin/event-settings', [\App\Http\Controllers\Admin\EventSettingsController::class, 'update']);
                // System Settings → Maps: nearby-facilities provider (Google / OpenStreetMap).
                Route::get('/admin/map-settings', [\App\Http\Controllers\MapSettingsController::class, 'show']);
                Route::put('/admin/map-settings', [\App\Http\Controllers\MapSettingsController::class, 'update']);
                // …and its page: usage record, bills, prices, budget, history, key check.
                Route::get('/admin/maps/overview', [\App\Http\Controllers\Admin\MapAdminController::class, 'overview']);
                Route::get('/admin/maps/usage.csv', [\App\Http\Controllers\Admin\MapAdminController::class, 'csv']);
                Route::get('/admin/maps/history', [\App\Http\Controllers\Admin\MapAdminController::class, 'history']);
                Route::put('/admin/maps/prices', [\App\Http\Controllers\Admin\MapAdminController::class, 'prices'])->middleware('throttle:20,1');
                Route::put('/admin/maps/budget', [\App\Http\Controllers\Admin\MapAdminController::class, 'budget'])->middleware('throttle:20,1');
                Route::put('/admin/maps/key-check', [\App\Http\Controllers\Admin\MapAdminController::class, 'keyCheck'])->middleware('throttle:20,1');
                Route::get('/admin/maps/bills', [\App\Http\Controllers\Admin\MapBillController::class, 'index']);
                Route::post('/admin/maps/bills', [\App\Http\Controllers\Admin\MapBillController::class, 'store'])->middleware('throttle:30,1');
                Route::patch('/admin/maps/bills/{bill}', [\App\Http\Controllers\Admin\MapBillController::class, 'update'])->whereNumber('bill')->middleware('throttle:30,1');
                Route::delete('/admin/maps/bills/{bill}', [\App\Http\Controllers\Admin\MapBillController::class, 'destroy'])->whereNumber('bill')->middleware('throttle:30,1');
                // System Settings → Email Health: are emails going out, and if not, why.
                Route::get('/admin/mail-health', [\App\Http\Controllers\MailHealthController::class, 'show']);
                Route::put('/admin/mail-health/first', [\App\Http\Controllers\MailHealthController::class, 'first']);
                Route::get('/admin/dashboard/pulse', \App\Http\Controllers\Admin\DashboardPulseController::class);
                Route::get('/admin/dashboard/pulse/core', [\App\Http\Controllers\Admin\DashboardPulseController::class, 'core']);
                Route::get('/admin/dashboard/pulse/{section}', [\App\Http\Controllers\Admin\DashboardPulseController::class, 'section'])
                    ->whereIn('section', \App\Services\Dashboard\OwnerPulseService::SECTIONS);
                Route::get('/admin/client-insights', \App\Http\Controllers\Admin\ClientInsightsController::class);
                Route::get('/admin/client-insights/replies', [\App\Http\Controllers\Admin\ClientInsightsController::class, 'replies']);
                Route::get('/admin/client-insights/missed-reply', [\App\Http\Controllers\Admin\ClientInsightsController::class, 'missedReply']);
                // Executive Report — summary cached per date range; /drill lists the
                // records behind any number on the page. GET /analysis only reads the
                // saved AI analysis; POST may call Claude (also capped per day).
                Route::get('/admin/executive-report', [\App\Http\Controllers\Admin\ExecutiveReportController::class, 'summary']);
                Route::get('/admin/executive-report/drill', [\App\Http\Controllers\Admin\ExecutiveReportController::class, 'drill']);
                Route::get('/admin/executive-report/agents', [\App\Http\Controllers\Admin\ExecutiveReportController::class, 'agents']);
                Route::get('/admin/executive-report/explorer', [\App\Http\Controllers\Admin\ExecutiveReportController::class, 'explorer']);
                Route::get('/admin/executive-report/sold-claims', [\App\Http\Controllers\Admin\ExecutiveReportController::class, 'soldClaims']);
                Route::get('/admin/executive-report/analysis', [\App\Http\Controllers\Admin\ExecutiveReportController::class, 'analysis']);
                Route::post('/admin/executive-report/analysis', [\App\Http\Controllers\Admin\ExecutiveReportController::class, 'generateAnalysis'])
                    ->middleware('throttle:6,1');
                Route::get('/admin/analytics/status', [AnalyticsController::class, 'status']);
                Route::get('/admin/analytics/website', [AnalyticsController::class, 'website']);
                Route::get('/admin/analytics/website/realtime', [AnalyticsController::class, 'realtime']);
                // Daily-report config (settings KV) + a send-test-to-me path.
                Route::get('/admin/analytics/report-settings', [AnalyticsController::class, 'reportSettings']);
                Route::put('/admin/analytics/report-settings', [AnalyticsController::class, 'updateReportSettings']);
                Route::post('/admin/analytics/report-test', [AnalyticsController::class, 'sendTestReport'])
                    ->middleware('throttle:3,1'); // GA + Claude + SMTP per click
                // Daily inquiry summary to each office region's secretaries and each team leader: settings, and a sample to the calling admin.
                // Which office regions each secretary looks after (System Users > Secretary): the Leuterio Realty one plus
                // the ones an admin adds.
                // Inactive agents: a dry run of what hiding them would take off the site. Changes nothing.
                Route::get('/admin/inactive-agents/preview', [\App\Http\Controllers\Admin\InactiveAgentsPreviewController::class, 'show']);
                Route::get('/admin/inactive-agents/export', [\App\Http\Controllers\Admin\InactiveAgentsPreviewController::class, 'export']);
                // LR Match: the team Leuterio Realty has each agent on, against ours, and applying what differs.
                Route::get('/admin/lr-match/summary', [\App\Http\Controllers\Admin\LrMatchController::class, 'summary']);
                Route::get('/admin/lr-match/differences', [\App\Http\Controllers\Admin\LrMatchController::class, 'differences']);
                Route::post('/admin/lr-match/apply', [\App\Http\Controllers\Admin\LrMatchController::class, 'apply'])->middleware('throttle:30,1');
                Route::get('/admin/lr-match/unknown-teams', [\App\Http\Controllers\Admin\LrMatchController::class, 'unknownTeams']);
                Route::post('/admin/lr-match/teams', [\App\Http\Controllers\Admin\LrMatchController::class, 'team'])->middleware('throttle:30,1');
                Route::get('/admin/lr-match/not-found', [\App\Http\Controllers\Admin\LrMatchController::class, 'notFound']);
                Route::post('/admin/lr-match/agents/{agent}/lr-email', [\App\Http\Controllers\Admin\LrMatchController::class, 'lrEmail'])->whereNumber('agent')->middleware('throttle:20,1');
                Route::post('/admin/lr-match/agents/{agent}/release', [\App\Http\Controllers\Admin\LrMatchController::class, 'release'])->whereNumber('agent')->middleware('throttle:30,1');
                // Duplicate Names: same first + last name on more than one account, with LR's answer for each address.
                Route::get('/admin/duplicate-names', [\App\Http\Controllers\Admin\DuplicateNamesController::class, 'index']);
                Route::get('/admin/duplicate-names/export', [\App\Http\Controllers\Admin\DuplicateNamesController::class, 'export'])->middleware('throttle:10,1,duplicate-names-export');
                Route::post('/admin/duplicate-names/dismiss', [\App\Http\Controllers\Admin\DuplicateNamesController::class, 'dismiss'])->middleware('throttle:30,1,duplicate-names-dismiss');
                Route::post('/admin/duplicate-names/restore', [\App\Http\Controllers\Admin\DuplicateNamesController::class, 'restore'])->middleware('throttle:30,1,duplicate-names-dismiss');
                Route::post('/admin/duplicate-names/check-lr', [\App\Http\Controllers\Admin\DuplicateNamesController::class, 'checkLr'])->middleware('throttle:30,1,duplicate-names-lr');
                Route::get('/admin/team-secretaries/teams', [\App\Http\Controllers\TeamSecretaryController::class, 'teams']);
                Route::get('/admin/team-secretaries/settings', [\App\Http\Controllers\Admin\TeamSecretarySettingsController::class, 'show']);
                Route::put('/admin/team-secretaries/settings', [\App\Http\Controllers\Admin\TeamSecretarySettingsController::class, 'update'])
                    ->middleware('throttle:20,1');
                Route::get('/admin/secretaries', [\App\Http\Controllers\Admin\SecretaryRegionController::class, 'index']);
                Route::put('/admin/secretaries/{user}/regions', [\App\Http\Controllers\Admin\SecretaryRegionController::class, 'update']);
                Route::get('/admin/inquiry-summary/settings', [\App\Http\Controllers\Admin\InquirySummaryController::class, 'show']);
                Route::put('/admin/inquiry-summary/settings', [\App\Http\Controllers\Admin\InquirySummaryController::class, 'update'])
                    ->middleware('throttle:20,1');
                Route::post('/admin/inquiry-summary/test', [\App\Http\Controllers\Admin\InquirySummaryController::class, 'test'])
                    ->middleware('throttle:3,1');
                // The admins' morning email and urgent alerts: settings, and a sample to the calling admin.
                Route::get('/admin/morning-brief/settings', [\App\Http\Controllers\Admin\MorningBriefController::class, 'show']);
                Route::put('/admin/morning-brief/settings', [\App\Http\Controllers\Admin\MorningBriefController::class, 'update'])
                    ->middleware('throttle:20,1');
                Route::post('/admin/morning-brief/test', [\App\Http\Controllers\Admin\MorningBriefController::class, 'test'])
                    ->middleware('throttle:3,1');
                // FH Analytics Assistant (Claude tool loop over GA/GSC).
                Route::post('/admin/analytics/chat', [AnalyticsController::class, 'chat'])
                    ->middleware('throttle:20,1');
            });

            // Magazine, Office & Ad management (admin + editor only)
            Route::middleware(RoleMiddleware::class.':admin,editor')->group(function () {
                Route::apiResource('magazines', MagazineController::class)->except(['index', 'show']);
                Route::post('/offices', [OfficeController::class, 'store']);
                Route::patch('/offices/{office}', [OfficeController::class, 'update']);
                Route::delete('/offices/{office}', [OfficeController::class, 'destroy']);
                Route::post('ad-preview-token', [AdPreviewController::class, 'generateToken']);
                Route::apiResource('ad-campaigns', AdCampaignController::class);
                Route::apiResource('ads', AdController::class);
                Route::apiResource('ad-sections', AdSectionController::class);
                Route::get('ad-placements/leaderboard/{sectionId}', [AdPlacementController::class, 'leaderboard']);
                Route::post('ad-placements/bulk', [AdPlacementController::class, 'bulkStore']);
                Route::apiResource('ad-placements', AdPlacementController::class);
                Route::get('/ads/analytics/{group}', [PublicAdController::class, 'getAnalytics']);
            });
        });
    });

    Route::middleware('throttle:chat')->group(function () {
        Route::middleware(['auth:sanctum', 'agent.active'])->group(function () {
            // Aggregate counts for /admin/chat-statistics. Must precede the
            // chats apiResource — otherwise `/chats/stats` matches `show`
            // and tries to bind `stats` as a Chat model id.
            Route::get('chats/stats', [ChatController::class, 'stats']);
            // The inbox's Select mode: mark the chosen chats, or all of a kind, as read for the caller only. Literal
            // before chats/{chat}.
            Route::post('chats/mark-read', [\App\Http\Controllers\ChatReadController::class, 'store'])->middleware('throttle:30,1');
            Route::apiResource('chats', ChatController::class)->only(['index', 'store', 'show', 'destroy']);
            Route::apiResource('conversations', ConversationController::class)->only(['index', 'show']);
            Route::post('conversations/{conversation}/mark-read', [ConversationController::class, 'markRead']);
            Route::post('conversations/{conversation}/accept', [ConversationController::class, 'accept']);
            Route::post('conversations/{conversation}/reject', [ConversationController::class, 'reject']);
            Route::post('conversations/{conversation}/close', [ConversationController::class, 'close']);
            Route::post('conversations/{conversation}/reopen', [ConversationController::class, 'reopen']);
            // "Contacted client": a note in the chat that the agent reached the client by phone / WhatsApp / text / email /
            // in person. Counts as a reply, and the client sees it. Limits and the accepted-only rule are in the controller.
            Route::post('conversations/{conversation}/contacted', [ConversationController::class, 'contacted']);
            // Bulk Accept / Reject for moderators. Per-conversation
            // authorization happens inside the controller so a TL
            // submitting a chat outside their team is reported in
            // the response's `skipped` array, not blanket-403 for
            // the whole batch.
            Route::post('conversations/bulk-action', [ConversationController::class, 'bulkAction']);
            // Per-participant archive + trash + permanent delete. State
            // machine lives on the conversation_users pivot; see
            // ChatController::mutateViewerPivot. `purge` is the only
            // terminal action — once set, the chat is hidden from all
            // views for that viewer (the row stays in the DB).
            Route::post('chats/{chat}/archive', [ChatController::class, 'archive']);
            Route::post('chats/{chat}/unarchive', [ChatController::class, 'unarchive']);
            Route::post('chats/{chat}/trash', [ChatController::class, 'trash']);
            Route::post('chats/{chat}/restore', [ChatController::class, 'restore']);
            Route::post('chats/{chat}/purge', [ChatController::class, 'purge']);
            // Admin-only hard delete: permanently removes EVERY chat owned by
            // the given user (their inquiries/threads) for all participants.
            Route::delete('chats/purge-by-user/{user}', [ChatController::class, 'purgeByUser']);
            Route::apiResource('messages', MessageController::class)->only(['index', 'store', 'update', 'destroy']);
            Route::post('messages/{message}/reactions', [ReactionController::class, 'toggle']);
            Route::get('blocked-users', [BlockedUserController::class, 'index']);
            Route::get('blocked-users/check', [BlockedUserController::class, 'check']);
            Route::post('blocked-users', [BlockedUserController::class, 'store']);
            Route::delete('blocked-users/{blockedUser}', [BlockedUserController::class, 'destroy']);

            // Agent reviews — client → agent star ratings + agent right-of-reply.
            // Rate-prompt eligibility probe (used by the chat UI to decide when
            // to surface the inline RateAgentInlineCard).
            Route::get('conversations/{conversation}/rate-prompt-eligibility',
                [ConversationController::class, 'ratePromptEligibility']);
            Route::post('conversations/{conversation}/rate-prompt-dismiss',
                [AgentReviewController::class, 'dismissPrompt']);
            // The chat owner's review of the assigned agent (full object) —
            // readable by any conversation viewer (client prefill + agent /
            // observers seeing the persisted review in-thread).
            Route::get('conversations/{conversation}/client-review',
                [AgentReviewController::class, 'clientReview']);
            // Assigned agent / moderator nudges the client to UPDATE it.
            Route::post('conversations/{conversation}/request-review',
                [AgentReviewController::class, 'requestReview']);

            // Client-side CRUD. Upserts via unique (client_user_id, agent_user_id).
            Route::post('agent-reviews', [AgentReviewController::class, 'store']);
            Route::put('agent-reviews/{review}', [AgentReviewController::class, 'update']);
            Route::delete('agent-reviews/{review}', [AgentReviewController::class, 'destroy']);
            Route::post('agent-reviews/{review}/response',
                [AgentReviewController::class, 'storeResponse']);
            Route::delete('agent-reviews/{review}/response',
                [AgentReviewController::class, 'destroyResponse']);
            Route::post('agent-reviews/{review}/helpful',
                [AgentReviewController::class, 'toggleHelpful']);

            // Batched eligibility lookup used by /client/listing-inquiries
            // to paint per-row "Rate" chips + the top banner without
            // running N probes (one per row).
            Route::get('agent-reviews/my-eligible-inquiries',
                [AgentReviewController::class, 'myEligibleInquiries']);

            // Authored-review history for /client/my-reviews. Returns
            // every status (visible / hidden / flagged) so the author
            // can see admin moderation transparently. mineSummary
            // powers the header stat strip.
            Route::get('agent-reviews/mine',
                [AgentReviewController::class, 'mine']);
            Route::get('agent-reviews/mine/summary',
                [AgentReviewController::class, 'mineSummary']);

            // Manual-entry probe used by the agent profile "Rate this
            // Agent" button. Returns can_submit + conversation_id +
            // existing_review_id so the frontend can render the right
            // affordance + open the dialog with the right context.
            Route::get('agent-reviews/can-submit-for-agent/{agentUserId}',
                [AgentReviewController::class, 'canSubmitForAgent'])
                ->whereNumber('agentUserId');

            // Admin moderation surface — /admin/agent-feedback consumes these.
            Route::get('admin/agent-reviews', [AgentReviewController::class, 'adminIndex']);
            Route::get('admin/agent-reviews/summary', [AgentReviewController::class, 'adminSummary']);
            Route::get('admin/agent-reviews/leaderboards',
                [AgentReviewController::class, 'leaderboards']);
            Route::get('admin/agent-reviews/teams',
                [AgentReviewController::class, 'teamsRollup']);
            Route::get('admin/agent-reviews/reviewers',
                [AgentReviewController::class, 'topReviewers']);
            Route::get('admin/agent-reviews/trends',
                [AgentReviewController::class, 'trends']);
            Route::patch('agent-reviews/{review}/visibility',
                [AgentReviewController::class, 'setVisibility']);
        });
    });
});

// Public agent-review reads (no auth required). Live OUTSIDE the chat
// throttle group so they're cacheable and not rate-shaped to chat
// traffic. {agent} here is the user_id of the agent (matches the
// existing /agents/{id} routes' resolution shape).
Route::middleware('strip.tags')->group(function () {
    Route::get('/agents/{agent}/reviews', [AgentReviewController::class, 'index']);
    Route::get('/agents/{agent}/reviews/summary', [AgentReviewController::class, 'summary']);
});
// Background Jobs
Route::post('/listings/update-batch', [BackgroundJobController::class, 'execute']);
