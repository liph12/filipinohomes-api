<?php

namespace App\Services\McpMyToday;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\McpTeams;
use App\Mcp\Support\RecordLinks;
use App\Models\ClientBrief;
use App\Models\CompanyEvent;
use App\Services\Events\AgentEventPlacement;
use App\Services\FhOne\MetricService;
use App\Services\Inquiry\UnansweredInquiryService;
use App\Services\McpFind\EventClock;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\Executive\TeamDirectory;
use App\Support\Briefs;
use App\Support\LeftCompany;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * An agent's morning brief, and a team leader's for their team: what is waiting for them today, each thing with how many,
 * what it means and the page where it is handled. It is what the tools my_today and team_today answer with; the
 * queries are here, outside app/Mcp, because the tools hold none (the fence test reads app/Mcp for them).
 *
 * Whose it is, is given by the server and never by an argument: forAgent() is the caller's own account and agent row,
 * forTeam() is a team the caller leads (the tool holds the id to those through TeamLeaderPolicy before it asks). A
 * team's people are the ones the reports credit to it (McpTeams::members), so that a count here and the same count
 * in team_metric are about the same agents. Counts only, and a team's split by member names members and their counts:
 * no client is named and no contact detail is read.
 *
 * Where each number comes from, so that it is the number the agent sees elsewhere and not a second opinion:
 *  - Listings flagged, sent back for re-review or not audited yet, Authority to Sell ending, expired or past its date, and
 *    (for a team) members who have gone quiet: the AI Report's own numbers, asked of MetricService::batch() with the
 *    agent or team filter (the same ask my_metric and team_metric make, so they share what it keeps and match).
 *  - Inquiries waiting for a reply: the Unanswered Inquiries page's own rule (UnansweredInquiryService::queue()), held to
 *    the inquiries assigned to the agent, or to the team's members.
 *  - New leads: the briefs the Buyers & Sellers Links page lists, for the last three days (today included), with the
 *    page's own grade (Briefs::grade) for how many buyers are hot and warm.
 *  - Events: the live company events a person created that start in the next 14 days, today included.
 *
 * It keeps nothing of its own: the AI Report's numbers are kept a few minutes by MetricService, and the rest is read each
 * time (a handful of small, indexed queries for one person or one team), so no person's brief sits in a cache.
 *
 * A section whose source cannot be read (a table a server has not migrated yet, a slow query) says so and does not take
 * the others down with it: a morning brief that fails whole because of one number is worse than one with a number missing.
 */
final class DailyBrief
{
    /** How many days of briefs count as new (the admin's morning check uses the same). */
    public const LEAD_DAYS = 3;

    /** How far ahead an event counts as coming up: today and the days after it, this many in all. */
    public const EVENT_DAYS = 14;

    /** The events named in the answer; the count says how many there are. */
    private const EVENTS_LISTED = 5;

    /** The members named in a section's split; the rest are counted. */
    private const MEMBERS_LISTED = 10;

    /** The AI Report numbers an agent's brief reads. All are "as of now": the days asked for do not change them. */
    private const METRICS = [
        'audit.pending_review', 'audit.flagged', 'audit.unverified',
        'ats.expiring_30d', 'ats.expired', 'ats.past_expiry',
    ];

    /** What a team's brief reads on top: the members who have not opened FH in 30 days (the AI Report's Dormant number), and the two kinds. */
    private const QUIET_METRICS = ['agents.dormant_30d', 'agents.never_used', 'agents.dormant_used'];

    public function __construct(
        private readonly MetricService $metrics,
        private readonly UnansweredInquiryService $unanswered,
    ) {}

