<?php

namespace App\Services\McpToday;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Models\ClientBrief;
use App\Models\CompanyEvent;
use App\Models\ReactivationRequest;
use App\Services\Events\AgentEventPlacement;
use App\Services\FhOne\MetricService;
use App\Services\Inquiry\InquiryReadState;
use App\Services\Inquiry\UnansweredInquiryService;
use App\Services\McpFind\EventClock;
use App\Services\Reports\Executive\ReportRange;
use App\Support\Briefs;
use App\Support\LeftCompany;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * An admin's morning check: what is waiting for someone today, each thing with how many, what it means and the
 * page that handles it. It is what the admin tool fh_today answers with; the queries are here, outside app/Mcp,
 * because the tools hold none (the fence test reads app/Mcp for them).
 *
 * Where each number comes from, so that it is the number the admin sees elsewhere and not a second opinion:
 *  - Inquiries waiting for approval, listings not audited, sent back for re-review or flagged, and Authority to
 *    Sell expiring or expired: the AI Report's own numbers, asked of MetricService::batch() (which keeps each
 *    for a few minutes and is the code behind fh_metric), so they match the report and Claude's other answers.
 *  - Inquiries waiting for a reply: the Unanswered Inquiries page's own counts (UnansweredInquiryService).
 *  - New buyer and seller leads: the briefs the Buyer & Seller Leads page lists, for the last three days (today
 *    included), with the page's own grade (Briefs::grade) for how many buyers are hot and warm. Nobody is named.
 *  - Reactivation requests: the requests waiting on the Reactivation Requests page.
 *  - Company events: the live events of the Events page that start in the next 14 days, today included.
 *  - Contact Inbox: the asking admin's own unread count (InquiryReadState), a count and nothing else: not who
 *    wrote, not what.
 *
 * Left out on purpose: an "unusual" section. The Business Pulse the admin dashboard shows (OwnerPulseService)
 * flags nothing, it only lays today beside yesterday and the 7-day average; deciding what counts as unusual
 * would be a rule made up here, over a 60-day scan of six tables that reads MySQL-only SQL.
 *
 * The company's part is the same for every admin, so it is kept for two minutes and shared; the asking
 * admin's own unread count is worked out for them each time. A section whose source cannot be read (a table a
 * server has not migrated yet, a slow query) says so and does not take the others down with it: a morning
 * check that fails whole because of one number is worse than one with a number missing.
 */
final class TodayService
{
    public const CACHE_KEY = 'mcp:today:v1';

    public const CACHE_SECONDS = 120;

    /** How many days of briefs count as new. */
    public const LEAD_DAYS = 3;

    /** How far ahead an event counts as coming up: today and the days after it, this many in all. */
    public const EVENT_DAYS = 14;

    /** The events named in the answer; the count says how many there are. */
    private const EVENTS_LISTED = 5;

    /** The AI Report numbers this reads. All are "as of now": the days asked for do not change them. */
    private const METRICS = [
        'inquiries.pending_now',
        'audit.pending_review', 'audit.flagged', 'audit.unverified',
        'ats.expiring_30d', 'ats.expired', 'ats.past_expiry',
    ];

    /** The order they are told in: what a client is waiting on first, then the backlog. */
    private const ORDER = [
        'inquiries_pending_approval',
        'inquiries_unanswered',
        'contact_inbox_unread',
        'new_leads',
        'reactivation_requests',
        'audit_re_review',
        'audit_flagged',
        'audit_not_audited',
        'ats',
        'events',
    ];

    public function __construct(
        private readonly MetricService $metrics,
        private readonly UnansweredInquiryService $unanswered,
        private readonly InquiryReadState $inbox,
    ) {}

    /**
     * @return array{as_of: string, sections: list<array<string, mixed>>, how_counted: string}
     */
    public function forAdmin(int $adminUserId): array
    {
        $company = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => $this->company());

