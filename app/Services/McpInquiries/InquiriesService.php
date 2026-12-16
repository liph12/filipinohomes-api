<?php

namespace App\Services\McpInquiries;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Services\Inquiry\InquiryAiReplyService;
use App\Services\Inquiry\UnansweredInquiryService;
use App\Services\Reports\Digest\InquiryDaySummary;
use App\Services\Reports\Executive\ReportContext;
use App\Services\Reports\Executive\ReportQueries;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\Executive\TeamDirectory;
use App\Support\LeftCompany;
use App\Support\OfficeRegionMap;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The listing-inquiry queues an admin works from, and one inquiry's thread, as the admin tool fh_inquiries answers
 * them. Kept here, outside app/Mcp, because they are queries and the tools hold none (the fence test reads app/Mcp
 * for them).
 *
 * Two queues, by the rules the website's own pages use:
 *  - pending_approval: the inquiries the AI Report counts as "Pending approval now" (ReportQueries::pendingInquiries():
 *    the inquiry's latest conversation is still pending, from a client account, on a listing in the standard
 *    categories), so the number here is the one fh_today and fh_metric give.
 *  - unanswered: the Unanswered Inquiries page's own queue (UnansweredInquiryService::queue(): accepted, and nobody
 *    on our side has written a message that is not automatic).
 * Both reuse those queries and choose their own columns: the page's reader selects the contact details of the client
 * and the agent, which an answer for an AI must never have in memory, so nothing is selected and then filtered out.
 *
 * What an answer holds, per inquiry: the listing, the agent, the client's NAME, when it was sent and how long it
 * has waited, its status and flags, a contact block that says only what is on file (never the details), and links
 * to the thread and the page. Never the text of a message in a queue (the thread, which is the InboxReader's, has
 * it fenced), and never a photo or an avatar.
 *
 * People who have left Filipino Homes (LeftCompany) are not in either queue: an inquiry whose agent left, or on a
 * listing of someone who left, is not listed or counted (here, not in UnansweredInquiryService, whose page still
 * shows those clients), their agent id is refused like an unknown one, and a client who has since left is not named.
 *
 * Indexes the filters use (the chats and messages tables are large): the status of a conversation drives both
 * queues (conversations.status), a listing narrows through chats(type, type_id), an agent through
 * conversations.agent_user_id, and the replies and the client's messages are looked up by messages.conversation_id,
 * for the page's few conversations at once. Nothing is a leading-wildcard LIKE, and nothing is looked up per row.
 */
final class InquiriesService
{
    public const QUEUES = ['pending_approval', 'unanswered'];

    public const DEFAULT_QUEUE = 'unanswered';

    public const MAX_DAYS = 366;

    /** The name a client who has since left Filipino Homes is given: nothing that says who they were. */
    public const FORMER_MEMBER = 'Former member';

    public function __construct(
        private readonly ReportQueries $reports,
        private readonly UnansweredInquiryService $unanswered,
        private readonly InquiryFacts $facts,
        private readonly InboxReader $inbox,
    ) {}