    /**
     * The brief of one agent: their own leads, inquiries, listings, Authority to Sell and events.
     *
     * @return array<string, mixed>
     */
    public function forAgent(int $userId, int $agentId): array
    {
        $counts = $this->metricCounts(self::METRICS, ['agent_id' => $agentId]);

        $sections = [
            'new_leads' => $this->section(
                'Buyer and seller briefs sent through your link in the last '.self::LEAD_DAYS.' days (hot = Priority, warm = Qualified).',
                McpLinks::agentLeadsView('buyer'),
                fn (): array => $this->newLeads([$userId], [$agentId], null),
            ),
            'inquiries_waiting' => $this->section(
                'Approved listing inquiries assigned to you that nobody has replied to yet.',
                McpLinks::agentTodayInquiries(),
                fn (): array => $this->waiting([$userId], null),
            ),
            'listings_flagged' => $this->section(
                'Your listings an auditor flagged.',
                McpLinks::agentTodayListings('flagged'),
                fn (): array => ['count' => $this->number($counts, 'audit.flagged')],
            ),
            'listings_sent_back' => $this->section(
                'Your listings sent back for another audit review.',
                McpLinks::agentTodayListings('pending_review'),
                fn (): array => ['count' => $this->number($counts, 'audit.pending_review')],
            ),
            'listings_not_audited' => $this->section(
                'Your listings with no audit result yet.',
                McpLinks::agentTodayListings('unverified'),
                fn (): array => ['count' => $this->number($counts, 'audit.unverified')],
            ),
            'ats' => $this->section(
                'Your Authority to Sell that ends within 30 days, is marked expired, or is past its date and still marked approved.',
                McpLinks::agentTodayAuthorityToSell(),
                fn (): array => $this->authorityToSell($counts),
            ),
            'events' => $this->section(
                'Live company events you made that start in the next '.self::EVENT_DAYS.' days, today included.',
                McpLinks::agentTodayEvents(),
                fn (): array => $this->comingEvents([$userId], true),
            ),
        ];

        return $this->answer('you', $sections, $counts, $this->howCountedForAgent());
    }

    /**
     * The brief of a team the caller leads: the same things for the people the reports credit to it, and how many of them
     * have gone quiet.
     *
     * @return array<string, mixed>
     */
    public function forTeam(int $teamId): array
    {
        $members = $this->members($teamId);
        $userIds = array_values(array_filter(array_column($members, 'user_id')));
        $agentIds = array_keys($members);
        $counts = $this->metricCounts([...self::METRICS, ...self::QUIET_METRICS], ['team_id' => $teamId]);

        $sections = [
            'new_leads' => $this->section(
                'Buyer and seller briefs sent through your members\' links in the last '.self::LEAD_DAYS.' days (hot = Priority, warm = Qualified).',
                McpLinks::agentLeadsView('buyer'),
                fn (): array => $this->newLeads($userIds, $agentIds, $members),
            ),
            'inquiries_waiting' => $this->section(
                'Approved listing inquiries assigned to your members that nobody has replied to yet.',
                McpLinks::teamTodayInquiries(),
                fn (): array => $this->waiting($userIds, $members),
            ),
            'listings_flagged' => $this->section(
                'Your team\'s listings an auditor flagged.',
                McpLinks::teamTodayListings('flagged'),
                fn (): array => ['count' => $this->number($counts, 'audit.flagged')],
            ),
            'listings_sent_back' => $this->section(
                'Your team\'s listings sent back for another audit review.',
                McpLinks::teamTodayListings('pending_review'),
                fn (): array => ['count' => $this->number($counts, 'audit.pending_review')],
            ),
            'listings_not_audited' => $this->section(
                'Your team\'s listings with no audit result yet.',
                McpLinks::teamTodayListings('unverified'),
                fn (): array => ['count' => $this->number($counts, 'audit.unverified')],
            ),
            'ats' => $this->section(
                'Your team\'s Authority to Sell that ends within 30 days, is marked expired, or is past its date and still marked approved.',
                McpLinks::teamTodayAudit(),
                fn (): array => $this->authorityToSell($counts),
            ),
            'events' => $this->section(
                'Live company events your members made that start in the next '.self::EVENT_DAYS.' days, today included.',
                McpLinks::agentTodayEvents(),
                fn (): array => $this->comingEvents($userIds, false),
            ),
            'members_quiet' => $this->section(
                'Members who have not opened Filipino Homes in 30 days.',
                McpLinks::teamTodayMembers(),
                fn (): array => $this->quietMembers($counts),
            ),
        ];

        $team = app(TeamDirectory::class)->name($teamId);

        return $this->answer(
            ['team_id' => $teamId, 'team' => (string) ($team ?? 'Team '.$teamId), 'members' => count($members)],
            $sections,
            $counts,
            $this->howCountedForTeam(),
        );
    }

