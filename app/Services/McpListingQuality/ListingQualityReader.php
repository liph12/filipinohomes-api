<?php

namespace App\Services\McpListingQuality;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Services\Listing\ListingFeedSwitch;
use App\Services\Listing\ListingImprovementService;
use App\Services\Listing\ListingInsightsService;
use App\Services\Listing\ListingPriceRules;
use App\Services\Listing\ListingQualityService;
use App\Services\McpListings\MyListingsReader;
use App\Services\McpListingSearch\PublicListings;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\Executive\TeamDirectory;
use App\Support\LeftCompany;
use App\Support\OfficeRegionMap;
use App\Support\PhilippinePin;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What the listing quality tools answer with: which listings of a scope fall short on photos, description, map pin,
 * area, price, Authority to Sell, audit and the search-result basics, how many of each, and which ones. The tools
 * (fh_listing_quality, my_listing_quality and team_listing_quality) hold no query; they are thin tools around this
 * class, which lives outside app/Mcp (the fence test reads app/Mcp for queries).
 *
 * It is read-only, and a plain query on named tables (DB::table): the Listing and Property models write when they are
 * read (Property flips an expired Authority to Sell and saves it, Listing can save is_featured), so neither is used.
 * It extends ListingInsightsService only for that class's driver-neutral SQL helpers (jsonLengthExpr, charLengthExpr,
 * geoLat, geoLng), as ListingQualityService does, so each rule below runs unchanged on MySQL and on SQLite; none of
 * the scope state that class carries is used.
 *
 * Which listings are counted: the listings that are LIVE on the website, that is public, with an active property (not
 * sold, rented or leased) and an active agent, and not deleted (PublicListings::query()'s rule, which is the website's
 * publiclyListed scope plus its "active only" filter). A private, sold or switched-off listing is not asked to have
 * five photos. The one exception is the indexing check, whose whole point is to say which listings are NOT in search
 * and why, so it reads every listing that is not deleted.
 *
 * Every check is one named SQL condition that reuses the rule that already exists in FH (the source is on each one,
 * below). The checks the website's Needs Improvement page also makes (SHARED_WITH_NEEDS_IMPROVEMENT) apply that page's own
 * rule (ListingImprovementService), and count the same listings: the live ones that an auditor has not flagged, so what
 * Claude names and what the page lists are the same listings.
 *
 * What it will not do, on purpose:
 *  - Give a contact detail, a photo address or a street address. Every column is named here, no `*`; the agent is an
 *    id and a name; the description is a length and never its text; the pin is a verdict and never its coordinates; the
 *    Authority to Sell is its state and its date, never a file.
 *  - Write. Every statement is a select (and nothing is cached).
 *  - Run without a limit: each heavy statement carries MAX_EXECUTION_TIME, as PublicListings' do.
 */
final class ListingQualityReader extends ListingInsightsService
{
    public const SORTS = ['worst', 'newest'];

    public const DEFAULT_SORT = 'worst';

    /** The search-result budget of a listing's title on the website: 60 characters less " | FilipinoHomes" (filipinohomes-final: utils/metadata.ts TITLE_BUDGET). */
    public const TITLE_BUDGET = 44;

    /** The title length the Needs Improvement page asks for (ListingImprovementService): five to eighteen words. */
    public const TITLE_MIN_WORDS = ListingImprovementService::TITLE_MIN_WORDS;

    public const TITLE_MAX_WORDS = ListingImprovementService::TITLE_MAX_WORDS;

    /**
     * The checks the Needs Improvement page makes too. They are counted as it counts: a listing an auditor flagged is left out
     * (it is already with its agent through the audit).
     */
    private const SHARED_WITH_NEEDS_IMPROVEMENT = [
        'photos_few', 'featured_photo_missing', 'description_short', 'map_pin', 'area_missing', 'price_not_believable', 'location_missing',
        'ats_expired', 'title_word_count', 'title_shouting', 'title_no_location', 'duplicate_title', 'duplicate_description',
    ];

    /** The two checks that compare a listing with the others: they need the listings grouped by title and by description. */
    private const DUPLICATE_CHECKS = ['duplicate_title', 'duplicate_description'];

    /** The agents named in the company-wide answer as the ones with the most to fix. */
    public const WORST_AGENTS = 10;

    /** A team is a few dozen people: every member with listings is named, up to this many. */
    public const BY_MEMBER_MAX = 50;

    /** The longest a statement may run, in milliseconds, before MySQL stops it (a comment to every other database), as PublicListings. */
    private const STATEMENT_MS = 4000;

    /** The placeholders the website treats as "no project name" (filipinohomes-final: types/property.ts PLACEHOLDER_PROJECT_NAMES). */
    private const PLACEHOLDER_PROJECT_NAMES = ['nothing selected', 'n/a', 'none', ''];

    /**
     * What the website treats as live (the listing is public, its property is active, its agent's status keeps listings
     * up and they are not deleted). Written out on the joined tables: `a` is the agent. The two statuses are
     * Agent::LISTING_STATUSES, spelled out because a constant cannot call it (AgentListingStatusesTest keeps them in step).
     */
    private const LIVE = "listings.visibility = 'public' AND properties.status = 'active' AND a.status IN ('active','deactivated') AND a.deleted_at IS NULL";

    /** A listing no auditor has flagged (the Needs Improvement page leaves flagged ones to the audit). */
    private const NOT_FLAGGED = "(listings.verification_status IS NULL OR listings.verification_status <> 'flagged')";

    /** Why a listing is not indexable, in the order the website decides it: its agent, then its property, then its visibility. */
    private const NOT_INDEXABLE_REASON = "CASE WHEN a.status NOT IN ('active','deactivated') OR a.deleted_at IS NOT NULL THEN 'agent_not_active' WHEN properties.status <> 'active' THEN 'property_not_active' ELSE 'private' END";

    private const NOT_INDEXABLE_REASONS = [
        'agent_not_active' => ['the agent\'s account is not active, so the website keeps all their listings off its pages', 'Switching an agent back on is an admin\'s decision on the Agents page; nothing to edit on the listing.'],
        'property_not_active' => ['the listing is sold, rented or leased, which the website keeps out of search on purpose', 'Nothing to fix unless the status is wrong; the status is changed on the listing card.'],
        'private' => ['the listing is private, so it opens only for someone who has its link', 'Make it public if it should be found in search.'],
    ];