    /**
     * @param  array<string, mixed>  $input  the validated arguments
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException for an agent or an inquiry that does not exist
     */
    public function answer(array $input): array
    {
        if (isset($input['chat_id'])) {
            return $this->inbox->thread((int) $input['chat_id']);
        }

        $queue = (string) ($input['queue'] ?? self::DEFAULT_QUEUE);

        if (! in_array($queue, self::QUEUES, true)) {
            throw new InvalidArgumentException('queue has to be one of: '.implode(', ', self::QUEUES).'.');
        }

        $days = isset($input['days']) ? (int) $input['days'] : null;

        if ($days !== null && ($days < 1 || $days > self::MAX_DAYS)) {
            throw new InvalidArgumentException('days has to be between 1 and '.self::MAX_DAYS.'.');
        }

        [$page, $perPage] = McpPage::of($input);

        $region = isset($input['region']) ? (string) $input['region'] : null;

        if ($region !== null && ! in_array($region, [...OfficeRegionMap::REGIONS, 'unassigned'], true)) {
            throw new InvalidArgumentException('region has to be one of: '.implode(', ', [...OfficeRegionMap::REGIONS, 'unassigned']).'.');
        }

        $filters = [
            'region' => $region,
            'from' => $days === null ? null : ReportRange::between(Carbon::now(ReportRange::TZ)->subDays($days - 1)->toDateString(), ReportRange::today())->fromUtc(),
            'agent_user_id' => isset($input['agent_id']) ? $this->agentUserId((int) $input['agent_id']) : null,
            'listing_id' => isset($input['listing_id']) ? (int) $input['listing_id'] : null,
        ];

        $answer = $queue === 'pending_approval'
            ? $this->pending($filters, $page, $perPage)
            : $this->unansweredQueue($filters, $page, $perPage);

        return [
            'queue' => $queue,
            'meaning' => $answer['meaning'],
            'order' => $answer['order'],
            'filters' => array_filter([
                'days' => $days,
                'agent_id' => isset($input['agent_id']) ? (int) $input['agent_id'] : null,
                'listing_id' => $filters['listing_id'],
                'region' => $region,
            ], fn (mixed $value): bool => $value !== null),
            'count' => count($answer['rows']),
            'paging' => McpPage::meta($answer['total'], $page, $perPage),
        ] + $answer['extra'] + [
            'rows' => $answer['rows'],
            'links' => ['queue_page' => $answer['page_link']],
            'note' => $answer['note'],
        ];
    }

    /** The user behind an agent id: the conversations name the agent by their account. */
    private function agentUserId(int $agentId): int
    {
        $row = DB::table('agents')->where('id', $agentId)->first(['user_id']);

        // Someone who has left Filipino Homes is answered like an agent that does not exist.
        if ($row === null || LeftCompany::isLeftAgentId($agentId)) {
            throw new InvalidArgumentException('No agent has that id.');
        }

        // An agent row with no account has no inquiries: 0 matches nothing.
        return (int) $row->user_id;
    }

    // ── Waiting for approval ────────────────────────────────────────────────

