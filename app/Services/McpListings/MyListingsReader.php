<?php

namespace App\Services\McpListings;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Models\AssumeDetail;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\Executive\TeamDirectory;
use App\Support\LeftCompany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What the agent tools my_listings and team_listings answer with: an agent's own listings, or a team's, led by what
 * needs attention. It is kept here, outside app/Mcp, because it is a query and the tools hold none (the fence test
 * reads app/Mcp for them).
 *
 * Whose listings: only those of the agents in the ListingScope, which the server fixed before this was asked
 * (`listings.agent_id IN (...)` is the first condition of every query, so the agent's index leads and a listing of
 * somebody else cannot be reached by any argument). A listing outside the scope answers exactly like one that does
 * not exist. A listing of an agent who has left Filipino Homes (LeftCompany) is left out too, whatever the scope
 * holds: it is in no page, no count and no member's line, and asked for by id it answers like one that does not exist.
 *
 * What it will not do, on purpose:
 *  - It gives no contact detail, no photo, no file and no street address or map pin. Every answer is built field by
 *    field from columns named here; there is no `*`. A person is only an id and a name. The Authority to Sell is its
 *    state and its date, never a file. What the audit shows an owner (ListingResource, for the listing's own agent) is
 *    what is shown here: the status, the day it was audited, the notes and which checklist items are open. Who audited
 *    it, and what an agent changed (the old and the new text), the owner is not shown, so neither is it here.
 *  - It does not trust text that somebody wrote. The description is an agent's, the audit notes and the Authority to
 *    Sell remarks an auditor's: each travels in a box that says so (ClientText), cut to a length.
 *  - It does not use the Listing and Property models: reading a Property "expires" its Authority to Sell and writes it
 *    back, and reading a Listing can save is_featured. A read has to be a read, so every query is a plain select.
 *
 * What "needs attention" means (one rule, said in every answer):
 *  - flagged: an auditor flagged it (verification_status "flagged");
 *  - sent back: waiting to be audited again ("pending_review", the audit's Pending Re-audit);
 *  - Authority to Sell: one was uploaded and it ends within 30 Manila days, or it has expired (marked expired, or
 *    its date has passed while it still says approved);
 *  - an approved inquiry nobody on our side has answered (the Unanswered Inquiries page's rule).
 * Not audited yet is not counted: needs=not_audited asks for those.
 */
final class MyListingsReader
{
    public const NEEDS = ['attention', 'flagged', 'sent_back', 'not_audited', 'ats_expiring', 'unanswered_inquiries', 'all'];

    public const DEFAULT_NEEDS = 'attention';

    public const STATUSES = ['active', 'rented', 'sold', 'leased'];

    public const VISIBILITIES = ['public', 'private'];

    public const SEARCH_MAX = 80;

    /** An Authority to Sell that ends within this many Manila days (today included) needs attention. */
    public const ATS_WARNING_DAYS = 30;

    /** The inquiries counted on a listing: those clients opened in the last this many Manila days. */
    public const INQUIRY_DAYS = 30;

    /** The agents named in a team's per-agent counts: a team is a few dozen people, not more than this. */
    public const BY_AGENT_MAX = 50;

    public const DESCRIPTION_CHARS = 1500;

    public const NOTES_CHARS = 1000;

    public const ATS_REMARKS_CHARS = 500;

    private const ASSUME_PRICE_NOTE = 'Only the cash-out the buyer pays up front.';

    /** The checklist an auditor ticks, as the audit window words it (types/auditTypes.ts on the website). */
    private const CHECKLIST = [
        'photos' => 'Photos are good',
        'details_correct' => 'Details & Attributes are good',
        'agent_verified' => 'Agent whatsapp & mobile no.',
        'ats_correct' => 'ATS is correct',
        'price_realistic' => 'Price is realistic',
        'amenities' => 'Amenities are good',
        'location_accurate' => 'Location / Coordinates is correct',
        'nearby_facilities' => 'Nearby facilities are present',
        'title_seo' => 'Title is already good for SEO',
        'description' => 'Description good for SEO',
    ];

    /** The fields an owner's edit of a flagged listing is recorded under: only these names are ever passed on. */
    private const EDITED_LABELS = ['Title', 'Price', 'Description', 'Address', 'Bedrooms', 'Bathrooms', 'Garage', 'Lot Area', 'Floor Area', 'Featured Photo', 'Gallery Photos'];

    /** What each audit status means to the person who owns the listing. */
    private const AUDIT_MEANING = [
        'not audited' => 'Nobody has audited it yet.',
        'verified' => 'An auditor checked it and passed it; not every checklist item was confirmed.',
        'fully_verified' => 'An auditor confirmed every checklist item (the gold badge).',
        'flagged' => 'An auditor found issues. The notes say what to fix; editing the listing sends it back for another review.',
        'pending_review' => 'Pending Re-audit: it is waiting for an auditor to check it again (after the agent edited a flagged listing or changed the price of a verified one, or after its Authority to Sell expired).',
    ];

    public function __construct(private readonly TeamDirectory $teams) {}

    // ── A page of listings ──────────────────────────────────────────────────

    /**
     * One page of the scope's listings, what needs attention first.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException for a value that is not one of the lists above
     */
    public function page(ListingScope $scope, string $needs, ?string $status, ?string $visibility, ?string $category, ?string $search, int $page, int $perPage): array
    {
        $this->assertChoice('needs', $needs, self::NEEDS);

        if ($status !== null) {
            $this->assertChoice('status', $status, self::STATUSES);
        }

        if ($visibility !== null) {
            $this->assertChoice('visibility', $visibility, self::VISIBILITIES);
        }

        if ($category !== null) {
            $this->assertChoice('category', $category, ListingsService::CATEGORIES);
        }

        $search = $search === null ? null : trim((string) preg_replace('/\s+/u', ' ', $search));
        $search = $search === '' ? null : $search;

        if ($search !== null && mb_strlen($search) > self::SEARCH_MAX) {
            throw new InvalidArgumentException('Give at most '.self::SEARCH_MAX.' characters to search for.');
        }

        $today = ReportRange::today();

        // The approved inquiries nobody has answered, per listing of the scope, are read once (one grouped query, started
        // from the agents' listings) and used for the filter, the order, the rows and the summary: the listings that have
        // any are few, and an id list is something every database plans the same way.
        $waiting = $this->waitingCounts($scope);
        $waitingIds = array_keys($waiting);

        $filtered = $this->filtered($scope, $needs, $status, $visibility, $category, $search, $today, $waitingIds);
        $total = (int) (clone $filtered)->count();

        $ids = $this->ordered(clone $filtered, $needs, $today, $waitingIds)
            ->forPage($page, $perPage)
            ->pluck('listings.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $rows = $this->rows($scope, $ids, $today, $waiting);
        $summary = $this->summary($scope, $today, $waitingIds);

        $answer = [
            'scope' => $this->scopeLine($scope),
            'needs' => $needs,
            'filters' => ['status' => $status, 'visibility' => $visibility, 'category' => $category, 'search' => $search],
            'summary' => $summary['totals'],
            'paging' => McpPage::meta($total, $page, $perPage),
            'count' => count($rows),
            'rows' => $rows,
        ];

        // Each member's own counts: the same for every page, so on the first one only.
        if ($scope->forTeam() && $page === 1 && count($scope->agentIds) > 1) {
            $answer['by_agent'] = $this->byAgent($summary['agents']);
        }

        $answer['links'] = ['page' => $this->pageLink($scope, $needs, $status, $visibility, $category, $search)];

        if ($total === 0) {
            $answer['note'] = $needs === 'attention' && $status === null && $visibility === null && $category === null && $search === null
                ? 'Nothing needs attention right now.'
                : 'No listing matches that.';
        }

        $answer['notes'] = $this->notes($scope);

        return $answer;
    }

    // ── One listing ─────────────────────────────────────────────────────────

    /**
     * One listing in full, with the audit's notes boxed and the Authority to Sell's days left.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when it is not one of the scope's listings (or not a listing at all: the same answer)
     */
    public function one(ListingScope $scope, int $listingId): array
    {
        $today = ReportRange::today();

        $row = $this->detail($scope->agentIds)
            ->leftJoin('furnishings as fur', 'fur.id', '=', 'properties.furnishing_id')
            ->where('listings.id', $listingId)
            ->first($this->columns([
                'listings.created_at', 'listings.updated_at', 'listings.audit_notes', 'listings.audit_checklist',
                'listings.agent_edited_fields', 'listings.re_submitted_at',
                'properties.description', 'properties.ats_remarks', 'properties.turnover_status', 'properties.status_change_date',
                'pa.bedroom_count', 'pa.bathroom_count', 'pa.garage_count', 'pa.floor_area', 'pa.lot_area',
                'fur.name as furnishing',
            ]));

        if ($row === null) {
            throw new InvalidArgumentException($scope->forTeam()
                ? "There is no listing with id {$listingId} among your team's listings. team_listings lists them."
                : "There is no listing of yours with id {$listingId}. my_listings lists them.");
        }

        $window = $this->window();
        $inquiries = $this->inquiryCounts([$listingId], $window);
        $waiting = $this->waitingCounts($scope, [$listingId]);

        $facts = $this->facts($row, $scope, $today, (int) ($inquiries[$listingId] ?? 0), (int) ($waiting[$listingId] ?? 0));
        $status = $facts['audit']['status'];

        $audit = $facts['audit'] + [
            'what_it_means' => self::AUDIT_MEANING[$status] ?? null,
            'agent_resubmitted_on' => $this->day($row->re_submitted_at),
            'notes' => ClientText::fence($row->audit_notes === null ? null : (string) $row->audit_notes, self::NOTES_CHARS, 'an auditor'),
        ];

        $checklist = $this->checklist($row->audit_checklist, (string) $row->type === 'Land');

        if ($checklist !== null) {
            $audit['checklist'] = $checklist;
        }

        $changed = $this->changedLabels($row->agent_edited_fields);

        if ($status === 'pending_review' && $changed !== []) {
            $audit['changed_since_flagged'] = $changed;
        }

        $ats = $facts['ats'];
        $remarks = ClientText::fence($row->ats_remarks === null ? null : (string) $row->ats_remarks, self::ATS_REMARKS_CHARS, 'an auditor');

        if ($remarks !== null) {
            $ats['remarks'] = $remarks;
        }

        $answer = [
            'id' => $facts['id'],
            'name' => $facts['name'],
            'code' => $facts['code'],
            'category' => $facts['category'],
            'type' => $facts['type'],
            'subtype' => $row->subtype,
            'status' => $facts['status'],
            'status_changed_on' => $this->date($row->status_change_date),
            'visibility' => $facts['visibility'],
            'on_the_website' => $facts['on_the_website'],
        ];

        if (isset($facts['on_the_website_note'])) {
            $answer['on_the_website_note'] = $facts['on_the_website_note'];
        }

        $answer['price'] = $facts['price'];

        if (isset($facts['price_note'])) {
            $answer['price_note'] = $facts['price_note'];
        }

        $answer += [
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
            ],
            'description' => ClientText::fence($row->description === null ? null : (string) $row->description, self::DESCRIPTION_CHARS, 'an agent'),
            'audit' => $audit,
            'ats' => $ats,
            'inquiries' => $facts['inquiries'] + ['days' => self::INQUIRY_DAYS, 'from' => $window->start, 'to' => $window->end],
            'attention' => $facts['attention'],
        ];

        if ($scope->forTeam()) {
            $answer['agent'] = $facts['agent'];
        }

        return $answer + [
            'created_at' => $this->stamp($row->created_at),
            'updated_at' => $this->stamp($row->updated_at),
            'link' => $facts['link'],
            'links' => $facts['links'],
            'notes' => $this->notes($scope),
        ];
    }

    // ── The scope's listings, filtered and ordered ──────────────────────────

    /**
     * The scope's listings that are not deleted, with the property and the category: the agent scope is the first
     * condition, so the listings' agent index is what the query starts from. An agent who has left Filipino Homes is
     * left out here as well, so this does not depend on the scope having been fixed for them upstream.
     */
    private function base(array $agentIds): Builder
    {
        $query = DB::table('listings')
            ->whereIn('listings.agent_id', $agentIds)
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->leftJoin('categories', 'categories.id', '=', 'listings.category_id')
            ->whereNull('listings.deleted_at')
            ->whereNull('properties.deleted_at')
            // A listing whose property was marked deleted (a status, not a soft delete) is gone for everyone.
            ->where('properties.status', '!=', 'deleted');

        return LeftCompany::excludeAgents($query, 'listings.agent_id');
    }

    /** The listings a page is about, before they are ordered. */
    private function filtered(ListingScope $scope, string $needs, ?string $status, ?string $visibility, ?string $category, ?string $search, string $today, array $waitingIds): Builder
    {
        $query = $this->base($scope->agentIds);
        $soon = $this->soon($today);

        match ($needs) {
            'flagged' => $query->where('listings.verification_status', 'flagged'),
            'sent_back' => $query->where('listings.verification_status', 'pending_review'),
            'not_audited' => $query->whereNull('listings.verification_status'),
            'ats_expiring' => $query->where(fn (Builder $w) => $this->atsNeedsAttention($w, $soon)),
            'unanswered_inquiries' => $query->whereIn('listings.id', $waitingIds),
            'attention' => $query->where(function (Builder $w) use ($soon, $waitingIds): void {
                $w->whereIn('listings.verification_status', ['flagged', 'pending_review'])
                    ->orWhere(fn (Builder $ats) => $this->atsNeedsAttention($ats, $soon))
                    ->orWhereIn('listings.id', $waitingIds);
            }),
            default => null,
        };

        if ($status !== null) {
            $query->where('properties.status', $status);
        }

        if ($visibility !== null) {
            $query->where('listings.visibility', $visibility);
        }

        if ($category !== null) {
            $query->where('categories.name', $category);
        }

        if ($search !== null) {
            $like = $this->like($search);
            $query->where(fn (Builder $w) => $w
                ->whereRaw("listings.name like ? escape '!'", [$like])
                ->orWhereRaw("listings.code like ? escape '!'", [$like]));
        }

        return $query;
    }

    /** The order: what needs the most attention first, then the newest. */
    private function ordered(Builder $query, string $needs, string $today, array $waitingIds): Builder
    {
        $soon = $this->soon($today);

        return match ($needs) {
            'attention', 'all' => $query
                ->orderByRaw('('.$this->reasonCountSql($waitingIds).') desc', [$soon, ...$waitingIds])
                ->orderByDesc('listings.id'),
            'ats_expiring' => $query->orderBy('properties.ats_expiration_date')->orderByDesc('listings.id'),
            default => $query->orderByDesc('listings.id'),
        };
    }

    /**
     * An Authority to Sell that needs attention: one was uploaded (properties.has_ats_files; every property starts with
     * the status "approve", so the status alone means nothing) and it is expired, or it is approved and ends within the
     * warning days (a date that has already passed counts too: the stored status moves to expired only when the
     * property is saved).
     */
    private function atsNeedsAttention(Builder $query, string $soon): Builder
    {
        return $query->where('properties.has_ats_files', 1)->where(function (Builder $w) use ($soon): void {
            $w->where('properties.ats_status', 'expired')
                ->orWhere(fn (Builder $ending) => $ending->where('properties.ats_status', 'approve')
                    ->whereNotNull('properties.ats_expiration_date')
                    ->where('properties.ats_expiration_date', '<=', $soon));
        });
    }

    /**
     * How many reasons a listing has to need attention. Its bindings are the last day of the warning period and then
     * the ids of the listings with an inquiry nobody answered (one placeholder each).
     *
     * @param  list<int>  $waitingIds
     */
    private function reasonCountSql(array $waitingIds): string
    {
        return "(CASE WHEN listings.verification_status = 'flagged' THEN 1 ELSE 0 END)"
            ." + (CASE WHEN listings.verification_status = 'pending_review' THEN 1 ELSE 0 END)"
            ." + (CASE WHEN properties.has_ats_files = 1 AND (properties.ats_status = 'expired' OR (properties.ats_status = 'approve' AND properties.ats_expiration_date IS NOT NULL AND properties.ats_expiration_date <= ?)) THEN 1 ELSE 0 END)"
            .' + (CASE WHEN '.$this->inList($waitingIds).' THEN 1 ELSE 0 END)';
    }

    // ── What the rows of a page are ─────────────────────────────────────────

    /**
     * The rows for a page's ids, in the page's order: one query for the facts and one for the inquiries clients opened,
     * for the ids only, however many there are.
     *
     * @param  list<int>  $ids
     * @param  array<int, int>  $waiting  the approved inquiries nobody has answered, by listing
     * @return list<array<string, mixed>>
     */
    private function rows(ListingScope $scope, array $ids, string $today, array $waiting): array
    {
        if ($ids === []) {
            return [];
        }

        $facts = $this->detail($scope->agentIds)->whereIn('listings.id', $ids)->get($this->columns())->keyBy('id');
        $inquiries = $this->inquiryCounts($ids, $this->window());

        $rows = [];

        foreach ($ids as $id) {
            $row = $facts->get($id);

            // Deleted between the ids and the facts: not a row any more.
            if ($row === null) {
                continue;
            }

            $rows[] = $this->facts($row, $scope, $today, (int) ($inquiries[$id] ?? 0), (int) ($waiting[$id] ?? 0));
        }

        return $rows;
    }

    /**
     * What a row of a page and the head of one listing share.
     *
     * @return array<string, mixed>
     */
    private function facts(object $row, ListingScope $scope, string $today, int $inquiries, int $waiting): array
    {
        $listed = $this->listed($row);
        $audit = ['status' => $row->verification_status ?? 'not audited', 'audited_on' => $this->day($row->audited_at)];
        $ats = $this->ats($row, $today);
        $own = $scope->viewerAgentId !== null && (int) $row->agent_id === $scope->viewerAgentId;

        $facts = [
            'id' => (int) $row->id,
            'code' => $row->code,
            'name' => $row->name,
            'price' => $this->money($row->price),
        ] + ($row->category === AssumeDetail::CATEGORY_NAME ? ['price_note' => self::ASSUME_PRICE_NOTE] : []) + [
            'category' => $row->category,
            'type' => $row->type,
            'status' => $row->status,
            'visibility' => $row->visibility,
            'on_the_website' => $listed['yes'],
        ] + ($listed['note'] === null ? [] : ['on_the_website_note' => $listed['note']]) + [
            'location' => ['city' => $this->first($row->project_city, $row->barangay_city), 'province' => $this->first($row->project_province, $row->barangay_province)],
            'audit' => $audit,
            'ats' => $ats,
            'inquiries' => ['last_30_days' => $inquiries, 'waiting_for_reply' => $waiting],
            'attention' => $this->attention($row, $ats, $waiting),
        ];

        if ($scope->forTeam()) {
            $facts['agent'] = [
                'id' => (int) $row->agent_id,
                'name' => $this->agentName($row->agent_first_name, $row->agent_last_name, $row->agent_user_name, (int) $row->agent_id),
                // The member's page, which a leader has for the people of their team.
                'link' => RecordLinks::agent(McpRole::TeamLeader, (int) $row->agent_id, null, false, led: true),
            ];
        }

        // The one link to show for it: its public page while the website lists it; otherwise its owner's edit form, or the
        // team's audit view for a leader looking at a member's listing.
        $facts['link'] = RecordLinks::listing($scope->role, (int) $row->id, (string) $row->slug, $listed['yes'], $own, $scope->forTeam() && ! $own);

        $facts['links'] = [
            // A listing that is not on the website has no page to share.
            'public' => RecordLinks::listingPublicPage((string) $row->slug, $listed['yes']),
            // Only its own agent has the edit form (the listing's update is the owner's, or an admin's).
            'edit' => $own ? McpLinks::listingEdit($scope->role, (int) $row->id) : null,
            'page' => $this->rowLink($scope, (string) $row->code, (string) $row->name),
        ];

        return $facts;
    }

    /**
     * Why a listing needs attention, in the order of what to do first. The same rule the filters apply in SQL.
     *
     * @param  array<string, mixed>  $ats
     * @return list<array{reason: string, detail: string}>
     */
    private function attention(object $row, array $ats, int $waiting): array
    {
        $reasons = [];

        if ($row->verification_status === 'flagged') {
            $reasons[] = ['reason' => 'flagged', 'detail' => 'An auditor flagged it: the audit notes say what to fix.'];
        }

        if ($waiting > 0) {
            $reasons[] = ['reason' => 'waiting_for_reply', 'detail' => $waiting === 1 ? '1 approved inquiry nobody has answered.' : "{$waiting} approved inquiries nobody has answered."];
        }

        $days = $ats['days_left'] ?? null;

        if ($ats['status'] === 'expired' || ($ats['status'] === 'approved' && $days !== null && $days < 0)) {
            $reasons[] = ['reason' => 'ats_expired', 'detail' => $days !== null && $days < 0
                ? 'Authority to Sell expired '.($days === -1 ? '1 day' : abs($days).' days').' ago ('.$ats['expires_on'].').'
                : 'Authority to Sell is marked expired.'];
        } elseif ($ats['status'] === 'approved' && $days !== null && $days <= self::ATS_WARNING_DAYS) {
            $reasons[] = ['reason' => 'ats_ending', 'detail' => $days === 0
                ? 'Authority to Sell ends today ('.$ats['expires_on'].').'
                : 'Authority to Sell ends in '.($days === 1 ? '1 day' : "{$days} days").' ('.$ats['expires_on'].').'];
        }

        if ($row->verification_status === 'pending_review') {
            $reasons[] = ['reason' => 'sent_back', 'detail' => 'Waiting for an auditor to check it again (Pending Re-audit).'];
        }

        return $reasons;
    }

    /**
     * The Authority to Sell as the AI Report counts it: it only counts when a file was uploaded, because every property
     * starts with the status "approve". Only its state and its date, never a file.
     *
     * @return array{status: string, expires_on: string|null, days_left: int|null, note?: string}
     */
    private function ats(object $row, string $today): array
    {
        if (! (bool) $row->has_ats_files) {
            return ['status' => 'none', 'expires_on' => null, 'days_left' => null];
        }

        $expires = $this->date($row->ats_expiration_date);
        $status = match ($row->ats_status) {
            'approve' => 'approved',
            null => 'unknown',
            default => (string) $row->ats_status,
        };

        // Whole Manila days from today to the date; below zero once it has passed.
        $left = $expires === null ? null : (int) round(Carbon::parse($today, ReportRange::TZ)->startOfDay()->diffInDays(Carbon::parse($expires, ReportRange::TZ)->startOfDay(), false));

        return ['status' => $status, 'expires_on' => $expires, 'days_left' => $left]
            + ($status === 'approved' && $left !== null && $left < 0 ? ['note' => 'Approved on file, but its date has passed.'] : []);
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
            return ['yes' => false, 'note' => 'Private: it is in none of the website\'s searches, lists or sitemap.'];
        }

        // The one rule every tool shares (RecordLinks): public, and its agent active and not deleted.
        if (! RecordLinks::onWebsite($row->visibility, $row->agent_status, $row->agent_deleted_at)) {
            return ['yes' => false, 'note' => 'Its agent is not active, so the website keeps it off its searches and lists.'];
        }

        return ['yes' => true, 'note' => null];
    }

    // ── The facts about a listing ───────────────────────────────────────────

    /**
     * The scope's listings with the tables their facts are in: the type, the place (the project's first, else the
     * barangay's) and the agent. Nothing here is a contact detail; the agent's and the user's other
     * columns are never selected.
     */
    private function detail(array $agentIds): Builder
    {
        return $this->base($agentIds)
            ->leftJoin('property_attributes as pa', 'pa.id', '=', 'properties.property_attribute_id')
            ->leftJoin('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
            ->leftJoin('property_types as pt', 'pt.id', '=', 'pst.property_type_id')
            ->leftJoin('agents as a', 'a.id', '=', 'listings.agent_id')
            ->leftJoin('users as au', 'au.id', '=', 'a.user_id')
            ->leftJoin('projects', function ($join): void {
                $join->on('projects.id', '=', 'properties.project_id')->whereNull('projects.deleted_at');
            })
            ->leftJoin('cities as project_city', 'project_city.id', '=', 'projects.city_id')
            ->leftJoin('provinces as project_province', 'project_province.id', '=', 'projects.prov_id')
            ->leftJoin('barangays as b', 'b.id', '=', 'properties.address_id')
            ->leftJoin('cities as barangay_city', 'barangay_city.id', '=', 'b.city_id')
            ->leftJoin('provinces as barangay_province', 'barangay_province.id', '=', 'barangay_city.province_id');
    }

    /**
     * The columns of a listing, named one by one: no `*`, and none that holds a number, an address, a photo or a file.
     *
     * @param  list<string>  $more
     * @return list<string>
     */
    private function columns(array $more = []): array
    {
        return [
            'listings.id', 'listings.name', 'listings.slug', 'listings.code', 'listings.price', 'listings.visibility',
            'listings.verification_status', 'listings.audited_at', 'listings.agent_id',
            'properties.status', 'properties.has_ats_files', 'properties.ats_status', 'properties.ats_expiration_date',
            'categories.name as category', 'pt.name as type', 'pst.name as subtype',
            'a.first_name as agent_first_name', 'a.last_name as agent_last_name', 'au.name as agent_user_name',
            'a.status as agent_status', 'a.deleted_at as agent_deleted_at',
            'projects.name as project_name',
            'b.name as barangay_name',
            'project_city.name as project_city', 'project_province.name as project_province',
            'barangay_city.name as barangay_city', 'barangay_province.name as barangay_province',
            ...$more,
        ];
    }

    // ── The counts of a page: inquiries and the ones waiting for a reply ────

    /** The last INQUIRY_DAYS Manila days, today included. */
    private function window(): ReportRange
    {
        $today = Carbon::now(ReportRange::TZ);

        return ReportRange::between($today->copy()->subDays(self::INQUIRY_DAYS - 1)->toDateString(), $today->toDateString());
    }

    /**
     * Inquiries clients opened in the window, per listing (the AI Report's definition of an inquiry, whatever their
     * approval status): a range of the chats' (type, type_id) index for the page's ids.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function inquiryCounts(array $ids, ReportRange $window): array
    {
        return DB::table('chats')
            ->join('users as inq', 'inq.id', '=', 'chats.user_id')
            ->join('roles as inq_role', function ($join): void {
                $join->on('inq_role.id', '=', 'inq.role_id')->where('inq_role.name', 'client');
            })
            ->where('chats.type', 'listing')
            ->whereIn('chats.type_id', $ids)
            ->whereNull('chats.deleted_at')
            ->where('chats.created_at', '>=', $window->fromUtc())
            ->where('chats.created_at', '<', $window->toUtc())
            ->groupBy('chats.type_id')
            ->select('chats.type_id as listing_id', DB::raw('COUNT(chats.id) as n'))
            ->get()
            ->mapWithKeys(fn (object $r): array => [(int) $r->listing_id => (int) $r->n])
            ->all();
    }

    /**
     * Approved inquiries nobody on our side has answered, per listing, of any day (the Unanswered Inquiries page's rule,
     * UnansweredInquiryService: an accepted conversation, and no message from anyone but the client that the assistant
     * did not write). Counted among the scope's listings only, and for the given listings when there are any given.
     *
     * @param  list<int>|null  $ids
     * @return array<int, int> the count by listing id, for the listings that have any
     */
    private function waitingCounts(ListingScope $scope, ?array $ids = null): array
    {
        return $this->waiting($scope->agentIds, $ids)->get()
            ->mapWithKeys(fn (object $r): array => [(int) $r->listing_id => (int) $r->n])
            ->all();
    }

    /**
     * The same, as a query: one row for each listing of the agents that has any (listing_id, n). It starts from the
     * agents' listings (their index), then the chats of those listings (the (type, type_id) index), so it reads the
     * scope's inquiries and nobody else's.
     *
     * @param  list<int>  $agentIds
     * @param  list<int>|null  $listingIds  only these listings
     */
    private function waiting(array $agentIds, ?array $listingIds = null): Builder
    {
        return DB::table('listings as ul')
            ->whereIn('ul.agent_id', $agentIds)
            ->when($listingIds !== null, fn (Builder $q) => $q->whereIn('ul.id', (array) $listingIds))
            ->whereNull('ul.deleted_at')
            ->tap(fn (Builder $q) => LeftCompany::excludeAgents($q, 'ul.agent_id'))
            ->join('chats as ch', function ($join): void {
                $join->on('ch.type_id', '=', 'ul.id')->where('ch.type', 'listing');
            })
            ->join('conversations as c', 'c.chat_id', '=', 'ch.id')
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
            ->groupBy('ul.id')
            ->select('ul.id as listing_id', DB::raw('COUNT(DISTINCT c.id) as n'));
    }

    // ── The summary, and a team's per-agent counts ──────────────────────────

    /**
     * What needs attention across the whole scope, whatever a page is filtered to: one grouped query over the scope's
     * listings (the agent's index leads), summed per agent and in all.
     *
     * @return array{totals: array<string, int>, agents: array<int, array<string, int>>}
     */
    private function summary(ListingScope $scope, string $today, array $waitingIds): array
    {
        $soon = $this->soon($today);
        $waits = $this->inList($waitingIds);
        $expired = "properties.has_ats_files = 1 AND (properties.ats_status = 'expired' OR (properties.ats_status = 'approve' AND properties.ats_expiration_date < ?))";
        $ending = "properties.has_ats_files = 1 AND properties.ats_status = 'approve' AND properties.ats_expiration_date >= ? AND properties.ats_expiration_date <= ?";
        $any = "listings.verification_status IN ('flagged', 'pending_review') OR (properties.has_ats_files = 1 AND (properties.ats_status = 'expired' OR (properties.ats_status = 'approve' AND properties.ats_expiration_date IS NOT NULL AND properties.ats_expiration_date <= ?))) OR {$waits}";

        $rows = $this->base($scope->agentIds)
            ->groupBy('listings.agent_id')
            ->select('listings.agent_id')
            ->selectRaw('COUNT(*) as listings')
            ->selectRaw("SUM(CASE WHEN listings.verification_status = 'flagged' THEN 1 ELSE 0 END) as flagged")
            ->selectRaw("SUM(CASE WHEN listings.verification_status = 'pending_review' THEN 1 ELSE 0 END) as sent_back")
            ->selectRaw("SUM(CASE WHEN {$expired} THEN 1 ELSE 0 END) as ats_expired", [$today])
            ->selectRaw("SUM(CASE WHEN {$ending} THEN 1 ELSE 0 END) as ats_ending", [$today, $soon])
            ->selectRaw("SUM(CASE WHEN {$waits} THEN 1 ELSE 0 END) as waiting_for_reply", $waitingIds)
            ->selectRaw("SUM(CASE WHEN {$any} THEN 1 ELSE 0 END) as needs_attention", [$soon, ...$waitingIds])
            ->get();

        $keys = ['listings', 'needs_attention', 'flagged', 'sent_back', 'ats_expired', 'ats_ending', 'waiting_for_reply'];
        $totals = array_fill_keys($keys, 0);
        $agents = [];

        foreach ($rows as $row) {
            foreach ($keys as $key) {
                $agents[(int) $row->agent_id][$key] = (int) $row->{$key};
                $totals[$key] += (int) $row->{$key};
            }
        }

        return ['totals' => $totals, 'agents' => $agents];
    }

    /**
     * A team's counts for each member who has listings, the ones with the most to do first.
     *
     * @param  array<int, array<string, int>>  $agents  by agent id
     * @return array{members: list<array<string, mixed>>, not_shown?: int}
     */
    private function byAgent(array $agents): array
    {
        $ranked = [];

        foreach ($agents as $id => $counts) {
            $ranked[] = ['id' => (int) $id] + $counts;
        }

        // The most to do first, then the most listings, then the lowest id (so the order is the same every time).
        usort($ranked, fn (array $a, array $b): int => [$b['needs_attention'], $b['listings'], $a['id']] <=> [$a['needs_attention'], $a['listings'], $b['id']]);

        // The counts come from base(), which leaves out anyone who has left Filipino Homes, so nobody here is named who has.
        $shown = array_slice($ranked, 0, self::BY_AGENT_MAX);
        $names = DB::table('agents as a')
            ->leftJoin('users as au', 'au.id', '=', 'a.user_id')
            ->whereIn('a.id', array_column($shown, 'id'))
            ->get(['a.id', 'a.first_name', 'a.last_name', 'au.name as user_name'])
            ->keyBy('id');

        $list = [];

        foreach ($shown as $counts) {
            $person = $names->get($counts['id']);
            $list[] = [
                'id' => $counts['id'],
                'name' => $this->agentName($person?->first_name, $person?->last_name, $person?->user_name, $counts['id']),
                // The member's page, which a leader has for the people of their team.
                'link' => RecordLinks::agent(McpRole::TeamLeader, $counts['id'], null, false, led: true),
            ] + array_diff_key($counts, ['id' => 1]);
        }

        return ['members' => $list] + (count($ranked) > count($shown) ? ['not_shown' => count($ranked) - count($shown)] : []);
    }

    // ── What an answer says about itself ────────────────────────────────────

    /** @return array<string, mixed> */
    private function scopeLine(ListingScope $scope): array
    {
        if (! $scope->forTeam()) {
            return ['of' => 'your own listings'];
        }

        return [
            'of' => count($scope->agentIds) === 1 ? 'one agent of your team' : 'your team',
            'team' => ['id' => $scope->teamId, 'name' => $this->teams->name($scope->teamId)],
            'agents' => count($scope->agentIds),
        ];
    }

    /** @return list<string> */
    private function notes(ListingScope $scope): array
    {
        $notes = [
            'Needs attention means: flagged by an auditor; waiting for an auditor to check it again (Pending Re-audit); an Authority to Sell that ends within '.self::ATS_WARNING_DAYS.' days or has expired (a date that has passed counts even while it still says approved); or an approved inquiry nobody has answered. A listing not audited yet is not counted: needs=not_audited lists those. Those with the most reasons come first.',
            'Audit status: flagged, pending_review, verified, fully_verified or not audited. inquiries.last_30_days is the conversations clients opened in the last '.self::INQUIRY_DAYS.' Manila days, whatever their approval status; waiting_for_reply is the approved inquiries of any day that nobody on our side has answered (the assistant\'s own messages do not count); in the summary it is the number of LISTINGS that have one.',
            'summary'.($scope->forTeam() ? ' and by_agent count' : ' counts').' every listing in scope, whatever the page is filtered to. The listings a person has deleted are not here.',
        ];

        if ($scope->forTeam()) {
            $notes[] = 'The team is the agents the reports credit to it: one who also sits in a lower-numbered team is counted there, so their listings are not here. A member with no listings is not listed.';
        }

        return $notes;
    }

    /**
     * Where the person opens the same list on the website, as far as the page can say it (it reads one audit filter,
     * one Authority to Sell filter, a status, a visibility, a category and a search from its address).
     */
    private function pageLink(ListingScope $scope, string $needs, ?string $status, ?string $visibility, ?string $category, ?string $search): string
    {
        $options = match ($needs) {
            'flagged' => ['verification' => 'flagged'],
            'sent_back' => ['verification' => 'pending_review'],
            'not_audited' => ['verification' => 'unverified'],
            default => [],
        };

        foreach (['status' => $status, 'visibility' => $visibility, 'category' => $category, 'search' => $search] as $name => $value) {
            if ($value !== null) {
                $options[$name] = $value;
            }
        }

        return $scope->forTeam() ? McpLinks::teamListings($options) : McpLinks::myListings($options);
    }

    /** The listings page opened on one listing: it searches a code (or, with none, the title). */
    private function rowLink(ListingScope $scope, string $code, string $name): string
    {
        $term = trim($code) !== '' ? trim($code) : trim($name);
        $options = $term === '' ? [] : ['search' => mb_substr($term, 0, self::SEARCH_MAX)];

        return $scope->forTeam() ? McpLinks::teamListings($options) : McpLinks::myListings($options);
    }

    // ── The audit, as the owner is shown it ─────────────────────────────────

    /**
     * Which checklist items the auditor has not confirmed. Nothing when no checklist was saved. The items are the
     * audit window's own names, never text somebody wrote.
     *
     * @return array{confirmed: int, total: int, not_confirmed: list<string>}|null
     */
    private function checklist(mixed $stored, bool $isLand): ?array
    {
        $ticks = is_string($stored) ? json_decode($stored, true) : $stored;

        if (! is_array($ticks) || $ticks === []) {
            return null;
        }

        // Amenities do not apply to a bare lot: the audit window hides that row for a Land listing.
        $items = $isLand ? array_diff_key(self::CHECKLIST, ['amenities' => 1]) : self::CHECKLIST;
        $open = [];

        foreach ($items as $key => $label) {
            if (empty($ticks[$key])) {
                $open[] = $label;
            }
        }

        return ['confirmed' => count($items) - count($open), 'total' => count($items), 'not_confirmed' => $open];
    }

    /**
     * The names of the fields an owner changed after the audit flagged the listing, and not what they were changed to:
     * the old and the new text are the agent's own words, and the owner is not shown them here.
     *
     * @return list<string>
     */
    private function changedLabels(mixed $stored): array
    {
        $edits = is_string($stored) ? json_decode($stored, true) : $stored;

        if (! is_array($edits)) {
            return [];
        }

        $labels = [];

        foreach ($edits as $edit) {
            $label = is_array($edit) && is_string($edit['label'] ?? null) ? $edit['label'] : null;

            if ($label !== null && in_array($label, self::EDITED_LABELS, true) && ! in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    // ── Values ──────────────────────────────────────────────────────────────

    /** The last day of the Authority to Sell warning period, as a Manila date. */
    private function soon(string $today): string
    {
        return Carbon::parse($today, ReportRange::TZ)->addDays(self::ATS_WARNING_DAYS)->toDateString();
    }

    /** A LIKE pattern for a word anywhere in a text, with the characters LIKE reads as its own taken literally. */
    private function like(string $text): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%';
    }

    /**
     * `listings.id IN (?, ?, ...)` for the given ids (one placeholder each), or a condition that is never true when there
     * are none. The ids are passed as bindings by whoever uses it.
     *
     * @param  list<int>  $ids
     */
    private function inList(array $ids): string
    {
        return $ids === [] ? '1 = 0' : 'listings.id IN ('.implode(', ', array_fill(0, count($ids), '?')).')';
    }

    /** @param  list<string>  $allowed */
    private function assertChoice(string $name, string $value, array $allowed): void
    {
        if (! in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("{$name} has to be one of: ".implode(', ', $allowed).'.');
        }
    }

    private function agentName(?string $first, ?string $last, ?string $userName, int $id): string
    {
        $name = trim(trim((string) $first).' '.trim((string) $last));

        return $name !== '' ? $name : (trim((string) $userName) !== '' ? trim((string) $userName) : 'Agent '.$id);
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