        // The one part that is the asking admin's own: what they have not read, which no one else's reading changes.
        $sections = $company['sections'] + [
            'contact_inbox_unread' => $this->section(
                'Contact Inbox messages you have not read yet.',
                McpLinks::adminContactInbox(),
                fn (): array => ['count' => $this->inbox->unreadCount($adminUserId)],
            ),
        ];

        return [
            'as_of' => $company['as_of'],
            'sections' => array_map(fn (string $key): array => ['key' => $key] + $sections[$key], self::ORDER),
            'how_counted' => 'Approval, audit and Authority to Sell are the AI Report\'s own numbers (the ones fh_metric gives); the audit pages behind the links also filter by Authority to Sell status, so a page can list fewer than the report counts. Replies are the Unanswered Inquiries page\'s; leads are the briefs of the last '.self::LEAD_DAYS.' days, today included, on the Buyer & Seller Leads page (only buyers are graded: hot = Priority, warm = Qualified); events are the live company events starting in the next '.self::EVENT_DAYS.' days, today included. The company\'s part was worked out at as_of and is kept for '.(self::CACHE_SECONDS / 60).' minutes, and the AI Report\'s numbers in it for up to '.((int) config('fhone.cache_seconds', 300) / 60).' more, so a count can be that much older than as_of; the Contact Inbox count is yours alone and is read each time. In the replies section, given_the_office_number = the assistant already gave the client the office number and agent_not_on_fh = the listing\'s agent has been away from FH longer than the assistant\'s "inactive after" days. A section that could not be read says so.',
        ];
    }

    /** @return array{as_of: string, sections: array<string, array<string, mixed>>} */
    private function company(): array
    {
        $counts = $this->metricCounts();

        return [
            'as_of' => Carbon::now(ReportRange::TZ)->toIso8601String(),
            'sections' => [
                'inquiries_pending_approval' => $this->section(
                    'Listing inquiries waiting for an admin to approve them, whatever their date.',
                    McpLinks::adminInquiries(),
                    fn (): array => ['count' => $this->number($counts, 'inquiries.pending_now')],
                ),
                'inquiries_unanswered' => $this->section(
                    'Approved listing inquiries nobody on our side has replied to yet.',
                    McpLinks::adminUnansweredInquiries(),
                    fn (): array => $this->waitingForReply(),
                ),
                'new_leads' => $this->section(
                    'Buyer and seller briefs sent in the last '.self::LEAD_DAYS.' days (hot = graded Priority, warm = Qualified; sellers are not graded).',
                    McpLinks::adminBuyerSellerLeads(),
                    fn (): array => $this->newLeads(),
                ),
                'reactivation_requests' => $this->section(
                    'Deactivated agents waiting for an admin to accept or decline their request to be switched back on.',
                    McpLinks::adminReactivationRequests(),
                    // Not the request of someone who has since left Filipino Homes.
                    fn (): array => ['count' => LeftCompany::excludeAgents(ReactivationRequest::query()->where('status', ReactivationRequest::PENDING), 'agent_id')->count()],
                ),
                'audit_re_review' => $this->section(
                    'Listings sent back for another audit review.',
                    McpLinks::adminListingsForReAudit(),
                    fn (): array => ['count' => $this->number($counts, 'audit.pending_review')],
                ),
                'audit_flagged' => $this->section(
                    'Listings an auditor flagged.',
                    McpLinks::adminListingsFlagged(),
                    fn (): array => ['count' => $this->number($counts, 'audit.flagged')],
                ),
                'audit_not_audited' => $this->section(
                    'Listings with no audit result yet.',
                    McpLinks::adminListingsNotAudited(),
                    fn (): array => ['count' => $this->number($counts, 'audit.unverified')],
                ),
                'ats' => $this->section(
                    'Authority to Sell that ends within 30 days, is marked expired, or is past its date and still marked approved.',
                    McpLinks::adminAuthorityToSell(),
                    fn (): array => $this->authorityToSell($counts),
                ),
                'events' => $this->section(
                    'Live company events starting in the next '.self::EVENT_DAYS.' days, today included.',
                    McpLinks::adminEvents(),
                    fn (): array => $this->comingEvents(),
                ),
            ],
        ];
    }

    /**
     * One section: what it means, where to handle it, and what its own part (the closure) counted. A section
     * that cannot be read (the closure throws, or has no count to give) is told as such, with no number: no one
     * is shown a made-up zero. What threw is reported to us.
     *
     * @param  Closure(): array<string, mixed>  $build  `count`, and `detail` or `items` when the section has them
     * @return array<string, mixed>
     */
    private function section(string $meaning, string $link, Closure $build): array
    {
        try {
            $body = $build();
        } catch (Throwable $e) {
            report($e);
            $body = ['count' => null];
        }

        if ($body['count'] === null) {
            return ['count' => null, 'meaning' => $meaning, 'link' => $link, 'note' => 'Could not be read just now.'];
        }

        return ['count' => $body['count'], 'meaning' => $meaning, 'link' => $link] + Arr::except($body, ['count']);
    }

    // ── The AI Report's numbers ─────────────────────────────────────────────

    /**
     * All of them in one go, as the AI Report keeps them. A number that could not be had is missing from the
     * list (number() then has none for the section that wants it) and is reported to us.
     *
     * @return array<string, int|float|null>
     */
    private function metricCounts(): array
    {
        try {
            $batch = $this->metrics->batch(self::METRICS, [], $this->range(), []);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        foreach ($batch['errors'] as $id => $error) {
            report(new RuntimeException("The AI Report would not give {$id}: {$error['message']}"));
        }

        return array_map(fn (array $result): int|float|null => $result['value'], $batch['results']);
    }

    /**
     * The last 30 days, as every other tool asks when no days are given. These numbers are as of now, so the
     * days do not change them; asking for the same days means the AI Report's own cache entry is found.
     */
    private function range(): ReportRange
    {
        $end = ReportRange::today();

        return ReportRange::resolve(Carbon::createFromFormat('!Y-m-d', $end, ReportRange::TZ)->subDays(29)->format('Y-m-d'), $end);
    }

    /**
     * The AI Report's number, or null when it gave none (which was reported where it happened, and which the
     * section that wanted it tells as missing).
     *
     * @param  array<string, int|float|null>  $counts
     */
    private function number(array $counts, string $id): ?int
    {
        return isset($counts[$id]) ? (int) $counts[$id] : null;
    }

    // ── The rest ────────────────────────────────────────────────────────────

    /**
     * The Unanswered Inquiries page's own queue and two of its filters, counted here rather than by its counts(), so that
     * an inquiry for someone who has left Filipino Homes, or on a listing of theirs, is left out (as fh_inquiries does);
     * the page itself still shows them.
     *
     * @return array<string, mixed>
     */
    private function waitingForReply(): array
    {
        $counts = [];

        foreach (['all', 'office_number', 'inactive_agent'] as $filter) {
            $query = $this->unanswered->queue($filter);
            LeftCompany::excludeUsers($query, 'c.agent_user_id');
            LeftCompany::excludeAgents($query, 'l.agent_id');
            $counts[$filter] = (int) $query->count(DB::raw('DISTINCT c.id'));
        }

        return [
            'count' => (int) $counts['all'],
            'detail' => [
                // The assistant already gave the client the office number: they may be calling.
                'given_the_office_number' => (int) $counts['office_number'],
                // The listing's agent has not been on FH for the assistant's "inactive after" days.
                'agent_not_on_fh' => (int) $counts['inactive_agent'],
            ],
        ];
    }

    /**
     * Briefs of the last LEAD_DAYS Manila days (today and the days before it), every one the Buyer & Seller Leads
     * page lists: those on an admin's own link too, but not those sent through the link of someone who has left
     * Filipino Homes (fh_leads leaves them out too). The grade is the page's, for buyers only; names and contact
     * details are not even read.
     *
     * @return array<string, mixed>
     */
    private function newLeads(): array
    {
        $range = ReportRange::between(Carbon::now(ReportRange::TZ)->subDays(self::LEAD_DAYS - 1)->toDateString(), ReportRange::today());
        $within = fn () => LeftCompany::excludeUsers(
            LeftCompany::excludeAgents(ClientBrief::query()->where('created_at', '>=', $range->fromUtc())->where('created_at', '<', $range->toUtc()), 'client_briefs.agent_id'),
            'client_briefs.user_id',
        );

        // The database counts them; only the buyers are read, and a few hundred at a time (the grade needs each one's
        // answers, and a public form that anyone may fill in can have made a great many).
        $kinds = $within()->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind');
        $grades = ['priority' => 0, 'qualified' => 0];

        $within()->where('kind', 'buyer')->select(['id', 'budget', 'profile'])->lazyById(500)->each(function (ClientBrief $brief) use (&$grades): void {
            $grade = Briefs::grade($brief->budget, $brief->profile ?? []);

            if (isset($grades[$grade])) {
                $grades[$grade]++;
            }
        });

        return [
            'count' => (int) $kinds->sum(),
            'detail' => [
                'buyers' => (int) ($kinds['buyer'] ?? 0),
                'sellers' => (int) ($kinds['seller'] ?? 0),
                'hot' => $grades['priority'],
                'warm' => $grades['qualified'],
            ],
        ];
    }

    /**
     * Authority to Sell that needs a look: ending within 30 days, marked expired, or past its date and still
     * marked approved. The three never overlap (a status and a date each), so the section's count is their sum.
     *
     * @param  array<string, int|float|null>  $counts
     * @return array<string, mixed>
     */
    private function authorityToSell(array $counts): array
    {
        $ending = $this->number($counts, 'ats.expiring_30d');
        $expired = $this->number($counts, 'ats.expired');
        $past = $this->number($counts, 'ats.past_expiry');

        // A sum with a number missing would be a smaller number that looks right.
        if ($ending === null || $expired === null || $past === null) {
            return ['count' => null];
        }

        return [
            'count' => $ending + $expired + $past,
            'detail' => [
                'ending_within_30_days' => $ending,
                'marked_expired' => $expired,
                'past_date_still_approved' => $past,
            ],
        ];
    }

    /**
     * The live events that start in the next EVENT_DAYS days, today (Manila) included, soonest first, with the
     * first few named. A hidden one (not shown on the website) is still the admin's to run, so it counts. Not an event
     * hosted by someone who has left Filipino Homes.
     *
     * @return array<string, mixed>
     */
    private function comingEvents(): array
    {
        $from = Carbon::now(ReportRange::TZ)->startOfDay();
        $placement = app(AgentEventPlacement::class);
        $events = LeftCompany::excludeAgents(CompanyEvent::query()->live()->withHost(), 'company_events.agent_id')
            ->where('starts_at', '>=', $from->copy()->utc())
            ->where('starts_at', '<', $from->copy()->addDays(self::EVENT_DAYS)->utc())
            ->orderBy('starts_at')->orderBy('id')
            ->get();

        return [
            'count' => $events->count(),
            'items' => $events->take(self::EVENTS_LISTED)->map(fn (CompanyEvent $event): array => [
                'id' => (int) $event->id,
                'name' => $event->title,
                'starts_at' => EventClock::iso($event, $event->starts_at),
                // Public, and a page shows it: an agent's event whose agent is not active, or who has no page, is not shown.
                'shown_on_website' => (bool) $event->is_public && $placement->reachable($placement->effective($event)),
                'registration_open' => (bool) $event->registration_open,
                // The event's own editor, where the admin runs it.
                'link' => RecordLinks::companyEvent(McpRole::Admin, (int) $event->id, $event->slug === null ? null : (string) $event->slug, (bool) $event->is_public),
            ])->values()->all(),
        ];
    }
}