    /**
     * @param  array{region: string|null, from: string|null, agent_user_id: int|null, listing_id: int|null}  $filters
     * @return array<string, mixed>
     */
    private function pending(array $filters, int $page, int $perPage): array
    {
        $regionSql = self::regionSql('pcv.agent_user_id', 'listings.agent_id');

        $base = function (bool $withRegion = true) use ($filters, $regionSql): Builder {
            $query = $this->reports->pendingInquiries();

            // Not an inquiry for someone who has left Filipino Homes, or on a listing of theirs.
            LeftCompany::excludeUsers($query, 'pcv.agent_user_id');
            LeftCompany::excludeAgents($query, 'listings.agent_id');

            if ($filters['from'] !== null) {
                $query->where('pcv.created_at', '>=', $filters['from']);
            }

            if ($filters['agent_user_id'] !== null) {
                $query->where('pcv.agent_user_id', $filters['agent_user_id']);
            }

            if ($filters['listing_id'] !== null) {
                $query->where('listings.id', $filters['listing_id']);
            }

            if ($withRegion && $filters['region'] !== null) {
                self::whereRegion($query, $filters['region'], $regionSql);
            }

            return $query;
        };

        $total = (int) $base()->count(DB::raw('DISTINCT chats.id'));

        $rows = $total === 0 ? [] : $base()
            ->leftJoin('users as cau', 'cau.id', '=', 'pcv.agent_user_id')
            ->leftJoin('agents as cag', fn ($join) => $join->on('cag.user_id', '=', 'pcv.agent_user_id')->whereNull('cag.deleted_at'))
            ->leftJoin('agents as clag', fn ($join) => $join->on('clag.user_id', '=', 'chats.user_id')->whereNull('clag.deleted_at'))
            ->select([
                'chats.id as chat_id', 'pcv.id as conversation_id', 'pcv.status as status',
                'pcv.created_at as sent_at', DB::raw('NULL as approved_at'),
                'pcv.agent_user_id as agent_user_id',
                'listings.id as listing_id', 'listings.name as listing_name', 'listings.slug as listing_slug', 'listings.code as listing_code', DB::raw('0 as listing_removed'),
                // Whether the website lists it: the listing's visibility and its own agent's state (the report's chain joins the owner).
                'listings.visibility as listing_visibility', 'owner.status as listing_agent_status', 'owner.deleted_at as listing_agent_deleted_at',
                'chats.user_id as client_user_id', 'inq.name as client_name', 'clag.first_name as client_first', 'clag.last_name as client_last', 'inq_role.name as client_role',
                'cag.id as agent_id', 'cag.first_name as agent_first', 'cag.last_name as agent_last', 'cau.name as agent_account_name', 'cag.status as agent_status',
                DB::raw("{$regionSql} as holder_region"),
                DB::raw('NULL as office_number_at'), DB::raw('NULL as office_number_source'),
                ...InquiryFacts::onFileColumns('inq', 'clag', 'client'),
            ])
            // The longest wait first: this is a queue to work through from the front.
            ->orderBy('pcv.created_at')->orderBy('pcv.id')
            ->forPage($page, $perPage)
            ->get()->all();

        return [
            'meaning' => 'Listing inquiries a client has sent that are still pending: each waits for an admin (or the team leader of the agent it is for) to accept or reject it, and only an accepted inquiry reaches its agent. Counted as the AI Report counts "Pending approval now": whatever the date, from client accounts, on listings in the standard categories (For Sale, For Rent, Foreclosed), so the total is the one fh_today and fh_metric give.',
            'order' => 'The longest waiting first.',
            'total' => $total,
            'rows' => $this->rows($rows, 'pending_approval'),
            'extra' => ['by_region' => $this->byRegion($base(false), 'chats.id', $regionSql)],
            'page_link' => McpLinks::adminInquiries(),
            'note' => 'An admin accepts or rejects these on the Listing Inquiries page (links.queue_page); nothing here can. "sent_at" is when the client sent it, and "waiting" counts from then. Open links.thread on a row to read the thread, where an admin also sees how to reach the client.',
        ];
    }

    // ── Approved, and nobody has answered ───────────────────────────────────