    /**
     * Every check: its stable key, which group it belongs to, whether it counts towards an agent's failed checks, what it
     * says in a word, what to do about it and which step of the website's listing form fixes it. The condition each one
     * applies is in conditions().
     *
     * A check that is not `scored` is reported but is not a thing to fix for most listings, so it is left out of the
     * count of failed checks that ranks agents: not indexable (a sold or a private listing is not a mistake) and no video
     * (the website makes one by itself, when it is allowed to).
     *
     * @var array<string, array{group: string, scored: bool, label: string, fix: string, where: string}>
     */
    private const CHECKS = [
        'photos_few' => [
            'group' => 'listing_content', 'scored' => true,
            'label' => 'Fewer than '.ListingQualityService::MIN_PHOTOS.' photos',
            'fix' => 'Add photos until there are at least '.ListingQualityService::MIN_PHOTOS.'; more is better.',
            'where' => 'Images step',
        ],
        'featured_photo_missing' => [
            'group' => 'listing_content', 'scored' => true,
            'label' => 'No main photo',
            'fix' => 'Choose a main photo: the one shown first in searches and when the listing is shared.',
            'where' => 'Images step',
        ],
        'description_short' => [
            'group' => 'listing_content', 'scored' => true,
            'label' => 'Description missing or under '.ListingQualityService::MIN_DESCRIPTION_CHARS.' characters',
            'fix' => 'Write a description of at least '.ListingQualityService::MIN_DESCRIPTION_CHARS.' characters: the type, the place and one distinctive fact first, then the real numbers.',
            'where' => 'SEO step',
        ],
        'amenities_missing' => [
            'group' => 'listing_content', 'scored' => true,
            'label' => 'No amenities (not asked of land)',
            'fix' => 'Tick the amenities the property has.',
            'where' => 'Attributes step',
        ],
        'map_pin' => [
            'group' => 'location', 'scored' => true,
            'label' => 'Map pin missing, outside the Philippines or swapped',
            'fix' => 'Set the pin on the map inside the Philippines; a swapped pin has its latitude and longitude the wrong way round.',
            'where' => 'Location step',
        ],
        'location_missing' => [
            'group' => 'location', 'scored' => true,
            'label' => 'No city or barangay',
            'fix' => 'Choose the city and the barangay in the address.',
            'where' => 'Location step',
        ],
        'area_missing' => [
            'group' => 'listing_data', 'scored' => true,
            'label' => 'No usable area ('.ListingQualityService::MIN_AREA_SQM.' sqm or more)',
            'fix' => 'Enter the area the form asks for, as '.ListingQualityService::MIN_AREA_SQM.' sqm or more: the floor area for a condo or a house, the lot area for land, either for commercial property.',
            'where' => 'Attributes step',
        ],
        'price_not_believable' => [
            'group' => 'listing_data', 'scored' => true,
            'label' => 'Price outside what the website accepts for its category',
            'fix' => 'Correct the price, or confirm it if it is right: a price outside the band can read "Price on request" on the website.',
            'where' => 'Attributes step',
        ],
        'ats_missing' => [
            'group' => 'authority_to_sell', 'scored' => true,
            'label' => 'No Authority to Sell on file',
            'fix' => 'Upload the Authority to Sell files and set their expiry date.',
            'where' => 'Details step (ATS files and expiry date)',
        ],
        'ats_expired' => [
            'group' => 'authority_to_sell', 'scored' => true,
            'label' => 'Authority to Sell expired',
            'fix' => 'Upload the renewed Authority to Sell and its new expiry date; an admin reviews it again.',
            'where' => 'Details step (ATS files and expiry date)',
        ],
        'ats_ending' => [
            'group' => 'authority_to_sell', 'scored' => true,
            'label' => 'Authority to Sell ends within '.MyListingsReader::ATS_WARNING_DAYS.' days',
            'fix' => 'Renew it before it ends, then upload the new file and expiry date.',
            'where' => 'Details step (ATS files and expiry date)',
        ],
        'not_audited' => [
            'group' => 'audit', 'scored' => true,
            'label' => 'Not audited yet',
            'fix' => 'Nothing to change on the listing: an auditor has not checked it yet (an admin audits it from Audit Listings).',
            'where' => 'Audit Listings (an admin audits)',
        ],
        'audit_flagged' => [
            'group' => 'audit', 'scored' => true,
            'label' => 'Flagged by an auditor',
            'fix' => 'Read the audit notes, fix what they list and save: the listing then goes back for another review.',
            'where' => 'The listing\'s edit form (the notes show at the bottom of every step)',
        ],
        'audit_sent_back' => [
            'group' => 'audit', 'scored' => true,
            'label' => 'Waiting to be audited again (Pending Re-audit)',
            'fix' => 'Nothing to change: an auditor checks it again. A listing whose Authority to Sell expired waits here until it is renewed.',
            'where' => 'Audit Listings (an admin audits)',
        ],
        'title_over_budget' => [
            // Advice, not a fault: the website cuts a long title in a search result by itself, and the 44 characters pull against the
            // 9 to 13 words the title rule asks for (almost no title fits both).
            'group' => 'seo', 'scored' => false,
            'label' => 'Title longer than '.self::TITLE_BUDGET.' characters',
            'fix' => 'Shorten the title, or put what matters in its first '.self::TITLE_BUDGET.' characters: the website cuts a title there in a search result. Editing a title never changes the listing\'s web address.',
            'where' => 'SEO step',
        ],
        'title_word_count' => [
            'group' => 'seo', 'scored' => true,
            'label' => 'Title not '.self::TITLE_MIN_WORDS.' to '.self::TITLE_MAX_WORDS.' words',
            'fix' => 'Write the title in '.self::TITLE_MIN_WORDS.' to '.self::TITLE_MAX_WORDS.' words. Editing a title never changes the listing\'s web address.',
            'where' => 'SEO step',
        ],
        'title_shouting' => [
            'group' => 'seo', 'scored' => true,
            'label' => 'Title in all capitals',
            'fix' => 'Write the title in normal capitals. Editing a title never changes the listing\'s web address.',
            'where' => 'SEO step',
        ],
        'title_exclamation' => [
            'group' => 'seo', 'scored' => true,
            'label' => 'Title with an exclamation mark',
            'fix' => 'Take the exclamation mark out of the title (and any emojis or filler). Editing a title never changes the listing\'s web address.',
            'where' => 'SEO step',
        ],
        'title_no_location' => [
            'group' => 'seo', 'scored' => true,
            'label' => 'Title does not name the place',
            'fix' => 'Name the city, or the barangay, in the title: people search by place. Editing a title never changes the listing\'s web address.',
            'where' => 'SEO step',
        ],
        'duplicate_title' => [
            'group' => 'seo', 'scored' => true,
            'label' => 'Same title as another of the agent\'s listings',
            'fix' => 'Give each listing its own title: say what is different (the unit, the floor, the view). Editing a title never changes the listing\'s web address.',
            'where' => 'SEO step',
        ],
        'duplicate_description' => [
            'group' => 'seo', 'scored' => true,
            'label' => 'Same description as another listing',
            'fix' => 'Write this listing\'s own description: search engines pass over a text they have already seen on another page.',
            'where' => 'SEO step',
        ],
        'title_category_phrase' => [
            'group' => 'seo', 'scored' => true,
            'label' => 'Title does not start with its category phrase',
            'fix' => 'Start the title with its category and a colon: "For Sale:", "For Rent:", "Foreclosed:" or "Assume Balance:". Editing a title never changes the listing\'s web address.',
            'where' => 'SEO step',
        ],
        'not_indexable' => [
            'group' => 'seo', 'scored' => false,
            'label' => 'Not indexable by search engines',
            'fix' => 'See the reason: it is private, sold, rented or leased, or its agent is not active.',
            'where' => 'Depends on the reason',
        ],
        'video_missing' => [
            'group' => 'seo', 'scored' => false,
            'label' => 'No video',
            'fix' => 'Nothing to upload: the website makes a video by itself for a public, active listing that has enough photos and a real description.',
            'where' => 'Images and SEO steps (what the video needs)',
        ],
        'project_name_placeholder' => [
            'group' => 'seo', 'scored' => true,
            'label' => 'Placeholder project name',
            'fix' => 'Enter the real development name, or mark the listing as not being in a project.',
            'where' => 'Details step',
        ],
    ];

    /** Whether the two duplicate checks are made: false after a statement with them ran too long, for the retry without them. */
    private bool $duplicates = true;

    private bool $duplicatesDropped = false;

    public function __construct(private readonly TeamDirectory $teams) {}

    /** @return list<string> every check's key */
    public static function checkKeys(): array
    {
        return array_keys(self::CHECKS);
    }

    /** @return array<string, string> key => what the check says in a word */
    public static function checkLabels(): array
    {
        return array_map(fn (array $check): string => $check['label'], self::CHECKS);
    }

    /**
     * What was actually asked: an argument that is null, empty or only spaces is one the caller left out (some clients send
     * every optional field), never a filter of its own.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function given(array $input): array
    {
        return array_filter($input, fn (mixed $value): bool => $value !== null && ! (is_string($value) && trim($value) === ''));
    }

    /**
     * An admin's scope: the whole company, narrowed to an office region, a team (the agents the reports credit to it) or
     * one agent. A team or an agent that is not there is the caller's mistake.
     *
     * @throws InvalidArgumentException
     */
    public function adminScope(?string $officeRegion, ?int $teamId, ?int $agentId): QualityScope
    {
        $ids = null;

        if ($teamId !== null) {
            if (! DB::table('teams')->where('id', $teamId)->exists()) {
                throw new InvalidArgumentException('There is no team with that id. fh_find finds a team by name.');
            }

            $ids = array_values(array_map('intval', $this->teams->members($teamId)));
        }

        if ($agentId !== null) {
            // Someone who has left FH is as gone as a removed profile (LeftCompany).
            if (! DB::table('agents')->where('id', $agentId)->whereNull('deleted_at')->exists() || LeftCompany::isLeftAgentId($agentId)) {
                throw new InvalidArgumentException('There is no agent with that id. fh_find finds an agent by name; a deleted agent, or one who has left, is not shown.');
            }

            $ids = $ids === null || in_array($agentId, $ids, true) ? [$agentId] : [];
        }

        return new QualityScope($ids, McpRole::Admin, null, $teamId, $officeRegion, false, $agentId);
    }

