<?php

namespace App\Services\McpListings;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Models\AssumeDetail;
use App\Services\Listing\ListingDemandService;
use App\Services\Reports\Executive\ReportQueries;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\Executive\RowHydrator;
use App\Services\Reports\Executive\TeamDirectory;
use App\Support\LeftCompany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What the admin tool fh_listings answers with: one listing in full, or the listings people looked at or asked
 * about most. It is kept here, outside app/Mcp, because it is a query and the tools hold none (the fence test
 * reads app/Mcp for them).
 *
 * What it will not do, on purpose:
 *  - It gives no contact detail, no photo and no file. The agent is an id, a name and a team: never a number, an
 *    address or an avatar. A listing's photos and its Authority to Sell files are not selected at all (only the
 *    Authority to Sell's state and its expiry date are). Every answer is built field by field from columns named
 *    here, so a column added to a table later cannot leak through it. The listing and property models are never
 *    used either: reading a Property models "expires" its Authority to Sell and writes it back, and a read has to
 *    be a read.
 *  - It does not trust text that somebody wrote. The description is an agent's and the audit notes an auditor's:
 *    each travels in a box that says so (ClientText), cut to a length.
 *  - It does not write, and it does not count a view of its own.
 *  - It leaves out the people who have left Filipino Homes (LeftCompany): a listing of theirs answers like one that
 *    does not exist, it is in no ranking (nor in a ranking's count), and their agent id answers like an unknown one.
 *    An auditor who has left is not named.
 *
 * Where the numbers come from, so they agree with the admin's own pages:
 *  - views: `listing_view_days`, the table Listing Insights > Demand reads (ListingDemandService): one view per
 *    device per listing per Manila day. All time is the listing's running total, `listings.clicks`.
 *  - inquiries: listing chats opened by a client in the window, whatever their approval status (the AI Report's rule,
 *    ReportQueries::withInquiryChats and ListingDemandService::inquiriesByListing).
 *  - unanswered: approved inquiries nobody on our side has replied to (the Unanswered Inquiries page's rule: an
 *    accepted conversation, and no message from anyone but the client that the assistant did not write).
 *
 * Why the rankings are not ListingDemandService::demand(): that answers the page's headline numbers and its top five
 * only, with no paging, no category or agent filter, and over the three standard categories (it leaves Assume
 * Balance out). The ranking here is the same two sources over any category, up to RANK_LIMIT listings, one pass each:
 *
 *   views      the day rows in the window, summed by listing (the primary key (date, listing_id) is a range scan),
 *   inquiries  the chats in the window (chats_type_created_at_index), summed by listing,
 *
 * each as a derived table that is then joined, by primary key, to the listings that count, ordered, and cut at
 * RANK_LIMIT. The joins read at most one row per listing that had any activity, never one per view. Nothing is
 * kept between calls (not even in the cache): a ranking is one bounded pass, and a page is cut from its top
 * RANK_LIMIT in PHP.
 */
final class ListingsService
{
    public const RANKS = ['most_viewed', 'most_inquired'];

    public const DAYS = [7, 30, 90];

    public const DEFAULT_DAYS = 30;

    /** The categories a listing has (Category names). */
    public const CATEGORIES = ['For Sale', 'For Rent', 'Foreclosed', 'Assume Balance'];

    /** A ranking is the top of the list, not the whole of it: more than this is not looked at. */
    public const RANK_LIMIT = 100;

    public const DESCRIPTION_CHARS = 1500;

    public const NOTES_CHARS = 1000;

    private const AMENITIES_MAX = 25;

    private const ASSUME_PRICE_NOTE = 'Only the cash-out the buyer pays up front.';

    private readonly RowHydrator $hydrator;

    public function __construct(ReportQueries $queries, TeamDirectory $teams)
    {
        $this->hydrator = new RowHydrator($queries, $teams);
    }

    // ── One listing ─────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when there is no such listing (a deleted one, or an agent's who has left FH, is gone for everyone)
     */
    public function one(int $listingId, int $days = self::DEFAULT_DAYS): array
    {
        $this->assertDays($days);

        $row = $this->facts()
            ->leftJoin('furnishings as fur', 'fur.id', '=', 'properties.furnishing_id')
            // An auditor who has left Filipino Homes is not named.
            ->leftJoin('users as auditor', function ($join): void {
                $join->on('auditor.id', '=', 'listings.audited_by')->whereNotIn('auditor.id', LeftCompany::userIds());
            })
            ->where('listings.id', $listingId)
            ->first($this->summaryColumns([
                'listings.created_at', 'listings.updated_at', 'listings.clicks', 'listings.audit_notes', 'listings.re_submitted_at',
                'auditor.name as auditor_name',
                'properties.description', 'properties.amenities', 'properties.turnover_status', 'properties.status_change_date',
                'pa.bedroom_count', 'pa.bathroom_count', 'pa.garage_count', 'pa.floor_area', 'pa.lot_area',
                'fur.name as furnishing',
            ]));

        if ($row === null) {
            throw new InvalidArgumentException("There is no listing with id {$listingId}. fh_find finds a listing's id from its name or code.");
        }

        $window = $this->window($days);
        $summary = $this->summary($row);
        $listed = $this->listed($row);

        return [
            'id' => $summary['id'],
            'name' => $summary['name'],
            'code' => $summary['code'],
            'category' => $summary['category'],
            'type' => $summary['type'],
            'subtype' => $row->subtype,
            'status' => $summary['status'],
            'status_changed_on' => $this->date($row->status_change_date),
            'visibility' => $summary['visibility'],
            'on_the_website' => $listed['yes'],
            'on_the_website_note' => $listed['note'],
            'price' => $summary['price'],
        ] + (isset($summary['price_note']) ? ['price_note' => $summary['price_note']] : []) + [
            'location' => [
                'province' => $this->first($row->project_province, $row->barangay_province),
                'city' => $this->first($row->project_city, $row->barangay_city),
                'barangay' => $row->barangay_name,
                'project' => $row->project_name,
            ],
            'property' => [
                'bedrooms' => $row->bedroom_count === null ? null : (int) $row->bedroom_count,
                'bathrooms' => $row->bathroom_count === null ? null : (int) $row->bathroom_count,
                'garage_spaces' => $row->garage_count === null ? null : (int) $row->garage_count,
                'floor_area_sqm' => $this->area($row->floor_area),
                'lot_area_sqm' => $this->area($row->lot_area),
                'furnishing' => $row->furnishing,
                'turnover' => $row->turnover_status,
                'amenities' => $this->amenities($row->amenities),
            ],
            'description' => ClientText::fence($row->description === null ? null : (string) $row->description, self::DESCRIPTION_CHARS, 'an agent'),
            'audit' => $summary['audit'] + [
                'audited_by' => $row->auditor_name,
                'agent_resubmitted_on' => $this->day($row->re_submitted_at),
                'notes' => ClientText::fence($row->audit_notes === null ? null : (string) $row->audit_notes, self::NOTES_CHARS, 'an auditor'),
            ],
            'ats' => $this->ats($row, detail: true),
            'agent' => $summary['agent'],
            'demand' => [
                'days' => $days,
                'from' => $window->start,
                'to' => $window->end,
                'views' => $this->viewsOf($listingId, $window),
                'views_all_time' => (int) ($row->clicks ?? 0),
                'inquiries' => $this->inquiriesOf($listingId, $window),
                'unanswered_now' => $this->unansweredOf($listingId),
            ],
            'created_at' => $this->stamp($row->created_at),
            'updated_at' => $this->stamp($row->updated_at),
            'link' => $summary['link'],
            'links' => $summary['links'] + [
                'agent' => $summary['agent']['link'] ?? null,
                'project' => $row->project_slug === null || $row->project_slug === '' ? null : McpLinks::project((string) $row->project_slug),
            ],
            'notes' => [
                'views' => $this->viewsNote($window),
                'inquiries' => 'inquiries counts the conversations a client opened on this listing in the period, whatever their approval status. unanswered_now counts its approved inquiries nobody on our side has replied to, whatever day they came in (the Unanswered Inquiries page\'s rule).',
            ],
        ];
    }

    // ── Rankings ────────────────────────────────────────────────────────────

    /**
     * The listings with the most views or the most inquiries over the last $days Manila days (today included).
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException for a rank, a period or a category that is not one of the lists above
     */
    public function ranking(string $rank, int $days, ?string $category, ?int $agentId, int $page, int $perPage): array
    {
        if (! in_array($rank, self::RANKS, true)) {
            throw new InvalidArgumentException('rank has to be one of: '.implode(', ', self::RANKS).'.');
        }

        $this->assertDays($days);

        if ($category !== null && ! in_array($category, self::CATEGORIES, true)) {
            throw new InvalidArgumentException('category has to be one of: '.implode(', ', self::CATEGORIES).'.');
        }

        $window = $this->window($days);
        $categoryId = $category === null ? null : $this->categoryId($category);

        $ranked = $category !== null && $categoryId === null ? [] : $this->ranked($rank, $window, $categoryId, $agentId);

        $slice = array_slice($ranked, ($page - 1) * $perPage, $perPage);
        $rows = $this->rows($slice, $window, $rank, ($page - 1) * $perPage);

        $answer = [
            'rank' => $rank,
            'period' => ['days' => $days, 'from' => $window->start, 'to' => $window->end, 'timezone' => ReportRange::TZ],
            'filters' => ['category' => $category, 'agent_id' => $agentId],
            'paging' => McpPage::meta(count($ranked), $page, $perPage),
            'count' => count($rows),
            'rows' => $rows,
            'notes' => $this->rankingNotes($rank, $window, count($ranked)),
            'links' => ['listing_insights' => McpLinks::adminListingInsights()],
        ];

        if ($ranked === []) {
            $answer['note'] = $rank === 'most_viewed'
                ? 'No listing was viewed in this period'.($category !== null || $agentId !== null ? ' within that category or agent' : '').'.'
                : 'No client opened an inquiry on a listing in this period'.($category !== null || $agentId !== null ? ' within that category or agent' : '').'.';
        }

        return $answer;
    }

    /**
     * The top RANK_LIMIT listings as [id, n], the most first (the lower id first among equals). Only listings that are
     * not deleted count, and every status and visibility does: a sold listing that is still looked at is in it, and says so.
     * A listing of an agent who has left Filipino Homes is not in it, so the count and the pages agree; a left agent's
     * id narrows it to nothing, the same answer as an id nobody has.
     *
     * @return list<array{id: int, n: int}>
     */
    private function ranked(string $rank, ReportRange $window, ?int $categoryId, ?int $agentId): array
    {
        $counts = $rank === 'most_viewed' ? $this->viewsPerListing($window) : $this->inquiriesPerListing($window);

        return DB::table('listings')
            ->joinSub($counts, 't', 't.listing_id', '=', 'listings.id')
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->whereNull('listings.deleted_at')
            ->whereNull('properties.deleted_at')
            ->where('properties.status', '!=', 'deleted')
            ->when($categoryId !== null, fn (Builder $q) => $q->where('listings.category_id', $categoryId))
            ->when($agentId !== null, fn (Builder $q) => $q->where('listings.agent_id', $agentId))
            ->tap(fn (Builder $q) => LeftCompany::excludeAgents($q, 'listings.agent_id'))
            ->orderByDesc('t.n')
            ->orderBy('listings.id')
            ->limit(self::RANK_LIMIT)
            ->get(['listings.id', 't.n'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'n' => (int) $row->n])
            ->all();
    }

    /** Views in the window, summed by listing: a range scan of the primary key (date, listing_id). */
    private function viewsPerListing(ReportRange $window): Builder
    {
        return DB::table('listing_view_days')
            ->where('date', '>=', $window->start)
            ->where('date', '<', $window->endExclusiveDay())
            ->groupBy('listing_id')
            ->select('listing_id', DB::raw('SUM(views) as n'));
    }

    /** Client-opened listing chats in the window, counted by listing: a range scan of chats_type_created_at_index. */
    private function inquiriesPerListing(ReportRange $window): Builder
    {
        return $this->clientChats(DB::table('chats'), $window)
            ->groupBy('chats.type_id')
            ->select('chats.type_id as listing_id', DB::raw('COUNT(chats.id) as n'));
    }

    /**
     * One page of a ranking as rows: the listing's facts in short form, how many views and inquiries it had in the
     * window (both, whichever it was ranked by), and where to open it. One query for the facts and one for each count,
     * for the page's ids only.
     *
     * @param  list<array{id: int, n: int}>  $slice
     * @return list<array<string, mixed>>
     */
    private function rows(array $slice, ReportRange $window, string $rank, int $offset): array
    {
        if ($slice === []) {
            return [];
        }

        $ids = array_column($slice, 'id');
        $facts = $this->facts()->whereIn('listings.id', $ids)->get($this->summaryColumns())->keyBy('id');

        $views = $rank === 'most_viewed'
            ? array_column($slice, 'n', 'id')
            : $this->viewsOf($ids, $window);
        $inquiries = $rank === 'most_inquired'
            ? array_column($slice, 'n', 'id')
            : $this->inquiriesOf($ids, $window);

        $rows = [];

        foreach ($slice as $i => $ranked) {
            $row = $facts->get($ranked['id']);

            // Deleted between the ranking and this page: not a row any more.
            if ($row === null) {
                continue;
            }

            $summary = $this->summary($row);
            $listed = $this->listed($row);

            $rows[] = ['position' => $offset + $i + 1] + array_diff_key($summary, ['link' => 1, 'links' => 1]) + [
                'on_the_website' => $listed['yes'],
                'location' => ['city' => $this->first($row->project_city, $row->barangay_city), 'province' => $this->first($row->project_province, $row->barangay_province)],
                'views' => (int) ($views[$ranked['id']] ?? 0),
                'inquiries' => (int) ($inquiries[$ranked['id']] ?? 0),
                'link' => $summary['link'],
                'links' => $summary['links'],
            ];
        }

        return $rows;
    }

    /** @return list<string> */
    private function rankingNotes(string $rank, ReportRange $window, int $listed): array
    {
        $notes = [
            $rank === 'most_viewed'
                ? 'Most viewed: the views the website counted in the period. '.$this->viewsNote($window)
                : 'Most inquired: the conversations clients opened on a listing in the period, whatever their approval status (the AI Report\'s rule). views is the website\'s count over the same days.',
            'Every category, status and visibility is included (a sold or private listing that is still looked at is in it, and says so), a deleted one is not. The Listing Insights page leaves Assume Balance out, so its top five can differ.',
            // A ranking only holds the listings that had activity. The whole list of an agent or a place is another tool's.
            'A ranking is only the listings that were viewed or inquired about. For every listing of an agent or a place (an agent\'s listings in a town, say), ask fh_metric_records for listings.total, or listings.live for the ones on the website now, with agent_id and city_id: each row has a link, and no view count.',
        ];

        if ($listed >= self::RANK_LIMIT) {
            $notes[] = 'A ranking is the top '.self::RANK_LIMIT.' listings; there are more than that with activity.';
        }

        return $notes;
    }

    // ── Counts for one listing or a page of them ────────────────────────────

    /**
     * Views in the window.
     *
     * @param  int|list<int>  $listing  one listing's id (a number back), or a page of them (a number for each id)
     * @return int|array<int, int>
     */
    private function viewsOf(int|array $listing, ReportRange $window): int|array
    {
        $query = DB::table('listing_view_days')
            ->where('date', '>=', $window->start)
            ->where('date', '<', $window->endExclusiveDay());

        if (is_int($listing)) {
            return (int) $query->where('listing_id', $listing)->sum('views');
        }

        return $query->whereIn('listing_id', $listing)->groupBy('listing_id')
            ->select('listing_id', DB::raw('SUM(views) as n'))->get()
            ->mapWithKeys(fn (object $r): array => [(int) $r->listing_id => (int) $r->n])->all();
    }

    /**
     * Client-opened inquiries in the window.
     *
     * @param  int|list<int>  $listing  one listing's id (a number back), or a page of them (a number for each id)
     * @return int|array<int, int>
     */
    private function inquiriesOf(int|array $listing, ReportRange $window): int|array
    {
        $query = $this->clientChats(DB::table('chats'), $window);

        if (is_int($listing)) {
            return (int) $query->where('chats.type_id', $listing)->count('chats.id');
        }

        return $query->whereIn('chats.type_id', $listing)->groupBy('chats.type_id')
            ->select('chats.type_id as listing_id', DB::raw('COUNT(chats.id) as n'))->get()
            ->mapWithKeys(fn (object $r): array => [(int) $r->listing_id => (int) $r->n])->all();
    }

    /** A listing's chats that a client opened inside the window: the AI Report's definition of an inquiry. */
    private function clientChats(Builder $chats, ReportRange $window): Builder
    {
        return $chats
            ->join('users as inq', 'inq.id', '=', 'chats.user_id')
            ->join('roles as inq_role', function ($join): void {
                $join->on('inq_role.id', '=', 'inq.role_id')->where('inq_role.name', 'client');
            })
            ->where('chats.type', 'listing')
            ->whereNull('chats.deleted_at')
            ->where('chats.created_at', '>=', $window->fromUtc())
            ->where('chats.created_at', '<', $window->toUtc());
    }

    /**
     * A listing's approved inquiries that nobody on our side has answered, of any day: the Unanswered Inquiries
     * page's rule (UnansweredInquiryService), counted for one listing. The assistant's own messages do not count as
     * an answer.
     */
    private function unansweredOf(int $listingId): int
    {
        return (int) DB::table('conversations as c')
            ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->where('ch.type', 'listing')
            ->where('ch.type_id', $listingId)
            ->whereNull('ch.deleted_at')
            ->whereNull('c.deleted_at')
            ->where('c.status', 'accepted')
            ->whereNotNull('c.agent_user_id')
            ->whereColumn('ch.user_id', '!=', 'c.agent_user_id')
            ->whereNotExists(fn ($m) => $m->select(DB::raw(1))
                ->from('messages as m')
                ->whereColumn('m.conversation_id', 'c.id')
                ->whereColumn('m.user_id', '!=', 'ch.user_id')
                ->where('m.automated', false))
            ->count(DB::raw('DISTINCT c.id'));
    }

    // ── The facts about a listing ───────────────────────────────────────────

    /**
     * Listings that are not deleted and whose agent is still with Filipino Homes (LeftCompany), with the tables their
     * facts are in. Nothing here is a contact detail.
     */
    private function facts(): Builder
    {
        $query = DB::table('listings')
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->leftJoin('categories', 'categories.id', '=', 'listings.category_id')
            ->leftJoin('property_attributes as pa', 'pa.id', '=', 'properties.property_attribute_id')
            ->leftJoin('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
            ->leftJoin('property_types as pt', 'pt.id', '=', 'pst.property_type_id')
            ->leftJoin('agents as a', 'a.id', '=', 'listings.agent_id')
            ->leftJoin('users as au', 'au.id', '=', 'a.user_id')
            // The location chain Listing Insights uses: the project's place first, else the barangay's.
            ->leftJoin('projects', function ($join): void {
                $join->on('projects.id', '=', 'properties.project_id')->whereNull('projects.deleted_at');
            })
            ->leftJoin('cities as project_city', 'project_city.id', '=', 'projects.city_id')
            ->leftJoin('provinces as project_province', 'project_province.id', '=', 'projects.prov_id')
            ->leftJoin('barangays as b', 'b.id', '=', 'properties.address_id')
            ->leftJoin('cities as barangay_city', 'barangay_city.id', '=', 'b.city_id')
            ->leftJoin('provinces as barangay_province', 'barangay_province.id', '=', 'barangay_city.province_id')
            ->whereNull('listings.deleted_at')
            ->whereNull('properties.deleted_at')
            // A listing whose property was marked deleted (a status, not a soft delete) is gone for everyone.
            ->where('properties.status', '!=', 'deleted');

        return LeftCompany::excludeAgents($query, 'listings.agent_id');
    }

    /**
     * The columns of a listing, named one by one. There is no `*` here and no column that holds a number, an address,
     * a photo or a file: a person is only ever their id and their name.
     *
     * @param  list<string>  $more
     * @return list<string>
     */
    private function summaryColumns(array $more = []): array
    {
        return [
            'listings.id', 'listings.name', 'listings.slug', 'listings.code', 'listings.price', 'listings.visibility',
            'listings.verification_status', 'listings.audited_at', 'listings.agent_id',
            'properties.status', 'properties.has_ats_files', 'properties.ats_status', 'properties.ats_expiration_date',
            'categories.name as category', 'pt.name as type', 'pst.name as subtype',
            'a.first_name as agent_first_name', 'a.last_name as agent_last_name', 'au.name as agent_user_name',
            'a.status as agent_status', 'a.deleted_at as agent_deleted_at',
            'projects.name as project_name', 'projects.slug as project_slug',
            'b.name as barangay_name',
            'project_city.name as project_city', 'project_province.name as project_province',
            'barangay_city.name as barangay_city', 'barangay_province.name as barangay_province',
            ...$more,
        ];
    }

    /**
     * What a row of a ranking and the head of a single listing share, in the shape fh_find gives a listing.
     *
     * @return array<string, mixed>
     */
    private function summary(object $row): array
    {
        // The photo is left out (null): an answer names things, it does not show them.
        $agent = $this->hydrator->agentCell($row->agent_id, $row->agent_first_name, $row->agent_last_name, $row->agent_user_name, null, null);
        $listed = $this->listed($row);

        return [
            'id' => (int) $row->id,
            'name' => $row->name,
            'code' => $row->code,
            'price' => $this->money($row->price),
        ] + ($row->category === AssumeDetail::CATEGORY_NAME ? ['price_note' => self::ASSUME_PRICE_NOTE] : []) + [
            'category' => $row->category,
            'type' => $row->type,
            'status' => $row->status,
            'visibility' => $row->visibility,
            'agent' => $agent === null ? null : [
                'id' => $agent['id'],
                'name' => $agent['name'],
                'team' => $agent['team'],
                'status' => $row->agent_status,
                'link' => RecordLinks::agent(McpRole::Admin, $agent['id'], $agent['slug'], RecordLinks::agentIsPublic($row->agent_status, $row->agent_deleted_at)),
            ],
            'audit' => [
                'status' => $row->verification_status ?? 'not audited',
                'audited_on' => $this->day($row->audited_at),
            ],
            'ats' => $this->ats($row, detail: false),
            // Where the admin opens it: its public page while it is on the website, else the read view of it in the admin.
            'link' => RecordLinks::listing(McpRole::Admin, (int) $row->id, (string) $row->slug, $listed['yes']),
            'links' => [
                // A listing that is not on the website has no page to share.
                'public' => RecordLinks::listingPublicPage((string) $row->slug, $listed['yes']),
                // The form that changes it.
                'admin' => McpLinks::listingEdit(McpRole::Admin, (int) $row->id),
            ],
        ];
    }

    /**
     * Whether the website lists it (the public site's rule: public, and its agent is active; a private listing's page
     * still opens for anyone with the link, but it is in no search, list or sitemap), and why not when it does not.
     *
     * @return array{yes: bool, note: string|null}
     */
    private function listed(object $row): array
    {
        if ($row->visibility !== 'public') {
            return ['yes' => false, 'note' => 'Private: it is in none of the website\'s searches, lists or sitemap. Its page still opens for anyone who has the link.'];
        }

        // The one rule every tool shares (RecordLinks): public, and its agent active and not deleted.
        if (! RecordLinks::onWebsite($row->visibility, $row->agent_id === null ? null : $row->agent_status, $row->agent_deleted_at)) {
            return ['yes' => false, 'note' => 'Its agent is not active, so the website keeps it off its searches and lists and shows "no longer available" on its page.'];
        }

        return ['yes' => true, 'note' => null];
    }

    /**
     * The Authority to Sell as the AI Report counts it: it only counts when a file was uploaded (properties.has_ats_files),
     * because every property starts with the status "approve". Only its state and its date, never a file.
     *
     * @return array<string, mixed>
     */
    private function ats(object $row, bool $detail): array
    {
        if (! (bool) $row->has_ats_files) {
            return ['status' => 'none', 'expires_on' => null] + ($detail ? ['days_left' => null] : []);
        }

        $expires = $this->date($row->ats_expiration_date);
        $ats = [
            'status' => match ($row->ats_status) {
                'approve' => 'approved',
                null => 'unknown',
                default => (string) $row->ats_status,
            },
            'expires_on' => $expires,
        ];

        if (! $detail) {
            return $ats;
        }

        // Whole Manila days from today to the date; below zero once it has passed.
        $left = $expires === null ? null : (int) round(Carbon::parse(ReportRange::today(), ReportRange::TZ)->startOfDay()->diffInDays(Carbon::parse($expires, ReportRange::TZ)->startOfDay(), false));

        return $ats + ['days_left' => $left] + ($ats['status'] === 'approved' && $left !== null && $left < 0
            ? ['note' => 'Approved on file, but its date has passed.']
            : []);
    }

    // ── Windows and values ──────────────────────────────────────────────────

    /** The last $days Manila days, today included. */
    private function window(int $days): ReportRange
    {
        $today = Carbon::now(ReportRange::TZ);

        return ReportRange::between($today->copy()->subDays($days - 1)->toDateString(), $today->toDateString());
    }

    private function assertDays(int $days): void
    {
        if (! in_array($days, self::DAYS, true)) {
            throw new InvalidArgumentException('days has to be one of: '.implode(', ', self::DAYS).'.');
        }
    }

    /** What a "view" is in FH's data, and what the history cannot say. */
    private function viewsNote(ReportRange $window): string
    {
        $note = 'A view is counted when the website asks for a listing\'s page. The website\'s rule is once per device per listing per Manila day, so a person who comes back the same day is not counted twice. A page the website builds on its own server with no device (a search engine or a link preview loading it) counts at most once a day for that listing. It is not a count of different people, and a private or sold listing\'s page counts too. The daily history starts on '.ListingDemandService::VIEWS_SINCE.'.';

        return $window->start < ListingDemandService::VIEWS_SINCE
            ? $note.' This period begins before that, so its views are only those since then.'
            : $note;
    }

    private function categoryId(string $name): ?int
    {
        $id = DB::table('categories')->where('name', $name)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** A price as a number, without the cents when there are none. */
    private function money(mixed $price): int|float|null
    {
        if ($price === null || ! is_numeric($price)) {
            return null;
        }

        $price = (float) $price;

        return $price === floor($price) ? (int) $price : round($price, 2);
    }

    /** An area in square metres; nothing when there is none (a lot has no floor area). */
    private function area(mixed $value): int|float|null
    {
        if ($value === null || ! is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        return $this->money($value);
    }

    /** @return string|null the first of two names that is there */
    private function first(?string $a, ?string $b): ?string
    {
        return $a !== null && $a !== '' ? $a : ($b !== null && $b !== '' ? $b : null);
    }

    /**
     * The amenities the listing's agent ticked that are on the website's own list. Anything else an agent typed in is
     * left out: a name on the list is a name, a sentence is somebody's text.
     *
     * @return list<string>
     */
    private function amenities(mixed $stored): array
    {
        $items = is_string($stored) ? json_decode($stored, true) : $stored;

        if (! is_array($items) || $items === []) {
            return [];
        }

        // The website's own names, by how they are written in lower case.
        $known = DB::table('amenities')->pluck('name')->mapWithKeys(fn ($name): array => [mb_strtolower(trim((string) $name)) => trim((string) $name)]);
        $named = [];

        foreach ($items as $item) {
            $name = is_string($item) ? $known->get(mb_strtolower(trim($item))) : null;

            if ($name !== null && $name !== '' && ! in_array($name, $named, true)) {
                $named[] = $name;
            }
        }

        return array_slice($named, 0, self::AMENITIES_MAX);
    }

    /** A timestamp stored in UTC as the Manila day it falls on. */
    private function day(mixed $stamp): ?string
    {
        return $stamp === null || $stamp === '' ? null : Carbon::parse((string) $stamp, 'UTC')->setTimezone(ReportRange::TZ)->toDateString();
    }

    /** A timestamp stored in UTC as a Manila ISO string. */
    private function stamp(mixed $stamp): ?string
    {
        return $stamp === null || $stamp === '' ? null : Carbon::parse((string) $stamp, 'UTC')->setTimezone(ReportRange::TZ)->toIso8601String();
    }

    /** A DATE column as it is (it has no time zone). */
    private function date(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : substr((string) $value, 0, 10);
    }
}