    /**
     * @param  array{region: string|null, from: string|null, agent_user_id: int|null, listing_id: int|null}  $filters
     * @return array<string, mixed>
     */
    private function unansweredQueue(array $filters, int $page, int $perPage): array
    {
        $regionSql = self::regionSql('c.agent_user_id', 'l.agent_id');

        $base = function (string $filter = 'all', bool $withRegion = true) use ($filters, $regionSql): Builder {
            $query = $this->unanswered->queue($filter);

            // Not an inquiry for someone who has left Filipino Homes, or on a listing of theirs. Done here and not in
            // UnansweredInquiryService: the website's Unanswered Inquiries page still shows these clients.
            LeftCompany::excludeUsers($query, 'c.agent_user_id');
            LeftCompany::excludeAgents($query, 'l.agent_id');

            if ($filters['from'] !== null) {
                $query->where('c.created_at', '>=', $filters['from']);
            }

            if ($filters['agent_user_id'] !== null) {
                $query->where('c.agent_user_id', $filters['agent_user_id']);
            }

            if ($filters['listing_id'] !== null) {
                $query->where('ch.type_id', $filters['listing_id']);
            }

            if ($withRegion && $filters['region'] !== null) {
                self::whereRegion($query, $filters['region'], $regionSql);
            }

            return $query;
        };

        $count = fn (string $filter): int => (int) $base($filter)->count(DB::raw('DISTINCT c.id'));
        $total = $count('all');

        $rows = $total === 0 ? [] : $base()
            ->leftJoin('agents as a', fn ($join) => $join->on('a.user_id', '=', 'c.agent_user_id')->whereNull('a.deleted_at'))
            ->leftJoin('agents as ca', fn ($join) => $join->on('ca.user_id', '=', 'ch.user_id')->whereNull('ca.deleted_at'))
            ->leftJoin('roles as cr', 'cr.id', '=', 'cu.role_id')
            // The listing's own agent, whose state decides with its visibility whether the website lists it.
            ->leftJoin('agents as lo', 'lo.id', '=', 'l.agent_id')
            ->select([
                'ch.id as chat_id', 'c.id as conversation_id', 'c.status as status',
                'c.created_at as sent_at', 'c.reviewed_at as approved_at',
                'c.agent_user_id as agent_user_id',
                'l.id as listing_id', 'l.name as listing_name', 'l.slug as listing_slug', 'l.code as listing_code',
                DB::raw('CASE WHEN l.deleted_at IS NULL THEN 0 ELSE 1 END as listing_removed'),
                'l.visibility as listing_visibility', 'lo.status as listing_agent_status', 'lo.deleted_at as listing_agent_deleted_at',
                'ch.user_id as client_user_id', 'cu.name as client_name', 'ca.first_name as client_first', 'ca.last_name as client_last', 'cr.name as client_role',
                'a.id as agent_id', 'a.first_name as agent_first', 'a.last_name as agent_last', 'au.name as agent_account_name', 'a.status as agent_status',
                DB::raw("{$regionSql} as holder_region"),
                'esc.created_at as office_number_at', 'esc.source as office_number_source',
                ...InquiryFacts::onFileColumns('cu', 'ca', 'client'),
            ])
            // The page's own order: the most recently approved first. The days argument narrows it.
            ->orderByDesc('c.reviewed_at')->orderByDesc('c.id')
            ->forPage($page, $perPage)
            ->get()->all();

        return [
            'meaning' => 'Approved listing inquiries that nobody on our side has answered: no message in the thread from the agent, a team leader or an admin (the assistant\'s automatic messages do not count, and neither do calls, texts or WhatsApp unless the agent marked the inquiry as contacted, so a client may have been reached outside the chat). It is the Unanswered Inquiries page\'s own queue.',
            'order' => 'The most recently approved first, as the page lists them; days narrows to the recent ones.',
            'total' => $total,
            'rows' => $this->rows($rows, 'unanswered'),
            'extra' => ['of_which' => [
                'given_the_office_number' => $total === 0 ? 0 : $count('office_number'),
                'agent_not_on_fh' => $total === 0 ? 0 : $count('inactive_agent'),
            ], 'by_region' => $this->byRegion($base('all', false), 'c.id', $regionSql)],
            'page_link' => McpLinks::adminUnansweredInquiries(),
            'note' => 'of_which counts, within the same filters, the inquiries where the assistant already gave the client the office number (given_the_office_number: they may be calling) and those whose agent has not logged in or been active on FH for the assistant\'s "inactive after" '.$this->facts->inactiveDays().' days (agent_not_on_fh). "waiting" counts from when the inquiry was approved, as the page does. Open links.thread on a row to read the thread, where an admin also sees how to reach the client.',
        ];
    }

    // ── By region ───────────────────────────────────────────────────────────

    /**
     * The office region of whoever an inquiry belongs to, in SQL: the agent it was given to, or, while nobody has been given it
     * (it still waits for approval), the agent who owns the listing: the rule of the daily inquiry summary (InquiryDaySummary), so
     * the two answer alike. The agent's own row, the oldest that is not removed.
     */
    private static function regionSql(string $agentUserColumn, string $listingAgentColumn): string
    {
        return "(CASE WHEN {$agentUserColumn} IS NOT NULL"
            ." THEN (SELECT hr.region FROM agents hr WHERE hr.user_id = {$agentUserColumn} AND hr.deleted_at IS NULL ORDER BY hr.id LIMIT 1)"
            ." ELSE (SELECT ho.region FROM agents ho WHERE ho.id = {$listingAgentColumn}) END)";
    }

    /** Only the inquiries of one office region (or `unassigned`: a region that is missing or not one of the map's), as the AI Report reads a region. */
    private static function whereRegion(Builder $query, string $region, string $regionSql): void
    {
        if ($region === 'unassigned') {
            $marks = implode(',', array_fill(0, count(OfficeRegionMap::REGIONS), '?'));
            $query->whereRaw("({$regionSql} IS NULL OR LOWER(RTRIM({$regionSql})) NOT IN ({$marks}))", OfficeRegionMap::REGIONS);

            return;
        }

        $query->whereRaw("LOWER(RTRIM({$regionSql})) = ?", [$region]);
    }