    // ── The counts, and the agents with the most to fix ─────────────────────

    /**
     * How many listings of the scope fail each check, out of how many, and the agents with the most to fix.
     *
     * @return array<string, mixed>
     */
    public function summary(QualityScope $scope): array
    {
        return $this->withDuplicateFallback(fn (): array => $this->summarise($scope));
    }

    /** @return array<string, mixed> */
    private function summarise(QualityScope $scope): array
    {
        $today = ReportRange::today();
        $conditions = $this->conditions($today);

        $sums = [];
        $bindings = [];

        foreach (array_keys(self::CHECKS) as $key) {
            [$sql, $own] = $this->counted($key, $conditions);
            $sums[] = "SUM(CASE WHEN {$sql} THEN 1 ELSE 0 END) AS c_{$key}";
            array_push($bindings, ...$own);
        }

        [$failed, $failedBindings] = $this->failedCount($conditions, true);
        $sums[] = "SUM(CASE WHEN {$failed} > 0 THEN 1 ELSE 0 END) AS with_problems";
        array_push($bindings, ...$failedBindings);

        foreach (array_keys(self::NOT_INDEXABLE_REASONS) as $reason) {
            $sums[] = 'SUM(CASE WHEN NOT ('.self::LIVE.') AND ('.self::NOT_INDEXABLE_REASON.") = '{$reason}' THEN 1 ELSE 0 END) AS r_{$reason}";
        }

        $row = $this->base($scope)->selectRaw(
            $this->hint().'COUNT(*) AS everything, SUM(CASE WHEN '.self::LIVE.' THEN 1 ELSE 0 END) AS live, '.implode(', ', $sums),
            $bindings,
        )->first();

        $everything = (int) ($row->everything ?? 0);
        $live = (int) ($row->live ?? 0);

        $checks = [];

        foreach (self::CHECKS as $key => $check) {
            $failing = (int) ($row->{"c_{$key}"} ?? 0);
            $outOf = $key === 'not_indexable' ? $everything : $live;

            $entry = [
                'key' => $key,
                'label' => $check['label'],
                'group' => $check['group'],
                'failing' => $failing,
                'out_of' => $outOf,
                'share_percent' => $outOf === 0 ? null : round(100 * $failing / $outOf, 1),
                'what_to_do' => $check['fix'],
                'counts_towards_failed_checks' => $check['scored'],
            ];

            if ($this->duplicatesDropped && in_array($key, self::DUPLICATE_CHECKS, true)) {
                $entry['failing'] = null;
                $entry['share_percent'] = null;
                $entry['not_made'] = true;
            }

            if ($key === 'not_indexable') {
                $entry['by_reason'] = array_map(fn (string $reason): int => (int) ($row->{"r_{$reason}"} ?? 0), array_combine(array_keys(self::NOT_INDEXABLE_REASONS), array_keys(self::NOT_INDEXABLE_REASONS)));
            }

            $checks[] = $entry;
        }

        $answer = [
            'as_of' => Carbon::now()->setTimezone(ReportRange::TZ)->toIso8601String(),
            'scope' => $this->scopeLine($scope),
            'listings' => ['live' => $live, 'not_live' => $everything - $live, 'in_scope' => $everything],
            'live_listings_with_a_problem' => (int) ($row->with_problems ?? 0),
            'checks' => $checks,
        ];

        // Who has the most to fix: the company, a region or a team names agents; one agent, or a person's own listings, do not.
        if ($live > 0 && $scope->agentId === null && ! $scope->own) {
            $limit = $scope->forTeamLeader() ? self::BY_MEMBER_MAX : self::WORST_AGENTS;
            $agents = $this->byAgent($scope, $conditions, $limit);

            $answer[$scope->forTeamLeader() ? 'by_member' : 'worst_agents'] = $agents;
        }

        if ($everything === 0) {
            $answer['note'] = 'There are no listings in this scope.';
        } elseif ($live === 0) {
            $answer['note'] = 'None of the listings in this scope is live on the website, so the content checks have nothing to count.';
        }

        return $answer + $this->notMade() + ['how_counted' => $this->howCounted(), 'links' => $this->links($scope)];
    }

    /**
     * The agents of the scope with the most failed checks, the one with most first. Only live listings, and only the
     * scored checks.
     *
     * @param  array<string, array{0: string, 1: list<mixed>}>  $conditions
     * @return list<array<string, mixed>>
     */
    private function byAgent(QualityScope $scope, array $conditions, int $limit): array
    {
        [$failed, $failedBindings] = $this->failedCount($conditions, false);

        $rows = $this->base($scope)
            ->whereRaw(self::LIVE)
            ->groupBy('listings.agent_id')
            ->selectRaw(
                $this->hint()."listings.agent_id, COUNT(*) AS live_listings, SUM({$failed}) AS failed_checks, SUM(CASE WHEN {$failed} > 0 THEN 1 ELSE 0 END) AS with_problems",
                [...$failedBindings, ...$failedBindings],
            )
            ->orderByDesc('failed_checks')
            ->orderByDesc('live_listings')
            ->orderBy('listings.agent_id')
            ->limit($limit)
            ->get();

        $names = DB::table('agents as a')
            ->leftJoin('users as au', 'au.id', '=', 'a.user_id')
            ->whereIn('a.id', $rows->pluck('agent_id')->all())
            ->get(['a.id', 'a.first_name', 'a.last_name', 'au.name as user_name'])
            ->keyBy('id');

        return $rows->map(function (object $row) use ($names, $scope): array {
            $person = $names->get($row->agent_id);

            return [
                'id' => (int) $row->agent_id,
                'name' => $this->agentName($person?->first_name, $person?->last_name, $person?->user_name, (int) $row->agent_id),
                'link' => $this->agentLink($scope, (int) $row->agent_id),
                'live_listings' => (int) $row->live_listings,
                'failed_checks' => (int) $row->failed_checks,
                'listings_with_a_problem' => (int) $row->with_problems,
            ];
        })->all();
    }

    // ── The listings that fail one check ────────────────────────────────────

    /**
     * One page of the listings that fail a check: the ones with the most failed checks first, or the newest.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException for a check or a sort that is not one of the lists
     */
    public function page(QualityScope $scope, string $check, string $sort, int $page, int $perPage): array
    {
        if (! isset(self::CHECKS[$check])) {
            throw new InvalidArgumentException('check has to be one of: '.implode(', ', self::checkKeys()).'.');
        }

        if (! in_array($sort, self::SORTS, true)) {
            throw new InvalidArgumentException('sort has to be one of: '.implode(', ', self::SORTS).'.');
        }

        return $this->withDuplicateFallback(fn (): array => $this->pageOf($scope, $check, $sort, $page, $perPage));
    }

    /** @return array<string, mixed> */
    private function pageOf(QualityScope $scope, string $check, string $sort, int $page, int $perPage): array
    {
        $today = ReportRange::today();
        $conditions = $this->conditions($today);

        [$filter, $filterBindings] = $this->counted($check, $conditions);
        $filtered = $this->base($scope)->whereRaw($filter, $filterBindings);

        $total = (int) ((clone $filtered)->selectRaw($this->hint().'COUNT(*) AS n')->first()->n ?? 0);

        [$flags, $flagBindings] = $this->flags($conditions, true);
        [$failed, $failedBindings] = $this->failedCount($conditions, true);

        $rows = $total === 0 ? [] : $this->detailed(clone $filtered, $scope)
            ->selectRaw("{$flags}, {$failed} AS failed_count", [...$flagBindings, ...$failedBindings])
            ->when($sort === 'worst', fn (Builder $q) => $q->orderByDesc('failed_count'))
            ->orderByDesc('listings.id')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (object $row): array => $this->listRow($row, $scope, $today))
            ->all();