    /**
     * @param  array<string, mixed>|string  $for
     * @param  array<string, array<string, mixed>>  $sections
     * @param  array<string, array<string, mixed>>  $counts
     * @return array<string, mixed>
     */
    private function answer(array|string $for, array $sections, array $counts, string $howCounted): array
    {
        $stamps = array_values(array_filter(array_column($counts, 'generated_at')));

        return [
            'as_of' => Carbon::now(ReportRange::TZ)->toIso8601String(),
            'for' => $for,
            'sections' => array_map(fn (string $key): array => ['key' => $key] + $sections[$key], array_keys($sections)),
            // The AI Report keeps its numbers a few minutes: the oldest one used, so that a count is never older than this says.
            'report_numbers_as_of' => $stamps === [] ? null : Carbon::parse(min($stamps))->setTimezone(ReportRange::TZ)->toIso8601String(),
            'how_counted' => $howCounted,
        ];
    }

    /**
     * One section: what it means, where to handle it, and what its own part (the closure) counted. A section that cannot
     * be read (the closure throws, or has no count to give) is told as such, with no number: no one is shown a made-up
     * zero. What threw is reported to us.
     *
     * @param  Closure(): array<string, mixed>  $build  `count`, and `detail`, `by_member` or `items` when the section has them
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
     * All of them in one go, as the AI Report keeps them, for the agent or the team. A number that could not be had is
     * missing from the list (number() then has none for the section that wants it) and is reported to us.
     *
     * @param  list<string>  $ids
     * @param  array<string, int>  $filters
     * @return array<string, array<string, mixed>>
     */
    private function metricCounts(array $ids, array $filters): array
    {
        try {
            $batch = $this->metrics->batch($ids, [], $this->range(), $filters);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        foreach ($batch['errors'] as $id => $error) {
            report(new RuntimeException("The AI Report would not give {$id}: {$error['message']}"));
        }

        return $batch['results'];
    }

    /**
     * The last 30 days, as every other tool asks when no days are given. These numbers are as of now, so the days do not
     * change them; asking for the same days means the AI Report's own cache entry (the one my_metric finds) is used.
     */
    private function range(): ReportRange
    {
        $end = ReportRange::today();

        return ReportRange::resolve(Carbon::createFromFormat('!Y-m-d', $end, ReportRange::TZ)->subDays(29)->format('Y-m-d'), $end);
    }

    /**
     * The AI Report's number, or null when it gave none (which was reported where it happened, and which the section that
     * wanted it tells as missing).
     *
     * @param  array<string, array<string, mixed>>  $counts
     */
    private function number(array $counts, string $id): ?int
    {
        return isset($counts[$id]['value']) ? (int) $counts[$id]['value'] : null;
    }

    /**
     * Authority to Sell that needs a look: ending within 30 days, marked expired, or past its date and still marked
     * approved. The three never overlap (a status and a date each), so the section's count is their sum.
     *
     * @param  array<string, array<string, mixed>>  $counts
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
     * A team's members who have not opened FH in 30 days (the AI Report's Dormant number), and of them how many never used
     * it (they need onboarding, not a reminder) and how many did before (the ones to win back).
     *
     * @param  array<string, array<string, mixed>>  $counts
     * @return array<string, mixed>
     */
    private function quietMembers(array $counts): array
    {
        $quiet = $this->number($counts, 'agents.dormant_30d');
        $never = $this->number($counts, 'agents.never_used');
        $before = $this->number($counts, 'agents.dormant_used');

        if ($quiet === null) {
            return ['count' => null];
        }

        return ['count' => $quiet] + ($never === null || $before === null ? [] : ['detail' => ['never_used_fh' => $never, 'used_fh_before' => $before]]);
    }

    // ── A team's people ─────────────────────────────────────────────────────

    /**
     * The agents the reports credit to the team, with their account and name: the people whose numbers make up the team's.
     * Names and ids only. Not a member who has left Filipino Homes: they are not named, and their leads, inquiries and
     * events are not counted.
     *
     * @return array<int, array{user_id: int|null, name: string}> by agent id
     */
    private function members(int $teamId): array
    {
        $ids = McpTeams::members($teamId);

        if ($ids === []) {
            return [];
        }

        $members = [];

        foreach (LeftCompany::excludeAgents(DB::table('agents')->whereIn('id', $ids), 'agents.id')->orderBy('id')->get(['id', 'user_id', 'first_name', 'last_name']) as $agent) {
            $members[(int) $agent->id] = [
                'user_id' => $agent->user_id === null ? null : (int) $agent->user_id,
                'name' => trim(preg_replace('/\s+/', ' ', $agent->first_name.' '.$agent->last_name) ?? '') ?: 'Agent '.$agent->id,
            ];
        }

        return $members;
    }

    /**
     * A section's split by member: the members with something in it, the most first, up to MEMBERS_LISTED; the others are
     * counted, not named.
     *
     * @param  array<int, array<string, mixed>>  $perMember  agent id => the member's own numbers (`count` first)
     * @param  array<int, array{user_id: int|null, name: string}>  $members
     * @return array<string, mixed>
     */
    private function split(array $perMember, array $members): array
    {
        $rows = [];

        foreach ($perMember as $agentId => $numbers) {
            if (($numbers['count'] ?? 0) > 0 && isset($members[$agentId])) {
                $rows[] = [
                    'agent_id' => $agentId,
                    'name' => $members[$agentId]['name'],
                    // The member's page, which a leader has for the people of their team.
                    'link' => RecordLinks::agent(McpRole::TeamLeader, (int) $agentId, null, false, led: true),
                ] + $numbers;
            }
        }

        usort($rows, fn (array $a, array $b): int => [$b['count'], $a['name'], $a['agent_id']] <=> [$a['count'], $b['name'], $b['agent_id']]);

        return [
            'by_member' => array_slice($rows, 0, self::MEMBERS_LISTED),
            'other_members' => max(0, count($rows) - self::MEMBERS_LISTED),
        ];
    }

    // ── New leads ───────────────────────────────────────────────────────────

    /**
     * Briefs of the last LEAD_DAYS Manila days (today and the days before it) that are these people's: through their link
     * by account, or by their agent row, as their Buyers & Sellers Links page has them. The grade is the page's, for buyers
     * only. Nobody is named, and the answers other than the budget are read only to grade; no contact detail is read.
     *
     * @param  list<int>  $userIds
     * @param  list<int>  $agentIds
     * @param  array<int, array{user_id: int|null, name: string}>|null  $members  a team's people, for the split by member
     * @return array<string, mixed>
     */
    private function newLeads(array $userIds, array $agentIds, ?array $members): array
    {
        $range = ReportRange::between(Carbon::now(ReportRange::TZ)->subDays(self::LEAD_DAYS - 1)->toDateString(), ReportRange::today());
        $within = fn (string $kind) => ClientBrief::query()
            ->where('created_at', '>=', $range->fromUtc())
            ->where('created_at', '<', $range->toUtc())
            ->where('kind', $kind)
            ->where(function ($own) use ($userIds, $agentIds): void {
                $own->whereIn('user_id', $userIds)->orWhereIn('agent_id', $agentIds);
            });

        $userToAgent = [];

        foreach ($members ?? [] as $agentId => $member) {
            if ($member['user_id'] !== null) {
                $userToAgent[$member['user_id']] = $agentId;
            }
        }

        // Whose it is, for the split: their agent row, else the account of the link.
        $memberOf = fn (ClientBrief $brief): ?int => $brief->agent_id !== null && isset($members[(int) $brief->agent_id])
            ? (int) $brief->agent_id
            : ($brief->user_id !== null ? ($userToAgent[(int) $brief->user_id] ?? null) : null);

        $buyers = 0;
        $sellers = 0;
        $hot = 0;
        $warm = 0;
        $perMember = [];

        // Only the buyers are read for their answers, and a few hundred at a time (the grade needs each one's).
        $within('buyer')->select(['id', 'budget', 'profile', 'user_id', 'agent_id'])->lazyById(500)->each(function (ClientBrief $brief) use (&$buyers, &$hot, &$warm, &$perMember, $memberOf): void {
            $buyers++;
            $grade = Briefs::grade($brief->budget, is_array($brief->profile) ? $brief->profile : []);
            $hot += $grade === 'priority' ? 1 : 0;
            $warm += $grade === 'qualified' ? 1 : 0;

            if (($owner = $memberOf($brief)) !== null) {
                $perMember[$owner]['count'] = ($perMember[$owner]['count'] ?? 0) + 1;
                $perMember[$owner]['hot'] = ($perMember[$owner]['hot'] ?? 0) + ($grade === 'priority' ? 1 : 0);
            }
        });

        $within('seller')->select(['id', 'user_id', 'agent_id'])->lazyById(500)->each(function (ClientBrief $brief) use (&$sellers, &$perMember, $memberOf): void {
            $sellers++;

            if (($owner = $memberOf($brief)) !== null) {
                $perMember[$owner]['count'] = ($perMember[$owner]['count'] ?? 0) + 1;
            }
        });

        return [
            'count' => $buyers + $sellers,
            'detail' => ['buyers' => $buyers, 'sellers' => $sellers, 'hot' => $hot, 'warm' => $warm],
        ] + ($members === null ? [] : $this->split($perMember, $members));
    }

    // ── Inquiries ───────────────────────────────────────────────────────────

    /**
     * Approved listing inquiries assigned to these people that nobody on our side has replied to: the Unanswered
     * Inquiries page's own queue (an automatic message is not a reply), held to the conversations assigned to them.
     *
     * @param  list<int>  $userIds
     * @param  array<int, array{user_id: int|null, name: string}>|null  $members
     * @return array<string, mixed>
     */
    private function waiting(array $userIds, ?array $members): array
    {
        $queue = fn () => $this->unanswered->queue('all')->whereIn('c.agent_user_id', $userIds);

        $count = (int) $queue()->count(DB::raw('DISTINCT c.id'));

        if ($members === null || $count === 0) {
            return ['count' => $count] + ($members === null ? [] : $this->split([], $members));
        }

        $userToAgent = [];

        foreach ($members as $agentId => $member) {
            if ($member['user_id'] !== null) {
                $userToAgent[$member['user_id']] = $agentId;
            }
        }

        $perMember = [];

        foreach ($queue()->select(DB::raw('c.agent_user_id as owner_user_id'), DB::raw('count(distinct c.id) as n'))->groupBy('c.agent_user_id')->get() as $row) {
            if (isset($userToAgent[(int) $row->owner_user_id])) {
                $perMember[$userToAgent[(int) $row->owner_user_id]] = ['count' => (int) $row->n];
            }
        }

        return ['count' => $count] + $this->split($perMember, $members);
    }

    // ── Events ──────────────────────────────────────────────────────────────

    /**
     * The live events these people created that start in the next EVENT_DAYS days, today (Manila) included, soonest first,
     * with the first few named. A hidden one (not shown on the website) is still theirs to run, so it counts. Only the
     * events a person made are theirs to manage (the dashboard's Events page lists no one else's), so only those are counted.
     *
     * @param  list<int>  $userIds
     * @param  bool  $own  whether they are the caller's own, which they can open
     * @return array<string, mixed>
     */
    private function comingEvents(array $userIds, bool $own): array
    {
        $from = Carbon::now(ReportRange::TZ)->startOfDay();
        $placement = app(AgentEventPlacement::class);
        $events = CompanyEvent::query()->live()->withHost()
            ->whereIn('created_by', $userIds)
            // A leader sees the events of their members that the website shows, as anyone does; one that is not public yet is its creator's.
            ->when(! $own, fn ($query) => $query->where('is_public', true))
            ->where('starts_at', '>=', $from->copy()->utc())
            ->where('starts_at', '<', $from->copy()->addDays(self::EVENT_DAYS)->utc())
            ->orderBy('starts_at')->orderBy('id')
            ->get()
            // A member's event that no page shows (its agent is not active, or it is only on a page that is not there) is not one the public can see.
            ->when(! $own, fn ($found) => $found->filter(fn (CompanyEvent $event): bool => $placement->reachable($placement->effective($event)))->values());

        return [
            'count' => $events->count(),
            'items' => $events->take(self::EVENTS_LISTED)->map(fn (CompanyEvent $event): array => [
                'id' => (int) $event->id,
                'name' => $event->title,
                'starts_at' => EventClock::iso($event, $event->starts_at),
                'shown_on_website' => (bool) $event->is_public && $placement->reachable($placement->effective($event)),
                'registration_open' => (bool) $event->registration_open,
                // The person's own event opens in its editor; a member's, which is listed only once it is public, on its public page, at the address where it is shown.
                'link' => RecordLinks::companyEvent($own ? McpRole::Agent : McpRole::TeamLeader, (int) $event->id, $event->slug === null ? null : (string) $event->slug, (bool) $event->is_public, $own, $placement->effective($event)),
            ])->values()->all(),
        ];
    }

    // ── What it says about itself ───────────────────────────────────────────

    private function minutes(): int
    {
        return (int) round(max(0, (int) config('fhone.cache_seconds', 300)) / 60);
    }

    private function howCountedForAgent(): string
    {
        return 'Your own work, in the order to do it. Leads are the briefs sent through your Buyers & Sellers Link in the last '.self::LEAD_DAYS.' days, today included (Manila days), as your Buyers & Sellers Links page lists them; only buyers are graded (hot = Priority, warm = Qualified). '
            .'Replies are the Unanswered Inquiries rule applied to your own: approved listing inquiries assigned to you that nobody on our side has replied to (an automatic message is not a reply); direct messages to you are not in it, and one you moved to the trash still counts here (my_inbox leaves it out). '
            .'Flagged, sent back and not audited, and Authority to Sell, are the AI Report\'s own numbers for your listings (the ones my_metric gives): every listing of yours in that state that the report counts (For Sale, For Rent and Foreclosed: Assume Balance listings are not in it, so my_listings can show more), while the My Listings page behind a link lists what its own filters show. '
            .'Events are the live company events you made that start in the next '.self::EVENT_DAYS.' days, today included. '
            .'Leads, replies and events are read when you ask (as_of); the AI Report\'s numbers are kept up to '.$this->minutes().' minutes by the report, so those counts can be that much older than as_of (report_numbers_as_of is the oldest one used). A section that could not be read says so.';
    }

    private function howCountedForTeam(): string
    {
        return 'Your team\'s work: the agents the AI Report credits to the team (an agent in two teams is counted in the lower-numbered one), you included. Leads are the briefs sent through their Buyers & Sellers Links in the last '.self::LEAD_DAYS.' days, today included (Manila days); only buyers are graded (hot = Priority, warm = Qualified). The link opens your own leads page: a member\'s leads are theirs to open; the links to a team\'s inquiries, listings, audit and members open the first team you lead. '
            .'Replies are the Unanswered Inquiries rule applied to the team: approved listing inquiries assigned to a member that nobody on our side has replied to (an automatic message is not a reply); direct messages are not in it. '
            .'Flagged, sent back and not audited, Authority to Sell, and quiet members are the AI Report\'s own numbers for the team (the ones team_metric gives); team_metric_breakdown splits any of them by member. Quiet is the AI Report\'s Dormant number: a member who has not opened Filipino Homes in 30 days; of them, never_used_fh never did anything on FH and used_fh_before did. '
            .'Events are the live company events your members made that start in the next '.self::EVENT_DAYS.' days, today included; your own events page lists only the ones you made. '
            .'The split by member shows up to '.self::MEMBERS_LISTED.' members with something in the section, the most first, and counts the others. '
            .'Leads, replies and events are read when you ask (as_of); the AI Report\'s numbers are kept up to '.$this->minutes().' minutes by the report, so those counts can be that much older than as_of (report_numbers_as_of is the oldest one used). A section that could not be read says so.';
    }
}