    /**
     * How the queue (with every filter but the region) divides by region, most first, so one answer shows where the inquiries are.
     *
     * @return list<array{region: string, label: string, count: int}>
     */
    private function byRegion(Builder $query, string $idColumn, string $regionSql): array
    {
        $counts = [];

        // The region is worked out per inquiry first and counted after: MySQL (only_full_group_by) does not take a grouping on a
        // subquery that reads the row. Distinct, because a join (the assistant's escalations) can repeat an inquiry.
        $each = $query->select(DB::raw("{$regionSql} as r"), DB::raw("{$idColumn} as cid"))->distinct();

        foreach (DB::query()->fromSub($each, 'q')->select('q.r', DB::raw('COUNT(*) as n'))->groupBy('q.r')->get() as $row) {
            $key = ReportContext::officeOf($row->r === null ? null : (string) $row->r);
            $counts[$key] = ($counts[$key] ?? 0) + (int) $row->n;
        }

        $rows = array_map(fn (string $key): array => ['region' => $key, 'label' => InquiryDaySummary::labelOf($key), 'count' => $counts[$key]], array_keys($counts));
        usort($rows, fn (array $a, array $b): int => [$b['count'], $a['label']] <=> [$a['count'], $b['label']]);

        return $rows;
    }

    // ── One row ─────────────────────────────────────────────────────────────

    /**
     * @param  list<object>  $found
     * @return list<array<string, mixed>>
     */
    private function rows(array $found, string $queue): array
    {
        if ($found === []) {
            return [];
        }

        $heard = $this->clientMessages(array_map(fn (object $row): int => (int) $row->conversation_id, $found));
        $away = $queue === 'unanswered' ? $this->facts->away(array_map(fn (object $row): int => (int) $row->agent_user_id, $found)) : [];
        $pageLink = $queue === 'unanswered' ? McpLinks::adminUnansweredInquiries() : McpLinks::adminInquiries();
        $leftClients = $this->leftUsers(array_map(fn (object $row): ?int => $row->client_user_id === null ? null : (int) $row->client_user_id, $found));
        $teams = app(TeamDirectory::class);

        return array_map(function (object $row) use ($heard, $away, $queue, $pageLink, $leftClients, $teams): array {
            $clientLeft = $row->client_user_id !== null && isset($leftClients[(int) $row->client_user_id]);

            // Waiting counts from the approval for an approved inquiry (as the page does), from the sending otherwise.
            $since = $row->approved_at ?? $row->sent_at;
            $minutes = InquiryFacts::minutesSince($since);
            $said = $heard[(int) $row->conversation_id] ?? null;
            $slug = (string) ($row->listing_slug ?? '');
            // The row's own link: the inquiry's thread.
            $thread = RecordLinks::thread($slug === '' ? null : $slug, (int) $row->chat_id);

            $flags = $queue === 'unanswered' ? [
                'given_the_office_number' => $row->office_number_at !== null,
                'office_number_given_at' => InquiryFacts::manila($row->office_number_at),
                'office_number_reason' => $row->office_number_at === null ? null : ($row->office_number_source === InquiryAiReplyService::SOURCE_INACTIVE_AGENT ? 'agent_inactive' : 'waited'),
                'agent_not_on_fh' => isset($away[(int) $row->agent_user_id]),
            ] : [];

            return [
                'chat_id' => (int) $row->chat_id,
                'status' => (string) $row->status,
                'listing' => $row->listing_id === null ? null : [
                    'id' => (int) $row->listing_id,
                    'name' => $row->listing_name === null ? null : mb_substr((string) $row->listing_name, 0, 160),
                    'code' => $row->listing_code,
                    // Its public page while the website lists it, else the admin's read view of it; a removed listing has no page.
                    'link' => (bool) $row->listing_removed ? null : RecordLinks::listing(
                        McpRole::Admin,
                        (int) $row->listing_id,
                        $slug,
                        RecordLinks::onWebsite($row->listing_visibility, $row->listing_agent_status, $row->listing_agent_deleted_at),
                    ),
                    'removed' => (bool) $row->listing_removed,
                ],
                'agent' => [
                    'id' => $row->agent_id === null ? null : (int) $row->agent_id,
                    'name' => InquiryFacts::name($row->agent_first, $row->agent_last, $row->agent_account_name),
                    'status' => $row->agent_status,
                    'team' => $row->agent_id === null ? null : $teams->name($teams->teamOf((int) $row->agent_id)),
                    'link' => $row->agent_id === null ? null : RecordLinks::agent(McpRole::Admin, (int) $row->agent_id, null, false),
                ],
                // The office region the inquiry counts in: its agent's, else the listing owner's (the by-region summary's rule).
                'region' => InquiryDaySummary::labelOf(ReportContext::officeOf($row->holder_region === null ? null : (string) $row->holder_region)),
                // Someone who asked and has since left Filipino Homes is not named.
                'client' => $clientLeft ? ['name' => self::FORMER_MEMBER, 'role' => null] : [
                    // A client by their account's name; an agent or an admin who asked, by the name on their profile.
                    // A client's account name is whatever they typed when they signed up, so it is boxed like the rest of what they wrote.
                    'name' => $row->client_role === 'client'
                        ? ClientText::fence(InquiryFacts::name(null, null, $row->client_name), 80)
                        : InquiryFacts::name($row->client_first, $row->client_last, $row->client_name),
                    'role' => $row->client_role,
                ],
                'contact' => InquiryFacts::contact($row, 'client'),
                'sent_at' => InquiryFacts::manila($row->sent_at),
                'approved_at' => InquiryFacts::manila($row->approved_at),
                'waiting' => [
                    'since' => $row->approved_at !== null ? 'approved' : 'sent',
                    'minutes' => $minutes,
                    'text' => $minutes === null ? null : InquiryFacts::waited($minutes),
                ],
                'client_messages' => [
                    'count' => $said['count'] ?? 0,
                    'last_at' => InquiryFacts::manila($said['last_at'] ?? null),
                ],
                'flags' => $flags,
                'link' => $thread,
                'links' => [
                    'thread' => $thread,
                    'queue_page' => $pageLink,
                ],
            ];
        }, $found);
    }