        $answer = [
            'as_of' => Carbon::now()->setTimezone(ReportRange::TZ)->toIso8601String(),
            'scope' => $this->scopeLine($scope),
            'check' => ['key' => $check, 'label' => self::CHECKS[$check]['label'], 'what_to_do' => self::CHECKS[$check]['fix'], 'where' => self::CHECKS[$check]['where']],
            'sorted_by' => $sort,
            'paging' => McpPage::meta($total, $page, $perPage),
            'count' => count($rows),
            'rows' => $rows,
        ];

        if ($total === 0) {
            $answer['note'] = $this->duplicatesDropped && in_array($check, self::DUPLICATE_CHECKS, true)
                ? 'That check could not be made just now: comparing every listing with the others took too long. Ask again in a moment.'
                : 'No listing in this scope fails that check.';
        }

        return $answer + $this->notMade() + ['how_counted' => $this->howCounted(), 'links' => $this->links($scope)];
    }

    /**
     * @return array<string, mixed>
     */
    private function listRow(object $row, QualityScope $scope, string $today): array
    {
        $failed = array_values(array_filter(self::checkKeys(), fn (string $key): bool => (int) ($row->{"f_{$key}"} ?? 0) === 1));
        $live = $this->isLive($row);

        $out = [
            'id' => (int) $row->id,
            'code' => $row->code,
            'name' => $row->name,
            'category' => $row->category,
            'type' => $row->type,
            'price' => PublicListings::money($row->price),
            'status' => $row->property_status,
            'visibility' => $row->visibility,
            'on_the_website' => $live,
            'failed_checks' => $failed,
        ];

        if ($scope->namesAgents()) {
            $out['agent'] = [
                'id' => (int) $row->agent_id,
                'name' => $this->agentName($row->agent_first_name, $row->agent_last_name, $row->agent_user_name, (int) $row->agent_id),
                'link' => $this->agentLink($scope, (int) $row->agent_id),
            ];
        }

        if (in_array('not_indexable', $failed, true)) {
            $out['not_indexable_because'] = $this->reasonSentence((string) $row->index_reason);
        }

        $out['link'] = $this->rowLink($row, $scope);
        $out['links'] = $this->rowLinks($row, $scope);

        return $out;
    }

    // ── One listing in full ─────────────────────────────────────────────────

    /**
     * One listing with every check, passed or failed, and what to do about each one that failed.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when it is not one of the scope's listings (or not a listing at all: the same answer)
     */
    public function one(QualityScope $scope, int $listingId): array
    {
        return $this->withDuplicateFallback(fn (): array => $this->oneOf($scope, $listingId));
    }

    /** @return array<string, mixed> */
    private function oneOf(QualityScope $scope, int $listingId): array
    {
        $today = ReportRange::today();
        $conditions = $this->conditions($today);

        [$flags, $flagBindings] = $this->flags($conditions, false);

        $row = $this->detailed($this->base($scope)->where('listings.id', $listingId), $scope)
            ->selectRaw($flags, $flagBindings)
            ->first();

        if ($row === null) {
            throw new InvalidArgumentException($scope->own
                ? "There is no listing of yours with id {$listingId}. my_listing_quality with a check lists them."
                : ($scope->role === McpRole::Admin
                    ? "There is no listing with id {$listingId}. fh_find finds one by name or code; a deleted listing is not shown."
                    : "There is no listing with id {$listingId} among your team's listings. team_listing_quality with a check lists them."));
        }

        $live = $this->isLive($row);
        $checks = [];
        $failed = [];

        $notMade = 0;

        foreach (self::CHECKS as $key => $check) {
            $fails = (int) ($row->{"f_{$key}"} ?? 0) === 1;

            if ($this->duplicatesDropped && in_array($key, self::DUPLICATE_CHECKS, true)) {
                $notMade++;
                $checks[] = ['key' => $key, 'label' => $check['label'], 'group' => $check['group'], 'passed' => null, 'detail' => 'Could not be checked just now: comparing every listing with the others took too long.'];

                continue;
            }

            $entry = ['key' => $key, 'label' => $check['label'], 'group' => $check['group'], 'passed' => ! $fails];
            $fact = $this->detail($key, $row, $fails, $today);

            if ($fact !== null) {
                $entry['detail'] = $fact;
            }

            if ($fails) {
                $failed[] = $key;
                $entry['what_to_do'] = $key === 'not_indexable' ? self::NOT_INDEXABLE_REASONS[(string) $row->index_reason][1] : $check['fix'];
                $entry['where'] = $check['where'];
            }

            $checks[] = $entry;
        }

        $listing = [
            'id' => (int) $row->id,
            'code' => $row->code,
            'name' => $row->name,
            'category' => $row->category,
            'type' => $row->type,
            'subtype' => $row->subtype,
            'status' => $row->property_status,
            'visibility' => $row->visibility,
            'price' => PublicListings::money($row->price),
            'on_the_website' => $live,
        ];

        if ($scope->namesAgents()) {
            $listing['agent'] = [
                'id' => (int) $row->agent_id,
                'name' => $this->agentName($row->agent_first_name, $row->agent_last_name, $row->agent_user_name, (int) $row->agent_id),
                'link' => $this->agentLink($scope, (int) $row->agent_id),
            ];
        }

        $answer = [
            'as_of' => Carbon::now()->setTimezone(ReportRange::TZ)->toIso8601String(),
            'listing' => $listing,
            'counted_in_the_totals' => $live,
        ];

        if (! $live) {
            $answer['note'] = 'This listing is not live on the website ('.$this->reasonSentence((string) $row->index_reason).'), so the totals and the lists leave it out. Every check is shown here as it stands.';
        } elseif ($row->verification_status === 'flagged') {
            $answer['note'] = 'An auditor flagged this listing, so the totals, the lists and the website\'s Needs Improvement page leave out the checks they share while it is with its agent for the audit. Every check is shown here as it stands.';
        }

        return $answer + $this->notMade() + [
            'failed_checks' => $failed,
            'passed' => count(self::CHECKS) - count($failed) - $notMade,
            'checks' => $checks,
            'measured' => [
                'photos' => (int) $row->photo_count,
                // A length: the description itself is the agent's text and is never given.
                'description_characters' => (int) $row->description_chars,
                'title_characters' => (int) $row->title_chars,
                'title_words' => (int) $row->title_words,
                'floor_area_sqm' => PublicListings::area($row->floor_area),
                'lot_area_sqm' => PublicListings::area($row->lot_area),
                'amenities' => (int) $row->amenity_count,
                'authority_to_sell' => $this->atsFacts($row, $today),
            ],
            'how_counted' => $this->howCounted(),
            'link' => $this->rowLink($row, $scope),
            'links' => $this->rowLinks($row, $scope),
        ];
    }

    // ── The conditions: one named SQL rule for each check ───────────────────

    /**
     * Each check's failing condition, with its bindings. A listing fails a check when its condition is true. Every
     * condition is on the joined tables of base(): listings, properties, `pa` (the property's attributes), `pst` (its
     * subtype), `pt` (its type) and categories. The source of each rule is named on it.
     *
     * @return array<string, array{0: string, 1: list<mixed>}>
     */
    private function conditions(string $today): array
    {
        $soon = Carbon::parse($today, ReportRange::TZ)->addDays(MyListingsReader::ATS_WARNING_DAYS)->toDateString();
        $minArea = ListingQualityService::MIN_AREA_SQM;

        // The pin: the Philippines as a box (PhilippinePin), read out of geo_coordinates by the same helpers the Listing Insights use.
        $lat = '('.$this->geoLat().')';
        $lng = '('.$this->geoLng().')';
        [$south, $north, $west, $east] = [PhilippinePin::SOUTH, PhilippinePin::NORTH, PhilippinePin::WEST, PhilippinePin::EAST];

        [$believable, $priceBindings] = ListingPriceRules::believableSql(ListingFeedSwitch::approvedPrices());

        $title = "COALESCE(listings.name, '')";
        $noFloor = "(COALESCE(pa.floor_area, 0) < {$minArea})";
        $noLot = "(COALESCE(pa.lot_area, 0) < {$minArea})";
        // "Cebu City" and "City of Naga" are named in a title as "Cebu" and "Naga"; "Lagao (1st & 3rd)" as "Lagao".
        $city = "LOWER(TRIM(REPLACE(REPLACE(c.name, ' City', ''), 'City of ', '')))";
        $barangay = "LOWER(TRIM(CASE WHEN INSTR(addr_b.name, '(') > 1 THEN SUBSTR(addr_b.name, 1, INSTR(addr_b.name, '(') - 1) ELSE addr_b.name END))";

        return [
            // ListingQualityService::MIN_PHOTOS: fewer than five photos (the gallery, properties.photos).
            'photos_few' => ['COALESCE('.$this->jsonLengthExpr('properties.photos').', 0) < '.ListingQualityService::MIN_PHOTOS, []],

            // The main photo (listings.featured_photo is a JSON list of one address): none chosen (the Needs Improvement page's rule).
            'featured_photo_missing' => ['COALESCE('.$this->jsonLengthExpr('listings.featured_photo').', 0) < 1', []],

            // ListingQualityService::MIN_DESCRIPTION_CHARS, counted as ListingQualityService counts it.
            'description_short' => [$this->charLengthExpr("COALESCE(properties.description, '')").' < '.ListingQualityService::MIN_DESCRIPTION_CHARS, []],

            // The create form's own rule (listingIssues.ts): amenities are needed for every property type except Land.
            'amenities_missing' => ["COALESCE(pt.name, '') <> 'Land' AND COALESCE(".$this->jsonLengthExpr('properties.amenities').', 0) = 0', []],

            // PhilippinePin: no pin (empty, or a zero), or a pin outside the box (which includes one with its latitude and longitude swapped).
            'map_pin' => ["{$lat} IS NULL OR {$lng} IS NULL OR {$lat} = 0 OR {$lng} = 0 OR {$lat} NOT BETWEEN {$south} AND {$north} OR {$lng} NOT BETWEEN {$west} AND {$east}", []],

            // The area field the listing form shows for the type, at the 10 sqm of ListingQualityService (MIN_AREA_SQM): the lot area for Land, the
            // floor area for a condo or a house, either one for Commercial (the Needs Improvement page's rule). Bedrooms are not a check: the form
            // does not ask them of most condos, and 0 is an answer it accepts.
            'area_missing' => ["CASE WHEN COALESCE(pt.name, '') = 'Land' THEN {$noLot} WHEN COALESCE(pt.name, '') = 'Commercial' THEN ({$noFloor} AND {$noLot}) ELSE {$noFloor} END = 1", []],

            // The address names no city (the property's own city, or its barangay's).
            'location_missing' => ['c.id IS NULL', []],

            // ListingPriceRules::believableSql(), with the prices their agents confirmed, as every other caller asks for it.
            'price_not_believable' => ["NOT {$believable}", $priceBindings],

            // MetricEngine 'ats.none': no Authority to Sell file was uploaded. The status alone means nothing (every property starts "approve").
            'ats_missing' => ['COALESCE(properties.has_ats_files, 0) <> 1', []],

            // An Authority to Sell on file that is marked expired, or whose date has come (today counts: the Needs Improvement page's rule; the
            // stored status moves to expired only when the property is saved, so the date is compared too).
            'ats_expired' => ["COALESCE(properties.has_ats_files, 0) = 1 AND (COALESCE(properties.ats_status, '') = 'expired' OR (properties.ats_expiration_date IS NOT NULL AND properties.ats_expiration_date <= ?))", [$today]],

            // Approved, and ending from tomorrow to the end of the warning days (MyListingsReader::ATS_WARNING_DAYS, MetricEngine 'ats.expiring_30d'); today is expired.
            'ats_ending' => ["properties.has_ats_files = 1 AND properties.ats_status = 'approve' AND properties.ats_expiration_date > ? AND properties.ats_expiration_date <= ?", [$today, $soon]],

            // listings.verification_status, as MyListingsReader reads it.
            'not_audited' => ['listings.verification_status IS NULL', []],
            'audit_flagged' => ["listings.verification_status = 'flagged'", []],
            'audit_sent_back' => ["listings.verification_status = 'pending_review'", []],

            // The website's search-result budget for a title (TITLE_BUDGET).
            'title_over_budget' => [$this->charLengthExpr($title).' > '.self::TITLE_BUDGET, []],

            // The title length the Needs Improvement page asks for: five to eighteen words (counted by the spaces between them).
            'title_word_count' => [$this->titleWords($title).' < '.self::TITLE_MIN_WORDS.' OR '.$this->titleWords($title).' > '.self::TITLE_MAX_WORDS, []],

            // The title rule in McpInstructions: no capitals for emphasis, no exclamation marks.
            'title_shouting' => [$this->titleCaps($title), []],
            'title_exclamation' => [$this->titleBang($title), []],

            // A title that names neither the city nor the barangay (the Needs Improvement page's rule; a listing with no city is a check of its own).
            'title_no_location' => ["c.id IS NOT NULL AND INSTR(LOWER({$title}), {$city}) = 0 AND (addr_b.id IS NULL OR INSTR(LOWER({$title}), {$barangay}) = 0)", []],

            // The same title used more than once by one agent, and a real description that more than one listing carries (live listings: base() joins them).
            'duplicate_title' => [$this->duplicates ? 'dup_t.title_key IS NOT NULL' : '0 = 1', []],
            'duplicate_description' => [$this->duplicates ? 'dup_d.description_key IS NOT NULL' : '0 = 1', []],

            // The title rule in McpInstructions: it starts with its own category and a colon ("For Sale:").
            'title_category_phrase' => ["NOT (INSTR(LOWER(LTRIM({$title})), LOWER(categories.name)) = 1 AND SUBSTR(LTRIM({$title}), LENGTH(categories.name) + 1, 1) = ':')", []],

            // The listing page's noindex rule (filipinohomes-final: (properties)/[category]/page.tsx generateMetadata): not indexed while it is
            // private, its property is not active, or its agent is not active. The audit status does not decide it.
            'not_indexable' => ['NOT ('.self::LIVE.')', []],

            // listings.youtube_video_id: the website's automatic video (ProcessYoutubeUploads) has not been made for it.
            'video_missing' => ["COALESCE(listings.youtube_video_id, '') = ''", []],

            // The website's own list of placeholders for a project name (types/property.ts), on a listing that is in a project.
            'project_name_placeholder' => ['properties.is_project = 1 AND LOWER(TRIM(COALESCE(properties.name, \'\'))) IN (\''.implode("', '", self::PLACEHOLDER_PROJECT_NAMES).'\')', []],
        ];
    }

    /**
     * The condition under which a listing COUNTS as failing a check: it is live and fails it (the indexing check is the
     * exception: it counts the listings that are not live).
     *
     * @param  array<string, array{0: string, 1: list<mixed>}>  $conditions
     * @return array{0: string, 1: list<mixed>}
     */
    private function counted(string $key, array $conditions): array
    {
        [$sql, $bindings] = $conditions[$key];

        if ($key === 'not_indexable') {
            return [$sql, $bindings];
        }

        return in_array($key, self::SHARED_WITH_NEEDS_IMPROVEMENT, true)
            ? ['('.self::LIVE.') AND '.self::NOT_FLAGGED." AND ({$sql})", $bindings]
            : ['('.self::LIVE.") AND ({$sql})", $bindings];
    }

    /**
     * How many of the scored checks a listing fails, as one SQL number.
     *
     * @param  array<string, array{0: string, 1: list<mixed>}>  $conditions
     * @param  bool  $onlyLive  count only on a live listing (when the query does not already hold to live listings)
     * @return array{0: string, 1: list<mixed>}
     */
    private function failedCount(array $conditions, bool $onlyLive): array
    {
        $parts = [];
        $bindings = [];

        foreach (self::CHECKS as $key => $check) {
            if (! $check['scored']) {
                continue;
            }

            [$sql, $own] = $onlyLive ? $this->counted($key, $conditions) : $conditions[$key];

            // The listings of this query are live already; the ones an auditor flagged are still left out of the shared checks.
            if (! $onlyLive && in_array($key, self::SHARED_WITH_NEEDS_IMPROVEMENT, true)) {
                $sql = self::NOT_FLAGGED." AND ({$sql})";
            }

            $parts[] = "(CASE WHEN {$sql} THEN 1 ELSE 0 END)";
            array_push($bindings, ...$own);
        }

        return ['('.implode(' + ', $parts).')', $bindings];
    }

    /**
     * Every check as a 0 or a 1 column, f_<key>. Counted: the listing is live and fails it. Not counted (one listing in
     * full): the condition as it stands, whether the listing is live or not.
     *
     * @param  array<string, array{0: string, 1: list<mixed>}>  $conditions
     * @return array{0: string, 1: list<mixed>}
     */
    private function flags(array $conditions, bool $counted): array
    {
        $parts = [];
        $bindings = [];

        foreach (self::CHECKS as $key => $check) {
            [$sql, $own] = $counted ? $this->counted($key, $conditions) : $conditions[$key];
            $parts[] = "CASE WHEN {$sql} THEN 1 ELSE 0 END AS f_{$key}";
            array_push($bindings, ...$own);
        }

        return [implode(', ', $parts), $bindings];
    }

    // ── The queries ─────────────────────────────────────────────────────────

    /**
     * The scope's listings that are not deleted, with the property, its category, its attributes, subtype and type, and
     * its agent: the agent scope first (the listings' agent index leads when there is one). A listing whose agent has left FH
     * (LeftCompany) is in no count, list or agent ranking.
     */
    private function base(QualityScope $scope): Builder
    {
        $query = LeftCompany::excludeAgents(DB::table('listings'), 'listings.agent_id')
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->join('categories', 'categories.id', '=', 'listings.category_id')
            ->join('agents as a', 'a.id', '=', 'listings.agent_id')
            // As on the website (PublicListings): a listing needs its attributes row.
            ->join('property_attributes as pa', 'pa.id', '=', 'properties.property_attribute_id')
            ->leftJoin('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
            ->leftJoin('property_types as pt', 'pt.id', '=', 'pst.property_type_id')
            // The city, left-joined so that its absence shows (the property's own city, else its barangay's).
            ->leftJoin('barangays as addr_b', 'addr_b.id', '=', 'properties.address_id')
            ->leftJoin('cities as c', 'c.id', '=', DB::raw('COALESCE(properties.geo_city_id, addr_b.city_id)'))
            ->whereNull('listings.deleted_at')
            ->whereNull('properties.deleted_at')
            ->whereNull('pa.deleted_at')
            // A listing whose property was marked deleted (a status, not a soft delete) is gone for everyone.
            ->where('properties.status', '!=', 'deleted');

        if ($this->duplicates) {
            $this->joinDuplicates($query);
        }

        if ($scope->agentIds !== null) {
            $query->whereIn('listings.agent_id', $scope->agentIds);
        }

        if ($scope->officeRegion === 'unassigned') {
            // An agent with no office region, or one that is not an office region (ReportContext::officeOf()).
            $query->where(fn (Builder $any) => $any->whereNull('a.region')->orWhereNotIn('a.region', OfficeRegionMap::REGIONS));
        } elseif ($scope->officeRegion !== null) {
            $query->where('a.region', $scope->officeRegion);
        }

        return $query;
    }

    /**
     * The two sets the duplicate checks read, joined in so that each check stays a plain condition: the titles one agent uses more than
     * once, and the real descriptions more than one listing carries. Both are counted over the live listings, as the Needs Improvement
     * page counts them.
     */
    private function joinDuplicates(Builder $query): void
    {
        $live = fn (string $l, string $p, string $agent): Builder => DB::table("listings as {$l}")
            ->join("properties as {$p}", "{$p}.id", '=', "{$l}.property_id")
            ->join("agents as {$agent}", "{$agent}.id", '=', "{$l}.agent_id")
            ->whereNull("{$l}.deleted_at")
            ->whereNull("{$p}.deleted_at")
            ->whereNull("{$agent}.deleted_at")
            ->where("{$agent}.status", 'active')
            ->where("{$p}.status", 'active')
            ->where("{$l}.visibility", 'public');

        $sameTitle = $live('l2', 'p2', 'a2')
            ->selectRaw('l2.agent_id AS agent_id, LOWER(TRIM(l2.name)) AS title_key')
            ->whereRaw("TRIM(COALESCE(l2.name, '')) <> ''")
            ->groupByRaw('l2.agent_id, LOWER(TRIM(l2.name))')
            ->havingRaw('COUNT(*) > 1');

        $sameDescription = $live('l3', 'p3', 'a3')
            ->selectRaw('p3.description AS description_key')
            ->whereRaw($this->charLengthExpr("COALESCE(p3.description, '')").' >= '.ListingQualityService::MIN_DESCRIPTION_CHARS)
            ->groupBy('p3.description')
            ->havingRaw('COUNT(*) > 1');

        $query
            ->leftJoinSub($sameTitle, 'dup_t', fn ($join) => $join->on('dup_t.agent_id', '=', 'listings.agent_id')->on('dup_t.title_key', '=', DB::raw('LOWER(TRIM(listings.name))')))
            ->leftJoinSub($sameDescription, 'dup_d', 'dup_d.description_key', '=', 'properties.description');
    }

    /**
     * Runs a read that uses base() with the duplicate checks; if MySQL stops it for running too long, runs it again without them (they are
     * then reported as not made) so that one slow comparison does not cost the whole answer.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private function withDuplicateFallback(callable $read): mixed
    {
        $this->duplicates = true;
        $this->duplicatesDropped = false;

        try {
            return $read();
        } catch (QueryException $e) {
            if (! str_contains($e->getMessage(), 'maximum statement execution time')) {
                throw $e;
            }

            report($e);
            $this->duplicates = false;
            $this->duplicatesDropped = true;

            return $read();
        }
    }

    /** @return array<string, mixed> what an answer says when the duplicate checks could not be made (nothing when they were) */
    private function notMade(): array
    {
        return $this->duplicatesDropped
            ? ['checks_not_made' => self::DUPLICATE_CHECKS, 'checks_not_made_because' => 'Comparing every listing with the others took too long just now. Ask again in a moment; every other check is counted.']
            : [];
    }

    /**
     * base() with the columns a row of an answer is made of, and the agent's name. Named one by one: no `*`, and none that
     * holds a contact detail, a photo address, a street address or the text of a description.
     */
    private function detailed(Builder $query, QualityScope $scope): Builder
    {
        $title = "COALESCE(listings.name, '')";

        return $query
            ->leftJoin('users as au', 'au.id', '=', 'a.user_id')
            ->selectRaw($this->hint().implode(', ', [
                'listings.id', 'listings.code', 'listings.name', 'listings.slug', 'listings.price', 'listings.visibility',
                'listings.agent_id', 'listings.verification_status',
                'properties.status AS property_status', 'properties.has_ats_files', 'properties.ats_status', 'properties.ats_expiration_date',
                'categories.name AS category', 'pt.name AS type', 'pst.name AS subtype',
                'pa.floor_area', 'pa.lot_area',
                'a.first_name AS agent_first_name', 'a.last_name AS agent_last_name', 'au.name AS agent_user_name',
                'a.status AS agent_status', 'a.deleted_at AS agent_deleted_at',
                $this->jsonLengthExpr('properties.photos').' AS photo_count',
                'COALESCE('.$this->jsonLengthExpr('properties.amenities').', 0) AS amenity_count',
                $this->charLengthExpr("COALESCE(properties.description, '')").' AS description_chars',
                $this->charLengthExpr($title).' AS title_chars',
                $this->titleWords($title).' AS title_words',
                "CASE WHEN {$this->titleCaps($title)} THEN 1 ELSE 0 END AS title_caps",
                "CASE WHEN {$this->titleBang($title)} THEN 1 ELSE 0 END AS title_bang",
                "CASE WHEN ({$this->geoLat()}) IS NULL OR ({$this->geoLng()}) IS NULL OR ({$this->geoLat()}) = 0 OR ({$this->geoLng()}) = 0 THEN 'missing'"
                    .' WHEN ('.$this->geoLng().') BETWEEN '.PhilippinePin::SOUTH.' AND '.PhilippinePin::NORTH.' AND ('.$this->geoLat().') BETWEEN '.PhilippinePin::WEST.' AND '.PhilippinePin::EAST." THEN 'swapped' ELSE 'outside' END AS pin_reason",
                self::NOT_INDEXABLE_REASON.' AS index_reason',
            ]));
    }

    /** The optimizer hint that ends a statement MySQL has run too long (a comment to every other database). */
    private function hint(): string
    {
        return '/*+ MAX_EXECUTION_TIME('.self::STATEMENT_MS.') */ ';
    }

    // ── SQL pieces that differ by database ──────────────────────────────────

    /** The first text of a JSON list column, as text (NULL when there is none). */
    private function jsonFirstTextExpr(string $column): string
    {
        return $this->isSqlite()
            ? "json_extract({$column}, '\$[0]')"
            : "JSON_UNQUOTE(JSON_EXTRACT({$column}, '\$[0]'))";
    }

    /** How many words a title has, counted by the spaces between them, as the Needs Improvement page counts them. */
    private function titleWords(string $title): string
    {
        $clean = "TRIM({$title})";

        return "(LENGTH({$clean}) - LENGTH(REPLACE({$clean}, ' ', '')) + 1)";
    }

    /**
     * A title that is in capitals: it has a letter that has two cases, and is the same as its upper case. Compared by
     * the bytes (HEX), because MySQL's default collation does not tell upper from lower case.
     */
    private function titleCaps(string $title): string
    {
        return "(HEX(LOWER({$title})) <> HEX(UPPER({$title})) AND HEX({$title}) = HEX(UPPER({$title})))";
    }

    /** A title with an exclamation mark in it. */
    private function titleBang(string $title): string
    {
        return "(INSTR({$title}, '!') > 0)";
    }

    // ── Facts and sentences ─────────────────────────────────────────────────

    /** Whether the row is live on the website: the same rule as LIVE, from the columns the row carries (on the website, and still available). */
    private function isLive(object $row): bool
    {
        return $this->onWebsite($row) && $row->property_status === 'active';
    }

    /** What a check found on this listing, in a sentence, whether it failed or not; null when there is nothing to say. */
    private function detail(string $key, object $row, bool $failed, string $today): ?string
    {
        $photos = (int) $row->photo_count;
        $description = (int) $row->description_chars;
        $titleChars = (int) $row->title_chars;
        $words = (int) $row->title_words;

        return match ($key) {
            'photos_few' => $failed
                ? sprintf('%d %s; at least %d are needed.', $photos, $photos === 1 ? 'photo' : 'photos', ListingQualityService::MIN_PHOTOS)
                : sprintf('%d photos.', $photos),
            'featured_photo_missing' => $failed ? 'No main photo is chosen.' : null,
            'description_short' => $failed
                ? ($description === 0 ? 'There is no description.' : sprintf('%d characters; at least %d are needed.', $description, ListingQualityService::MIN_DESCRIPTION_CHARS))
                : sprintf('%d characters.', $description),
            'amenities_missing' => $failed ? 'No amenity is ticked.' : null,
            'map_pin' => $failed ? match ((string) $row->pin_reason) {
                'missing' => 'No map pin is set.',
                'swapped' => 'The pin\'s latitude and longitude are the wrong way round: swapped, it would be in the Philippines.',
                default => 'The pin is outside the Philippines.',
            } : null,
            'location_missing' => $failed ? 'The address names no city.' : null,
            'area_missing' => $failed ? match ((string) $row->type) {
                'Land' => sprintf('No lot area of %d sqm or more.', ListingQualityService::MIN_AREA_SQM),
                'Commercial' => sprintf('Neither a floor area nor a lot area of %d sqm or more.', ListingQualityService::MIN_AREA_SQM),
                default => sprintf('No floor area of %d sqm or more.', ListingQualityService::MIN_AREA_SQM),
            } : null,
            'price_not_believable' => $failed ? $this->priceSentence($row) : null,
            'ats_missing' => $failed ? 'No Authority to Sell file is on record.' : null,
            'ats_expired' => $failed ? $this->atsSentence($row, $today, expired: true) : null,
            'ats_ending' => $failed ? $this->atsSentence($row, $today, expired: false) : null,
            'not_audited' => $failed ? 'Nobody has audited it yet.' : null,
            'audit_flagged' => $failed ? 'An auditor flagged it; the audit notes say what to fix.' : null,
            'audit_sent_back' => $failed ? 'It is waiting for an auditor to check it again.' : null,
            'title_over_budget' => $failed ? sprintf('%d characters; the website shows the first %d in a search result.', $titleChars, self::TITLE_BUDGET) : sprintf('%d characters.', $titleChars),
            'title_word_count' => $failed ? sprintf('%d words; %d to %d are asked for.', $words, self::TITLE_MIN_WORDS, self::TITLE_MAX_WORDS) : sprintf('%d words.', $words),
            'title_shouting' => $failed ? 'The title is in capitals.' : null,
            'title_exclamation' => $failed ? 'The title has an exclamation mark.' : null,
            'title_no_location' => $failed ? 'The title says neither the city nor the barangay.' : null,
            'duplicate_title' => $failed ? 'Another live listing of the same agent has this title.' : null,
            'duplicate_description' => $failed ? 'Another live listing has this description.' : null,
            'title_category_phrase' => $failed ? sprintf('The title does not start with "%s:".', $row->category) : null,
            'not_indexable' => $failed ? ucfirst(self::NOT_INDEXABLE_REASONS[(string) $row->index_reason][0]).'.' : null,
            'video_missing' => $failed ? 'No video has been made for it.' : null,
            'project_name_placeholder' => $failed ? 'The project name is a placeholder, not a development\'s name.' : null,
            default => null,
        };
    }

    /** @return array{status: string, expires_on: string|null, days_left: int|null} the Authority to Sell as its state and its date, never a file */
    private function atsFacts(object $row, string $today): array
    {
        if (! (bool) $row->has_ats_files) {
            return ['status' => 'none', 'expires_on' => null, 'days_left' => null];
        }

        $expires = $row->ats_expiration_date === null || $row->ats_expiration_date === '' ? null : substr((string) $row->ats_expiration_date, 0, 10);
        $left = $expires === null ? null : (int) round(Carbon::parse($today, ReportRange::TZ)->startOfDay()->diffInDays(Carbon::parse($expires, ReportRange::TZ)->startOfDay(), false));

        return [
            'status' => $row->ats_status === 'approve' ? 'approved' : ($row->ats_status === null ? 'unknown' : (string) $row->ats_status),
            'expires_on' => $expires,
            'days_left' => $left,
        ];
    }

    private function atsSentence(object $row, string $today, bool $expired): string
    {
        $ats = $this->atsFacts($row, $today);
        $left = $ats['days_left'];

        if ($expired) {
            if ($left === 0) {
                return 'It ends today ('.$ats['expires_on'].'), which counts as expired.';
            }

            return $left !== null && $left < 0
                ? 'It expired '.($left === -1 ? '1 day' : abs($left).' days').' ago ('.$ats['expires_on'].').'
                : 'It is marked expired.';
        }

        return $left === 0
            ? 'It ends today ('.$ats['expires_on'].').'
            : 'It ends in '.($left === 1 ? '1 day' : "{$left} days").' ('.$ats['expires_on'].').';
    }

    private function priceSentence(object $row): string
    {
        [$low, $high] = match (ListingPriceRules::kindOf((string) $row->category)) {
            'rent' => [ListingPriceRules::RENT_PRICE_FLOOR, ListingPriceRules::RENT_PRICE_CEILING],
            'assume' => [ListingPriceRules::ASSUME_FLOOR, ListingPriceRules::SALE_PRICE_CEILING],
            default => [ListingPriceRules::SALE_PRICE_FLOOR, ListingPriceRules::SALE_PRICE_CEILING],
        };

        $price = PublicListings::money($row->price);

        return ($price === null || $price <= 0 ? 'There is no price' : 'The price is '.number_format((float) $price, 0, '.', ','))
            .'; the website accepts '.number_format($low, 0, '.', ',').' to '.number_format($high, 0, '.', ',').' for '.$row->category
            .(ListingPriceRules::kindOf((string) $row->category) === 'assume' ? ' (the price of an Assume Balance listing is the cash-out)' : '').' unless the agent confirmed it.';
    }

    private function reasonSentence(string $reason): string
    {
        return self::NOT_INDEXABLE_REASONS[$reason][0] ?? 'it is not indexable';
    }

    private function agentName(?string $first, ?string $last, ?string $userName, int $id): string
    {
        $name = trim(trim((string) $first).' '.trim((string) $last));

        return $name !== '' ? $name : (trim((string) $userName) !== '' ? trim((string) $userName) : 'Agent '.$id);
    }

    // ── What an answer says about itself ────────────────────────────────────

    /** @return array<string, mixed> */
    private function scopeLine(QualityScope $scope): array
    {
        if ($scope->own) {
            return ['of' => 'your own listings'];
        }

        if ($scope->forTeamLeader()) {
            return [
                'of' => count((array) $scope->agentIds) === 1 && $scope->agentId !== null ? 'one agent of your team' : 'your team',
                'team' => ['id' => $scope->teamId, 'name' => $this->teams->name($scope->teamId)],
                'agents' => count((array) $scope->agentIds),
            ];
        }

        $line = ['of' => 'the whole company'];

        if ($scope->officeRegion !== null) {
            $line['of'] = 'an office region';
            $line['office_region'] = $scope->officeRegion === 'unassigned' ? 'No office region' : OfficeRegionMap::label($scope->officeRegion);
        }

        if ($scope->teamId !== null) {
            $line['of'] = 'a team';
            $line['team'] = ['id' => $scope->teamId, 'name' => $this->teams->name($scope->teamId)];
        }

        if ($scope->agentId !== null) {
            $person = DB::table('agents as a')->leftJoin('users as au', 'au.id', '=', 'a.user_id')->where('a.id', $scope->agentId)
                ->first(['a.first_name', 'a.last_name', 'au.name as user_name']);
            $line['of'] = 'one agent';
            $line['agent'] = ['id' => $scope->agentId, 'name' => $this->agentName($person?->first_name, $person?->last_name, $person?->user_name, $scope->agentId)];
        }

        return $line;
    }

    /** @return list<string> */
    private function howCounted(): array
    {
        return [
            'The content, price, Authority to Sell, audit and title checks count only listings that are live on the website: public, with an active property (not sold, rented or leased) and an active agent, and not deleted. A private, sold or switched-off listing is not asked to have five photos.',
            'Not indexable is the exception: it counts every listing that is not deleted, and says why it is not in search (the agent is not active, the property is sold, rented or leased, or the listing is private; one reason, in that order). The audit status does not decide indexing: a flagged listing is indexed like any other.',
            'Rules: fewer than '.ListingQualityService::MIN_PHOTOS.' photos or no main photo; a description under '.ListingQualityService::MIN_DESCRIPTION_CHARS.' characters; a map pin that is missing, outside the Philippines or swapped; no city or barangay; no area of '.ListingQualityService::MIN_AREA_SQM.' sqm in the field the form asks for (floor for a condo or house, lot for land, either for commercial); a price outside the band the website accepts for its category (unless the agent confirmed it); no amenities (not for land); no Authority to Sell file, one expired (marked expired, or its date today or past) or ending within '.MyListingsReader::ATS_WARNING_DAYS.' Manila days; not audited, flagged or sent back; a title outside '.self::TITLE_MIN_WORDS.' to '.self::TITLE_MAX_WORDS.' words, in capitals, with an exclamation mark, not naming the city or the barangay, not starting with its category and a colon, the same as another of the agent\'s listings, or over '.self::TITLE_BUDGET.' characters (the website\'s search-result budget, advice only); a description another listing also has; no video; a placeholder project name.',
            'Bedrooms are not a check: the listing form does not ask them of most condos, and 0 is an answer it accepts.',
            'The checks the website\'s Needs Improvement page also makes (photos, main photo, description, pin, city, area, price, expired Authority to Sell, and the title checks other than the exclamation mark and the category phrase) leave out a listing an auditor flagged, as that page does, so Claude and the page name the same listings. That page is where an AI-suggested title or description can be asked for.',
            'failed_checks counts the checks that are things to fix; not indexable and no video are reported but left out of it (a sold listing is not a mistake, and the website makes the video by itself). The title checks look at the title as a whole: a title with one word in capitals is not caught. A title or a description counts as a duplicate only against the live listings.',
            'Nothing here is a photo address, a contact detail, a street address or the text of a description: only counts, ids, names and lengths.',
        ];
    }

    /** @return array<string, string|null> */
    private function links(QualityScope $scope): array
    {
        if ($scope->own) {
            return ['my_listings' => McpLinks::myListings(), 'needs_improvement' => McpLinks::needsImprovement(McpRole::Agent)];
        }

        if ($scope->forTeamLeader()) {
            return ['team_listings' => McpLinks::teamListings(), 'needs_improvement' => McpLinks::needsImprovement(McpRole::Agent, team: true)];
        }

        return ['listing_insights' => McpLinks::adminListingInsights(), 'needs_improvement' => McpLinks::needsImprovement(McpRole::Admin)];
    }

    /**
     * The one link to show for a listing (RecordLinks): its public page while the website lists it, which a sold or
     * rented listing that is still public is (its page opens, though the checks leave it out as not live); otherwise the
     * admin's read view, its own agent's edit form, or the team's audit view for a leader looking at a member's listing.
     */
    private function rowLink(object $row, QualityScope $scope): ?string
    {
        $own = $scope->viewerAgentId !== null && (int) $row->agent_id === $scope->viewerAgentId;

        return RecordLinks::listing($scope->role, (int) $row->id, (string) $row->slug, $this->onWebsite($row), $own, $scope->forTeamLeader() && ! $own);
    }

    /**
     * The other places a listing opens: its public page while the website lists it, and the edit form for its own agent
     * or an admin (a team leader has no edit form for a member's listing).
     *
     * @return array<string, string|null>
     */
    private function rowLinks(object $row, QualityScope $scope): array
    {
        $own = $scope->viewerAgentId !== null && (int) $row->agent_id === $scope->viewerAgentId;

        return [
            'public' => RecordLinks::listingPublicPage((string) $row->slug, $this->onWebsite($row)),
            'edit' => $own || $scope->role === McpRole::Admin ? McpLinks::listingEdit($scope->role, (int) $row->id) : null,
        ];
    }

    /** Whether the website lists it, by the rule every tool shares: public, and its agent's status keeps listings up and they are not deleted. The listing's own status is not part of it. */
    private function onWebsite(object $row): bool
    {
        return RecordLinks::onWebsite($row->visibility, $row->agent_status, $row->agent_deleted_at);
    }

    /** An agent's page for whoever is reading the team's or the company's listings: the admin's, or a leader's for a member. */
    private function agentLink(QualityScope $scope, int $agentId): ?string
    {
        return RecordLinks::agent($scope->role, $agentId, null, false, $scope->forTeamLeader());
    }
}
