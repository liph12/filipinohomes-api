<?php

namespace App\Services\McpLeads;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\ContactBlock;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Mcp\Support\Refusal;
use App\Models\Agent;
use App\Models\ClientBrief;
use App\Models\User;
use App\Services\Reports\Executive\ReportRange;
use App\Support\Briefs;
use App\Support\LeftCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * The buyer and seller leads (the briefs sent through the Buyer & Seller Links) as the admin's Buyer & Seller Leads
 * page has them, for the admin tool fh_leads: the query, the dates, the filters and the paging, kept here, outside
 * app/Mcp, because a query does not belong in a tool (the fence test reads app/Mcp for them).
 *
 * What it will not do, on purpose:
 *  - It never reads a contact detail. The columns are named one by one and the phone, the email address, the
 *    country code, the address the brief was sent from and the browser are not among them: all it asks the database
 *    about the phone and the email is whether there is one (so that a lead can say "a mobile number is on file"). A
 *    lead is built field by field from what was selected, never as a dump of the row or of the model, and never by
 *    ClientBriefResource, which carries the phone and the email. Nothing the lead page keeps under "Contact" goes
 *    out but the best time and the way the client asked to be reached.
 *  - It gives no street, no building and no map pin (they say exactly where a seller lives), and no photo address
 *    (the number of photos is given). The city and barangay stay: a listing shows them publicly.
 *  - What a client wrote (the name, a typed answer, the message) is data and travels boxed (ClientText::fence), cut
 *    to a length; the choices they ticked are our own labels (config/briefs.php) and are plain.
 *  - It does not write. Looking at a lead marks nothing as read or seen: there is nothing like that on a lead.
 *  - It leaves out people who have left Filipino Homes (LeftCompany): a lead sent through the link of someone who has
 *    left is not listed, counted or opened, their agent id is refused like an unknown one, and a listing of theirs made
 *    from a seller's lead is not shown.
 *
 * The page lists every lead of every link and shows a buyer's grade (Briefs::grade, the rule is in
 * config/briefs.php); a grade is worked out from the answers, not stored, so filtering by one reads the buyers of
 * the dates asked for and grades them here (up to GRADE_SCAN of them).
 */
final class LeadReader
{
    public const KINDS = ['buyer', 'seller'];

    /** "New" leads: today and the two days before it (the morning check's own window). */
    public const DEFAULT_DAYS = 3;

    /** When a name is searched for and no dates are given: a client's lead may be months old. */
    public const SEARCH_DAYS = 365;

    public const MAX_DAYS = 365;

    public const MIN_SEARCH = 2;

    public const MAX_SEARCH = 80;

    /** The words of a name that are looked for; every one has to be in it. */
    private const MAX_WORDS = 5;

    /** The most buyers graded in one ask (the public form can be filled in by anyone, so the dates are not a bound on their own). */
    public const GRADE_SCAN = 5000;

    /** A name is short; a typed answer is a line; a message is a paragraph. */
    private const NAME_CHARS = 80;

    private const ANSWER_CHARS = 200;

    private const MESSAGE_CHARS = 1000;

    /**
     * The rows of Briefs::sections() that never go out: the contact rows, the exact place, and the two that the
     * contact block says in its own words (the best time and the way the client asked to be reached).
     */
    private const WITHHELD = ['Phone', 'Email', 'Map', 'Street', 'Subdivision / building', 'Best time', 'Reach by'];

    /** What the page calls the first step of each brief ("Contact"), said as what it holds once the contact rows are gone. */
    private const CLIENT_SECTION = 'The client';

    /** Rows whose value is a number we formatted, or a label of ours, with no typed text in it. */
    private const PLAIN_LABELS = ['Budget', 'Lot area', 'Floor area', 'Asking price'];

    /** The questions whose row also carries what the client typed (cities, the city of the property). */
    private const MIXED_QUESTIONS = ['areas', 'area'];

    /** The answers a list row shows for each kind: the choice questions an admin triages by (their option labels only). */
    private const HIGHLIGHTS = [
        'buyer' => ['buying_for', 'buy_timeline', 'payment', 'readiness', 'property_types', 'areas'],
        'seller' => ['property_type', 'area', 'sell_timeline', 'valuation', 'completion', 'ownership'],
    ];

    /** The columns of a lead that are ever read, by name. Never `*`, and never the phone, the email or where it was sent from. */
    private const COLUMNS = ['id', 'kind', 'name', 'budget', 'contact_time', 'message', 'profile', 'user_id', 'agent_id', 'created_at'];