    /**
     * Which of these accounts belong to someone who has left Filipino Homes, as a set (user id => true).
     *
     * @param  list<int|null>  $userIds
     * @return array<int, true>
     */
    private function leftUsers(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, fn (?int $id): bool => $id !== null)));

        return $userIds === [] ? [] : array_fill_keys(
            LeftCompany::userIds()->whereIn('lu_a.user_id', $userIds)->pluck('user_id')->map(fn ($id): int => (int) $id)->all(),
            true,
        );
    }

    /**
     * How many messages the client wrote in each of these conversations and when the last was: one grouped read for
     * the page, by messages.conversation_id. Counts and a time; the text is not read.
     *
     * @param  list<int>  $conversationIds
     * @return array<int, array{count: int, last_at: string|null}>
     */
    private function clientMessages(array $conversationIds): array
    {
        $out = [];

        $found = DB::table('messages as m')
            ->join('conversations as cv', 'cv.id', '=', 'm.conversation_id')
            ->join('chats as cc', 'cc.id', '=', 'cv.chat_id')
            ->whereIn('m.conversation_id', $conversationIds)
            ->whereColumn('m.user_id', 'cc.user_id')
            ->where('m.automated', false)
            ->whereIn('m.status', ['active', 'updated'])
            ->groupBy('m.conversation_id')
            ->get(['m.conversation_id', DB::raw('COUNT(*) as n'), DB::raw('MAX(m.created_at) as last_at')]);

        foreach ($found as $row) {
            $out[(int) $row->conversation_id] = ['count' => (int) $row->n, 'last_at' => $row->last_at === null ? null : (string) $row->last_at];
        }

        return $out;
    }
}