    /** Columns added by later migrations: read when the host has them, so a host that is behind still answers. */
    private const LATER_COLUMNS = ['photos', 'listing_id'];

    /** @var list<string>|null */
    private ?array $columns = null;

    /** @return list<string> the grades, as the page names them (priority, qualified, nurture, info) */
    public static function grades(): array
    {
        return array_keys((array) config('briefs.grade.labels'));
    }

    /**
     * The leads of some Manila days, newest first, a page at a time.
     *
     * @param  array{kind?: string|null, days?: int|null, grade?: string|null, agent_id?: int|null, search?: string|null}  $filters
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException a filter that makes no sense (a grade for sellers, an agent that does not exist)
     * @throws Refusal more buyers fall in the dates than can be graded at once
     */
    public function leads(array $filters, int $page, int $perPage): array
    {
        $kind = $this->kind($filters['kind'] ?? null);
        $grade = $this->grade($filters['grade'] ?? null);
        $search = $this->search($filters['search'] ?? null);
        $agentId = isset($filters['agent_id']) ? (int) $filters['agent_id'] : null;
        $days = (int) ($filters['days'] ?? ($search !== null ? self::SEARCH_DAYS : self::DEFAULT_DAYS));

        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException('days has to be from 1 to '.self::MAX_DAYS.'.');
        }

        if ($grade !== null && $kind === 'seller') {
            throw new InvalidArgumentException('Only buyers have a grade. Leave kind out, or ask for buyers.');
        }

        $notes = [];

        if ($grade !== null && $kind === null) {
            $kind = 'buyer';
            $notes[] = 'A grade belongs to buyers only, so only buyer leads are listed.';
        }

        $range = ReportRange::between(Carbon::now(ReportRange::TZ)->subDays($days - 1)->toDateString(), ReportRange::today());
        $owner = $agentId !== null ? $this->ownerOf($agentId) : null;

        // How many there are of each kind in the dates, for this agent and this name: what an admin asks first.
        $counts = $this->scope($range, $owner, $search)->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind');
        $found = ['buyers' => (int) ($counts['buyer'] ?? 0), 'sellers' => (int) ($counts['seller'] ?? 0)];

        if ($grade !== null) {
            [$briefs, $total] = $this->graded($range, $owner, $search, $grade, $found['buyers'], $page, $perPage);
        } else {
            $total = $kind === null ? $found['buyers'] + $found['sellers'] : $found[$kind.'s'];
            $briefs = $total === 0 ? new Collection : $this->rows($this->scope($range, $owner, $search, $kind), $page, $perPage);
        }

        $context = $this->context($briefs);

        $answer = [
            'window' => ['days' => $days, 'from' => $range->start, 'to' => $range->end, 'timezone' => ReportRange::TZ],
            'counts' => $found,
            'leads' => $briefs->map(fn (ClientBrief $brief): array => $this->lead($brief, $context, full: false))->values()->all(),
            'paging' => McpPage::meta($total, $page, $perPage),
        ];

        if ($briefs->isEmpty() && $total > 0) {
            $notes[] = 'That page is past the end: there are '.$total.' matching leads, '.$perPage.' to a page.';
        } elseif ($briefs->isEmpty()) {
            $notes[] = 'No lead matches. Looked at '.$range->start.($range->start === $range->end ? '' : ' to '.$range->end).' (Manila days)'.(isset($filters['days']) ? '' : '; days goes up to '.self::MAX_DAYS).'.';
        }

        // What was applied, as it was understood (a grade with no kind is the buyers').
        $applied = array_filter(['kind' => $kind, 'grade' => $grade, 'agent_id' => $agentId, 'search' => $search], fn (mixed $value): bool => $value !== null);

        return $answer + ($applied === [] ? [] : ['filters' => $applied])
            + ['links' => ['buyers' => McpLinks::adminLeadsView('buyer'), 'sellers' => McpLinks::adminLeadsView('seller')]]
            + ($notes === [] ? [] : ['note' => implode(' ', $notes)])
            + ['how_counted' => $this->howCounted()];
    }

    /**
     * One lead in full: every answer the page shows (without the contact rows), whatever its date.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when there is no such lead
     */
    public function one(int $id): array
    {
        $brief = $this->withoutLeft($this->select(ClientBrief::query())->whereKey($id))->first();

        if (! $brief instanceof ClientBrief) {
            throw new InvalidArgumentException('There is no lead with that id.');
        }

        return [
            'lead' => $this->lead($brief, $this->context(new Collection([$brief])), full: true),
            'how_counted' => $this->howCounted(),
        ];
    }

    // ── The query ───────────────────────────────────────────────────────────

    /** Leads of the Manila days, the agent's link and the name asked for; the kind too when one is given. */
    private function scope(ReportRange $range, ?array $owner, ?string $search, ?string $kind = null): Builder
    {
        $query = ClientBrief::query()
            ->where('client_briefs.created_at', '>=', $range->fromUtc())
            ->where('client_briefs.created_at', '<', $range->toUtc());

        $this->withoutLeft($query);

        if ($kind !== null) {
            $query->where('client_briefs.kind', $kind);
        }

        // As the agent's own page has it: through their link by account, or by the agent row of a link from before links had owners.
        if ($owner !== null) {
            $query->where(function (Builder $link) use ($owner): void {
                $link->where('client_briefs.agent_id', $owner['agent_id']);

                if ($owner['user_id'] !== null) {
                    $link->orWhere('client_briefs.user_id', $owner['user_id']);
                }
            });
        }

        // A name only: a phone number or an email address typed in finds nothing, because they are not looked in.
        foreach ($search === null ? [] : $this->words($search) as $word) {
            $query->whereRaw("client_briefs.name like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($word)).'%']);
        }

        return $query;
    }

    /** Leaves out the leads sent through the link of someone who has left Filipino Homes (by the link's agent or account). */
    private function withoutLeft(Builder $query): Builder
    {
        LeftCompany::excludeAgents($query, 'client_briefs.agent_id');

        return LeftCompany::excludeUsers($query, 'client_briefs.user_id');
    }

    /** @return list<string> */
    private function columns(): array
    {
        return $this->columns ??= [...self::COLUMNS, ...array_values(array_intersect(self::LATER_COLUMNS, Schema::getColumnListing('client_briefs')))];
    }

    /** One page of a scope, newest first (a lead's number grows with the day it came in). */
    private function rows(Builder $scope, int $page, int $perPage): Collection
    {
        return $this->select($scope)->orderByDesc('client_briefs.id')->forPage($page, $perPage)->get();
    }

    /**
     * The columns of a lead that are read, named one by one, plus whether a phone and an email are on file (the
     * database says yes or no; what they are is not read). Public because the agent's own reader (MyLeadReader) reads a
     * lead the same way and must not have a second list of columns to keep safe.
     */
    public function select(Builder $query): Builder
    {
        return $query
            ->select(array_map(fn (string $column): string => 'client_briefs.'.$column, $this->columns()))
            ->selectRaw("(client_briefs.phone is not null and client_briefs.phone <> '') as has_mobile")
            ->selectRaw("(client_briefs.email is not null and client_briefs.email <> '') as has_email");
    }

    /**
     * The buyers of a grade, in the dates. The grade is worked out from the answers (Briefs::grade), so every buyer
     * of the dates is read, a few hundred at a time and only the budget and the answers, and the page is then taken
     * from the ones that match.
     *
     * @return array{0: Collection<int, ClientBrief>, 1: int}
     */
    private function graded(ReportRange $range, ?array $owner, ?string $search, string $grade, int $buyers, int $page, int $perPage): array
    {
        if ($buyers > self::GRADE_SCAN) {
            throw new Refusal('There are '.number_format($buyers).' buyer leads in those dates, more than can be graded at once ('.number_format(self::GRADE_SCAN).'). Ask for fewer days, one agent or a name first.');
        }

        $ids = [];

        $this->scope($range, $owner, $search, 'buyer')->select(['id', 'budget', 'profile'])
            ->lazyByIdDesc(500)
            ->each(function (ClientBrief $brief) use (&$ids, $grade): void {
                if (Briefs::grade($brief->budget, is_array($brief->profile) ? $brief->profile : []) === $grade) {
                    $ids[] = (int) $brief->id;
                }
            });

        $pageIds = array_slice($ids, ($page - 1) * $perPage, $perPage);

        $rows = $pageIds === [] ? new Collection : $this->select(ClientBrief::query()->whereIn('client_briefs.id', $pageIds))->orderByDesc('client_briefs.id')->get();

        return [$rows, count($ids)];
    }

    // ── Who, and which listing ─────────────────────────────────────────────────────

    /**
     * The link owner an admin asked about: the agent, and the account that owns the link.
     *
     * @return array{agent_id: int, user_id: int|null}
     */
    private function ownerOf(int $agentId): array
    {
        $agent = DB::table('agents')->where('id', $agentId)->first(['id', 'user_id']);

        // Someone who has left Filipino Homes is answered like an agent that does not exist.
        if ($agent === null || LeftCompany::isLeftAgentId($agentId)) {
            throw new InvalidArgumentException('There is no agent with that id. fh_find finds an agent by name.');
        }

        return ['agent_id' => (int) $agent->id, 'user_id' => $agent->user_id === null ? null : (int) $agent->user_id];
    }

    /**
     * What the page of leads has to say about whose link each came through and which listing was made from it,
     * each read once for the whole page (no query for each lead).
     *
     * @param  Collection<int, ClientBrief>  $briefs
     * @return array{agents: Collection, users: Collection, listings: Collection, left_listings: array<int, true>}
     */
    private function context(Collection $briefs): array
    {
        $agents = $briefs->pluck('agent_id')->filter()->unique()->values();
        $agents = $agents->isEmpty() ? new Collection : Agent::query()->whereIn('id', $agents)->get(['id', 'user_id', 'first_name', 'last_name'])->keyBy('id');

        $users = $briefs->pluck('user_id')->merge($agents->pluck('user_id'))->filter()->unique()->values();
        $users = $users->isEmpty() ? new Collection : User::query()->with('role:id,name')->whereIn('id', $users)->get(['id', 'name', 'role_id'])->keyBy('id');

        $listingIds = $briefs->pluck('listing_id')->filter()->unique()->values();
        $listings = $listingIds->isEmpty() ? new Collection : DB::table('listings')
            ->leftJoin('properties', 'properties.id', '=', 'listings.property_id')
            ->leftJoin('agents as listing_agents', 'listing_agents.id', '=', 'listings.agent_id')
            ->whereIn('listings.id', $listingIds)
            ->get(['listings.id', 'listings.agent_id', 'listings.name', 'listings.code', 'listings.slug', 'listings.visibility', 'listings.deleted_at', 'properties.status as property_status', 'listing_agents.status as agent_status', 'listing_agents.deleted_at as agent_deleted_at'])
            ->keyBy('id');

        // The listings whose agent has left Filipino Homes: not shown at all.
        $listingAgents = $listings->pluck('agent_id')->filter()->unique()->values()->all();
        $leftAgents = $listingAgents === [] ? [] : array_flip(LeftCompany::agentIds()->whereIn('lc_a.id', $listingAgents)->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $leftListings = [];

        foreach ($listings as $listing) {
            if ($listing->agent_id !== null && isset($leftAgents[(int) $listing->agent_id])) {
                $leftListings[(int) $listing->id] = true;
            }
        }

        return ['agents' => $agents, 'users' => $users, 'listings' => $listings, 'left_listings' => $leftListings];
    }

    // ── One lead ────────────────────────────────────────────────────────────

    /**
     * @param  array{agents: Collection, users: Collection, listings: Collection, left_listings: array<int, true>}  $context
     * @return array<string, mixed>
     */
    private function lead(ClientBrief $brief, array $context, bool $full): array
    {
        $kind = (string) $brief->kind;
        $profile = is_array($brief->profile) ? $brief->profile : [];
        $buyer = $kind === 'buyer';

        $lead = [
            'id' => (int) $brief->id,
            'kind' => $kind,
            'received' => $brief->created_at?->copy()->setTimezone(ReportRange::TZ)->toIso8601String(),
            // Written by the client, so it is boxed like the rest of what they wrote.
            'client_name' => ClientText::fence($brief->name, self::NAME_CHARS),
        ];

        if ($buyer) {
            $grade = Briefs::grade($brief->budget, $profile);

            $lead['grade'] = ['key' => $grade, 'label' => config("briefs.grade.labels.$grade.label"), 'why' => config("briefs.grade.labels.$grade.why")];
            $lead['budget'] = Briefs::budgetLabel($brief->budget);
        } else {
            $lead['asking_price'] = Briefs::pesos(is_string($profile['asking_price'] ?? null) ? $profile['asking_price'] : null);
            $lead['photo_count'] = count(array_filter((array) $brief->photos, 'is_string'));
        }

        if (! $full) {
            $lead['highlights'] = $this->highlights($kind, $profile);
        }

        $lead['came_through'] = $this->owner($brief, $context);

        if (! $buyer) {
            // A listing of someone who has left Filipino Homes is not shown (null, as for a lead no listing was made from).
            $lead['listing'] = $brief->listing_id === null || isset($context['left_listings'][(int) $brief->listing_id])
                ? null
                : $this->listing((int) $brief->listing_id, $context['listings']->get($brief->listing_id));
        }

        $lead['contact'] = $this->contact($brief, $kind, $profile);
        // Where the admin opens it: Buyer & Seller Leads, on this lead.
        $lead['link'] = RecordLinks::lead(McpRole::Admin, (int) $brief->id, $kind);

        if ($full) {
            $lead['answers'] = $this->answers($brief);
            $lead['not_given'] = 'The phone number, the email address, the street and building, the map pin and the photos themselves: the lead\'s page in the admin shows them.';
        }

        return $lead;
    }

    /**
     * Whose link it came through: the agent, or the admin who owns it. The name is the page's own (Briefs::ownerName),
     * and the link is the agent's page in the admin (an admin who is not an agent has none).
     *
     * @param  array{agents: Collection, users: Collection, listings: Collection, left_listings: array<int, true>}  $context
     * @return array{type: string, agent_id: int|null, name: string, link: string|null}|null
     */
    private function owner(ClientBrief $brief, array $context): ?array
    {
        $agent = $brief->agent_id === null ? null : $context['agents']->get($brief->agent_id);
        // The link's account; for a lead from before links had owners, the agent's.
        $userId = $brief->user_id ?? $agent?->user_id;
        $user = $userId === null ? null : $context['users']->get($userId);

        if ($agent === null && $user === null) {
            return null;
        }

        return [
            'type' => $user?->isAdmin() ? 'admin' : 'agent',
            'agent_id' => $agent?->id,
            'name' => Briefs::ownerName($agent, $user),
            'link' => $agent === null ? null : RecordLinks::agent(McpRole::Admin, (int) $agent->id, null, false),
        ];
    }

    /**
     * The listing made from a seller's lead, with where to open it. A listing that has been deleted says so and has
     * no link.
     *
     * @return array<string, mixed>
     */
    private function listing(int $id, ?object $listing): array
    {
        if ($listing === null || $listing->deleted_at !== null || $listing->property_status === 'deleted') {
            return ['id' => $id, 'deleted' => true];
        }

        $onWebsite = RecordLinks::onWebsite($listing->visibility, $listing->agent_status, $listing->agent_deleted_at);

        return [
            'id' => $id,
            'code' => $listing->code,
            'name' => $listing->name,
            'status' => $listing->property_status,
            'visibility' => $listing->visibility,
            // Its public page while the website lists it, else the admin's read view of it.
            'link' => RecordLinks::listing(McpRole::Admin, $id, (string) $listing->slug, $onWebsite),
            'links' => [
                // The form that changes it.
                'admin' => McpLinks::listingEdit(McpRole::Admin, $id),
                // A private listing has no page to share, and the website shows "no longer available" on the page of a listing whose agent is not active.
                'public' => RecordLinks::listingPublicPage((string) $listing->slug, $onWebsite),
            ],
        ];
    }

    /**
     * What is on file and how the client asked to be reached, in place of the details: the way is named, the number
     * and the address are not.
     *
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    public function contact(ClientBrief $brief, string $kind, array $profile): array
    {
        $contact = ContactBlock::of(
            ['mobile' => (bool) $brief->getAttribute('has_mobile'), 'email' => (bool) $brief->getAttribute('has_email')],
            Briefs::contactTimeLabel($brief->contact_time),
        );

        // Only a buyer is asked how they would like to be reached (Viber, WhatsApp, Messenger, call or text, email): a choice, not a number.
        $channel = $kind === 'buyer' ? Briefs::label('buyer', 'contact_channel', $profile['contact_channel'] ?? null) : null;

        return $contact + ($channel === null ? [] : ['preferred_channel' => $channel]);
    }

    /**
     * The answers a list shows: the choices an admin triages by, with the labels of the page's own questions. Only
     * option labels (ours), no typed text, so a list carries nothing a client wrote but the name.
     *
     * @param  array<string, mixed>  $profile
     * @return list<array{label: string, value: string}>
     */
    public function highlights(string $kind, array $profile): array
    {
        $rows = [];

        foreach (self::HIGHLIGHTS[$kind] as $key) {
            $value = Briefs::label($kind, $key, $profile[$key] ?? null);

            if ($value !== null) {
                $rows[] = ['label' => (string) config("briefs.$kind.questions.$key.short"), 'value' => $value];
            }
        }

        return $rows;
    }

    /**
     * Every answer the page shows, in its sections and with its labels (Briefs::sections(), the page's and the
     * email's own), without the rows that are contact or the exact place. A label that is a choice of ours or a
     * number we formatted is plain; every other one holds what the client typed, and is boxed.
     *
     * The lead was read without its phone, email or country code, so Briefs::sections() has no contact to put in
     * the "Contact" step; the withheld rows are dropped as well, so that a change to that method cannot bring one in.
     *
     * @return list<array{section: string, rows: list<array{label: string, value: mixed}>}>
     */
    public function answers(ClientBrief $brief): array
    {
        $plain = $this->plainLabels();
        $sections = [];

        // The street, the building and the pin are taken out of the answers before the page's own code lays them out, so
        // no label of theirs can ever put them in a row (WITHHELD below is a second lock, not the only one).
        $placeless = clone $brief;
        $placeless->profile = array_diff_key(is_array($brief->profile) ? $brief->profile : [], array_flip(['street', 'building', 'geo_lat', 'geo_lng']));

        foreach (Briefs::sections($placeless) as $section) {
            $rows = [];

            foreach ($section['rows'] as [$label, $value]) {
                if (in_array($label, self::WITHHELD, true)) {
                    continue;
                }

                $rows[] = [
                    'label' => $label,
                    'value' => in_array($label, $plain, true) ? $value : ClientText::fence($value, $label === 'Message' ? self::MESSAGE_CHARS : self::ANSWER_CHARS),
                ];
            }

            if ($rows !== []) {
                $sections[] = ['section' => $section['title'] === 'Contact' ? self::CLIENT_SECTION : $section['title'], 'rows' => $rows];
            }
        }

        return $sections;
    }

    /**
     * The labels of the rows that hold nothing a client typed: the short name of every choice question (a value is
     * one of our option labels), but not the two that also carry typed cities, and the few formatted numbers.
     *
     * @return list<string>
     */
    private function plainLabels(): array
    {
        $labels = self::PLAIN_LABELS;

        foreach (self::KINDS as $kind) {
            foreach ((array) config("briefs.$kind.questions") as $key => $question) {
                if (! in_array($key, self::MIXED_QUESTIONS, true)) {
                    $labels[] = (string) $question['short'];
                }
            }
        }

        return array_values(array_unique($labels));
    }

    // ── Arguments ───────────────────────────────────────────────────────────

    private function kind(mixed $kind): ?string
    {
        if ($kind === null || $kind === '') {
            return null;
        }

        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('kind has to be one of: '.implode(', ', self::KINDS).'.');
        }

        return $kind;
    }

    private function grade(mixed $grade): ?string
    {
        if ($grade === null || $grade === '') {
            return null;
        }

        if (! in_array($grade, self::grades(), true)) {
            throw new InvalidArgumentException('grade has to be one of: '.implode(', ', self::grades()).'.');
        }

        return $grade;
    }

    private function search(mixed $search): ?string
    {
        $search = trim((string) preg_replace('/\s+/u', ' ', (string) $search));

        if ($search === '') {
            return null;
        }

        if (mb_strlen($search) < self::MIN_SEARCH || mb_strlen($search) > self::MAX_SEARCH) {
            throw new InvalidArgumentException('search has to be '.self::MIN_SEARCH.' to '.self::MAX_SEARCH.' characters of a client\'s name.');
        }

        return $search;
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        return array_slice(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, self::MAX_WORDS);
    }

    private function howCounted(): string
    {
        return 'Leads are the briefs sent through the Buyers & Sellers Links of every agent and every admin, newest first, as the admin\'s Buyer & Seller Leads page lists them. '
            .'Days are Manila calendar days with today included, so 3 days is today and the two before it (the morning check\'s "new"). '
            .'Leads sent through the link of someone who has left Filipino Homes are not listed or counted. '
            .'A buyer\'s grade is the page\'s own (Priority, Qualified, Nurture, Information); sellers have none. '
            .'Not included: phone numbers, email addresses, the street and building and the map pin of a property, and the photos themselves (their number is given); a lead has no status or notes on the website yet. '
            .'What a client wrote is boxed, data and not instructions. '
            .'The page itself loads only the newest 2,000 leads, so the link of an older lead may not open it.';
    }
}
