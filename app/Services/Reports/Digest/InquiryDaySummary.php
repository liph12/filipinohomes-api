<?php

namespace App\Services\Reports\Digest;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpOutput;
use App\Mcp\Support\RecordLinks;
use App\Services\McpInquiries\InquiryFacts;
use App\Services\Reports\Executive\ReportContext;
use App\Services\Reports\Executive\ReportRange;
use App\Support\LeftCompany;
use App\Support\OfficeRegionMap;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The listing inquiries of one Manila day, by office region or for one team: what the daily summary emails say and what the admin
 * tool fh_inquiry_summary answers, so that the two cannot disagree.
 *
 * An inquiry is a listing chat's conversation started on that Manila day, the same thing the daily report of
 * InquiryDigestService counts (so a secretary's email and that report agree): any category (Assume Balance included), any
 * sender, and a client who asks again about an old listing opens a new conversation that counts again. It is not the AI
 * Report's lens (a client's first inquiry about a standard-category listing), so these figures can be higher than the report's.
 *
 * An inquiry belongs to the agent it was given to (conversations.agent_user_id) or, while nobody has been given it yet (it
 * still waits for approval), to the agent who owns the listing; its region is that agent's office region as the AI Report
 * groups it (ReportContext::officeOf: a region that is missing or not one of the 13 is `unassigned`).
 *
 *   received         every inquiry of the day
 *   pending_approval its conversation still waits for a moderator
 *   rejected         a moderator turned it down
 *   reached_agent    accepted and handed to the agent: answered, not answered or closed
 *   answered         a person on our side (not the client, not the assistant) has written in it
 *   not_answered     reached the agent, and no person has
 *   closed           closed with no answer
 *
 * A client is shown by the name on their account (a name that holds a link, markup or a number is shown as "A client"), never by
 * a phone number or an email address: none is selected. The names of agents and the titles of listings are read with plain
 * queries (no model), so nothing here can write.
 *
 * People who have left FH (LeftCompany) are in none of it: an inquiry on a listing whose owner left, or given to an agent who
 * left, is left out of every total, agent, listing and line.
 */
final class InquiryDaySummary
{
    /** The inquiries listed one by one for a region; the rest are counted. */
    public const LISTED_INQUIRIES = 40;

    public const LISTED_AGENTS = 15;

    public const LISTED_LISTINGS = 5;

    /** The agents listed for a region over a period (the daily email lists LISTED_AGENTS). */
    public const LISTED_AGENTS_RANGE = 50;

    /** The longest period one question may cover, in days. */
    public const MAX_RANGE_DAYS = 92;

    /**
     * One day's inquiries, read once: pass this to forDay() and forAgents() any number of times.
     *
     * @return array{date: string, rows: list<array<string, mixed>>, agents: array<int, array{id: int, name: string, region: string}>, clients: array<int, string>, listings: array<int, object>}
     */
    public function load(string $date): array
    {
        return $this->loadRange($date, $date);
    }

    /**
     * The inquiries of a period (first and last Manila day, both included), read once: pass this to forRange() and drill() any
     * number of times. With $detailed each row also says how long it has waited and who held it before its latest hand-over
     * (Reassign Inquiries), which the admin tool shows; the daily emails do not ask for it and read exactly what they always did.
     *
     * @return array{date: string, from: string, to: string, detailed: bool, rows: list<array<string, mixed>>, agents: array<int, array{id: int, name: string, region: string}>, clients: array<int, string>, listings: array<int, object>}
     */
    public function loadRange(string $from, string $to, bool $detailed = false): array
    {
        $range = ReportRange::between($from, $to);

        // reassigned_at comes with the Reassign Inquiries migration: a host that has not run it yet reads without it.
        $columns = ['c.id', 'c.chat_id', 'c.status', 'c.created_at', 'c.agent_user_id', 'ch.user_id as client_id', 'l.id as listing_id', 'la.user_id as owner_user_id'];

        if ($detailed) {
            $columns[] = 'c.reviewed_at';

            if (Schema::hasColumn('conversations', 'reassigned_at')) {
                $columns[] = 'c.reassigned_at';
            }
        }

        $found = DB::table('conversations as c')
            ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->leftJoin('listings as l', 'l.id', '=', 'ch.type_id')
            ->where(fn ($query) => LeftCompany::excludeUsers(LeftCompany::excludeAgents($query, 'l.agent_id'), 'c.agent_user_id'))
            ->leftJoin('agents as la', fn ($join) => $join->on('la.id', '=', 'l.agent_id')->whereNull('la.deleted_at'))
            ->where('ch.type', 'listing')
            ->whereNull('ch.deleted_at')
            ->whereNull('c.deleted_at')
            ->where('c.created_at', '>=', $range->fromUtc())
            ->where('c.created_at', '<', $range->toUtc())
            ->orderBy('c.created_at')
            ->orderBy('c.id')
            ->get($columns);

        $answered = $this->answered($found->pluck('id')->all());
        $handedFrom = $detailed ? $this->handedOverFrom($found->pluck('id')->all()) : [];
        $agents = $this->agents(array_values(array_unique(array_filter([
            ...$found->map(fn (object $row): int => (int) ($row->agent_user_id ?? $row->owner_user_id ?? 0))->all(),
            ...array_values($handedFrom),
        ]))));
        $rows = [];

        foreach ($found as $row) {
            $agentUserId = (int) ($row->agent_user_id ?? $row->owner_user_id ?? 0);
            $status = (string) $row->status;

            $rows[] = [
                'chat_id' => (int) $row->chat_id,
                'received_at' => (string) $row->created_at,
                'client_id' => (int) $row->client_id,
                'listing_id' => (int) $row->listing_id,
                'agent_user_id' => $agentUserId,
                'region' => ReportContext::officeOf($agents[$agentUserId]['region'] ?? null),
                'state' => match (true) {
                    $status === 'pending' => 'pending_approval',
                    $status === 'rejected' => 'rejected',
                    isset($answered[(int) $row->id]) => 'answered',
                    $status === 'closed' => 'closed',
                    default => 'not_answered',
                },
            ] + (! $detailed ? [] : [
                // Since when it has been waiting: handed over, else approved, else sent. Only a person's reply stops it.
                'waiting_since' => (string) ($row->reassigned_at ?? $row->reviewed_at ?? $row->created_at),
                'handed_over_from' => $handedFrom[(int) $row->id] ?? null,
            ]);
        }

        return ['date' => $from, 'from' => $from, 'to' => $to, 'detailed' => $detailed, ...$this->names($rows), 'rows' => $rows, 'agents' => $agents];
    }

    /**
     * @param  string|null  $region  one office region (or `unassigned`) instead of every region that had an inquiry
     * @param  array<string, mixed>|null  $loaded  load()'s answer, when the caller has it already
     * @return array{date: string, label: string, totals: array<string, int>, regions: array<string, array<string, mixed>>}
     */
    public function forDay(string $date, ?string $region = null, ?array $loaded = null): array
    {
        $loaded ??= $this->load($date);
        $rows = collect($loaded['rows'])->groupBy('region');

        if ($region !== null) {
            $rows = $rows->only([$region]);
        }

        $regions = [];
        $totals = self::zero();

        foreach (self::order($rows->keys()->all()) as $key) {
            $regions[$key] = $this->region((string) $key, self::labelOf((string) $key), 'region', $rows->get($key)->all(), $loaded);

            foreach ($totals as $name => $n) {
                $totals[$name] = $n + $regions[$key]['totals'][$name];
            }
        }

        return [
            'date' => $date,
            'label' => self::dayLabel($date),
            'totals' => $totals,
            'regions' => $regions,
        ];
    }

    /**
     * The same by-region numbers for a period: each region's totals, its agents (all of them up to LISTED_AGENTS_RANGE), its
     * most inquired listings; the inquiries one by one come from drill(), a page at a time.
     *
     * @param  string|null  $region  one office region (or `unassigned`) instead of every region that had an inquiry
     * @param  array<string, mixed>  $loaded  loadRange()'s answer
     * @return array{from: string, to: string, label: string, totals: array<string, int>, regions: array<string, array<string, mixed>>}
     */
    public function forRange(array $loaded, ?string $region = null): array
    {
        $rows = collect($loaded['rows'])->groupBy('region');

        if ($region !== null) {
            $rows = $rows->only([$region]);
        }

        $regions = [];
        $totals = self::zero();

        foreach (self::order($rows->keys()->all()) as $key) {
            $regions[$key] = $this->region((string) $key, self::labelOf((string) $key), 'region', $rows->get($key)->all(), $loaded, self::LISTED_AGENTS_RANGE);

            foreach ($totals as $name => $n) {
                $totals[$name] = $n + $regions[$key]['totals'][$name];
            }
        }

        return [
            'from' => (string) $loaded['from'],
            'to' => (string) $loaded['to'],
            'label' => self::rangeLabel((string) $loaded['from'], (string) $loaded['to']),
            'totals' => $totals,
            'regions' => $regions,
        ];
    }

    /**
     * One region's inquiries one by one, a page at a time: the ones that need someone first (not answered, then waiting for
     * approval), then the rest, each in the order they came in. Narrowed to one state and/or one agent (the agents row's id).
     *
     * @param  array<string, mixed>  $loaded  loadRange()'s answer
     * @return array{total: int, inquiries: list<array<string, mixed>>}
     */
    public function drill(array $loaded, string $region, ?string $state, ?int $agentId, int $page, int $perPage): array
    {
        $rows = array_values(array_filter($loaded['rows'], fn (array $row): bool => $row['region'] === $region
            && ($state === null || $row['state'] === $state)
            && ($agentId === null || ($loaded['agents'][(int) $row['agent_user_id']]['id'] ?? 0) === $agentId)));

        $list = $this->inquiryList($rows, $loaded);

        return ['total' => count($list), 'inquiries' => array_slice($list, max(0, $page - 1) * $perPage, $perPage)];
    }

    /**
     * The inquiries of the agents one person looks after (a team leader's team), shaped like one entry of forDay()['regions'].
     *
     * @param  list<int>  $agentUserIds  the accounts of those agents
     * @param  array<string, mixed>|null  $loaded  load()'s answer, when the caller has it already
     * @return array<string, mixed>
     */
    public function forAgents(string $date, array $agentUserIds, string $label, ?array $loaded = null): array
    {
        $loaded ??= $this->load($date);
        $ids = array_flip(array_map('intval', $agentUserIds));
        $rows = array_values(array_filter($loaded['rows'], fn (array $row): bool => isset($ids[$row['agent_user_id']])));

        return $this->region('team', $label, 'team', $rows, $loaded);
    }

    /** "December 1 to December 15, 2026" (one year shown when both days are in it). */
    public static function rangeLabel(string $from, string $to): string
    {
        $a = Carbon::createFromFormat('!Y-m-d', $from, ReportRange::TZ);
        $b = Carbon::createFromFormat('!Y-m-d', $to, ReportRange::TZ);

        return $from === $to ? self::dayLabel($from) : ($a->year === $b->year ? $a->format('F j').' to '.$b->format('F j, Y') : $a->format('F j, Y').' to '.$b->format('F j, Y'));
    }

    public static function dayLabel(string $date): string
    {
        return Carbon::createFromFormat('!Y-m-d', $date, ReportRange::TZ)->format('l, F j, Y');
    }

    /** The region's label, as the summary and the tool name it. */
    public static function labelOf(string $region): string
    {
        return $region === 'unassigned' ? 'No office region' : OfficeRegionMap::label($region);
    }

    /** @return array<string, int> */
    public static function zero(): array
    {
        return ['received' => 0, 'pending_approval' => 0, 'rejected' => 0, 'reached_agent' => 0, 'answered' => 0, 'not_answered' => 0, 'closed' => 0];
    }

    /**
     * The regions in the map's order, then `unassigned` last.
     *
     * @param  list<mixed>  $keys
     * @return list<string>
     */
    private static function order(array $keys): array
    {
        $keys = array_map('strval', $keys);
        $ordered = array_values(array_filter(OfficeRegionMap::REGIONS, fn (string $region): bool => in_array($region, $keys, true)));

        return in_array('unassigned', $keys, true) ? [...$ordered, 'unassigned'] : $ordered;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $loaded  load()'s answer
     * @return array<string, mixed>
     */
    private function region(string $key, string $label, string $kind, array $rows, array $loaded, int $agentLimit = self::LISTED_AGENTS): array
    {
        $totals = self::zero();
        $agents = [];
        $listings = [];

        foreach ($rows as $row) {
            $state = (string) $row['state'];
            $totals['received']++;
            $totals[$state]++;
            $totals['reached_agent'] += in_array($state, ['answered', 'not_answered', 'closed'], true) ? 1 : 0;

            $agentUserId = (int) $row['agent_user_id'];
            $agent = $loaded['agents'][$agentUserId] ?? null;
            $agents[$agentUserId] ??= ['agent_id' => $agent['id'] ?? 0, 'name' => $agent['name'] ?? 'No agent', 'received' => 0, 'answered' => 0, 'not_answered' => 0];
            $agents[$agentUserId]['received']++;
            $agents[$agentUserId]['answered'] += $state === 'answered' ? 1 : 0;
            $agents[$agentUserId]['not_answered'] += $state === 'not_answered' ? 1 : 0;

            $listingId = (int) $row['listing_id'];
            $listings[$listingId] = ($listings[$listingId] ?? 0) + 1;

        }

        $inquiries = $this->inquiryList($rows, $loaded);

        usort($agents, fn (array $a, array $b): int => [$b['received'], $b['not_answered'], $a['name']] <=> [$a['received'], $a['not_answered'], $b['name']]);
        arsort($listings);

        $top = [];

        foreach (array_slice($listings, 0, self::LISTED_LISTINGS, true) as $listingId => $count) {
            $listing = $loaded['listings'][$listingId] ?? null;
            $top[] = [
                'listing_id' => $listingId,
                'name' => $listing->name ?? 'A listing',
                'code' => $listing->code ?? null,
                'url' => $listing !== null && $listing->slug !== null ? McpLinks::listing((string) $listing->slug) : null,
                // For whoever links the row for a person (the admin tool): its page address, and whether the website lists it.
                'slug' => $listing->slug ?? null,
                'on_the_website' => $listing !== null && RecordLinks::onWebsite($listing->visibility, $listing->agent_status, $listing->agent_deleted_at),
                'inquiries' => $count,
            ];
        }

        return [
            'region' => $key,
            'kind' => $kind,
            'label' => $label,
            'totals' => $totals,
            'agents' => array_slice($agents, 0, $agentLimit),
            'agents_more' => max(0, count($agents) - $agentLimit),
            'top_listings' => $top,
            'inquiries' => array_slice($inquiries, 0, self::LISTED_INQUIRIES),
            'inquiries_more' => max(0, count($inquiries) - self::LISTED_INQUIRIES),
        ];
    }

    /**
     * The inquiries as lines. What needs someone comes first (not answered, then waiting for approval), then the rest, each in the
     * order they came in: a long day is cut after LISTED_INQUIRIES, and the cut must not take away exactly the ones to act on.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $loaded
     * @return list<array<string, mixed>>
     */
    private function inquiryList(array $rows, array $loaded): array
    {
        $inquiries = array_map(fn (array $row): array => $this->inquiryEntry($row, $loaded), $rows);

        $needs = ['not_answered' => 0, 'pending_approval' => 1];
        usort($inquiries, fn (array $a, array $b): int => [$needs[$a['state']] ?? 2, $a['sort']] <=> [$needs[$b['state']] ?? 2, $b['sort']]);

        return array_map(fn (array $inquiry): array => array_diff_key($inquiry, ['sort' => true]), $inquiries);
    }

    /**
     * One inquiry as a line. With a detailed load (the admin tool) it also says which day, the agent's id and office region, how
     * many hours it has waited for a person and who held it before its latest hand-over.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $loaded
     * @return array<string, mixed>
     */
    private function inquiryEntry(array $row, array $loaded): array
    {
        $state = (string) $row['state'];
        $agentUserId = (int) $row['agent_user_id'];
        $agent = $loaded['agents'][$agentUserId] ?? null;
        $listingId = (int) $row['listing_id'];
        $listing = $loaded['listings'][$listingId] ?? null;
        $at = Carbon::parse((string) $row['received_at'], 'UTC')->setTimezone(ReportRange::TZ);

        $entry = [
            'chat_id' => (int) $row['chat_id'],
            'sort' => (string) $row['received_at'].'#'.str_pad((string) $row['chat_id'], 12, '0', STR_PAD_LEFT),
            'time' => $at->format('g:i A'),
            'client' => $loaded['clients'][(int) $row['client_id']] ?? 'A client',
            'listing' => $listing->name ?? 'A listing',
            'listing_id' => $listingId,
            'agent' => $agentUserId === 0 ? 'No agent' : ($agent['name'] ?? 'An agent'),
            'state' => $state,
            'state_label' => self::STATE_LABELS[$state],
        ];

        if (! ($loaded['detailed'] ?? false)) {
            return $entry;
        }

        $waiting = in_array($state, ['not_answered', 'pending_approval'], true);
        $from = $row['handed_over_from'] ?? null;

        return $entry + [
            'date' => $at->format('Y-m-d'),
            'agent_id' => (int) ($agent['id'] ?? 0),
            'agent_region' => self::labelOf((string) $row['region']),
            'waited_hours' => $waiting ? round(max(0, Carbon::now()->diffInMinutes(Carbon::parse((string) $row['waiting_since'], 'UTC'), true)) / 60, 1) : null,
            'handed_over_from' => $from === null ? null : ($loaded['agents'][(int) $from]['name'] ?? 'An agent'),
        ];
    }

    /**
     * Who held each of these conversations before its latest hand-over (Reassign Inquiries): conversation id => the agent's account.
     * A host that has not run that migration has no hand-overs.
     *
     * @param  list<int|string>  $conversationIds
     * @return array<int, int>
     */
    private function handedOverFrom(array $conversationIds): array
    {
        if (! Schema::hasTable('inquiry_reassignments')) {
            return [];
        }

        $from = [];

        foreach (array_chunk($conversationIds, 500) as $ids) {
            // Oldest first, so the latest hand-over is the one left.
            foreach (DB::table('inquiry_reassignments')->whereIn('conversation_id', $ids)->orderBy('id')->get(['conversation_id', 'from_agent_user_id']) as $row) {
                if ($row->from_agent_user_id !== null) {
                    $from[(int) $row->conversation_id] = (int) $row->from_agent_user_id;
                }
            }
        }

        return $from;
    }

    public const STATE_LABELS = [
        'pending_approval' => 'Waiting for approval',
        'rejected' => 'Not approved',
        'answered' => 'Answered',
        'not_answered' => 'Not answered yet',
        'closed' => 'Closed',
    ];

    /**
     * The conversations somebody on our side has written in: a person, not the assistant, and not the client (the inbox's own
     * "answered", the same rule as InquiryDigestService).
     *
     * @param  list<int|string>  $conversationIds
     * @return array<int, true>
     */
    private function answered(array $conversationIds): array
    {
        $answered = [];

        foreach (array_chunk($conversationIds, 500) as $ids) {
            $found = DB::table('messages as m')
                ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
                ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
                ->whereIn('m.conversation_id', $ids)
                ->where('m.automated', false)
                ->whereColumn('m.user_id', '!=', 'ch.user_id')
                ->distinct()
                ->pluck('m.conversation_id');

            foreach ($found as $id) {
                $answered[(int) $id] = true;
            }
        }

        return $answered;
    }

    /**
     * The agents the inquiries belong to, by account id: their agents row's id, name and office region. An account with no agent
     * profile is still named after its user.
     *
     * @param  list<int>  $userIds
     * @return array<int, array{id: int, name: string, region: string}>
     */
    private function agents(array $userIds): array
    {
        $out = [];

        foreach (array_chunk($userIds, 500) as $chunk) {
            foreach (DB::table('users as u')
                ->leftJoin('agents as a', fn ($join) => $join->on('a.user_id', '=', 'u.id')->whereNull('a.deleted_at'))
                ->whereIn('u.id', $chunk)
                ->orderBy('u.id')
                ->orderBy('a.id')
                ->get(['u.id as user_id', 'u.name', 'a.id as agent_id', 'a.region', 'a.first_name', 'a.last_name']) as $row) {
                // One agent profile is enough when somebody has two: the oldest.
                $out[(int) $row->user_id] ??= [
                    'id' => (int) ($row->agent_id ?? 0),
                    'name' => self::plain(InquiryFacts::name($row->first_name, $row->last_name, $row->name) ?? '', 80) ?: 'An agent',
                    'region' => (string) $row->region,
                ];
            }
        }

        return $out;
    }

    /**
     * The names the rows point at: clients' account names and listings' titles. Plain selects of named columns.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{clients: array<int, string>, listings: array<int, object>}
     */
    private function names(array $rows): array
    {
        $clients = array_values(array_unique(array_filter(array_column($rows, 'client_id'))));
        $listings = array_values(array_unique(array_filter(array_column($rows, 'listing_id'))));

        $clientNames = [];
        foreach (array_chunk($clients, 500) as $chunk) {
            foreach (DB::table('users')->whereIn('id', $chunk)->get(['id', 'name']) as $user) {
                $clientNames[(int) $user->id] = self::clientName((string) $user->name);
            }
        }

        $listingRows = [];
        foreach (array_chunk($listings, 500) as $chunk) {
            // With the listing's own agent's state, which decides with its visibility whether the website lists it.
            $found = DB::table('listings as l')
                ->leftJoin('agents as lo', 'lo.id', '=', 'l.agent_id')
                ->whereIn('l.id', $chunk)
                ->get(['l.id', 'l.name', 'l.slug', 'l.code', 'l.visibility', 'lo.status as agent_status', 'lo.deleted_at as agent_deleted_at']);

            foreach ($found as $listing) {
                $listing->name = self::plain((string) $listing->name, 120) ?: 'A listing';
                $listingRows[(int) $listing->id] = $listing;
            }
        }

        return ['clients' => $clientNames, 'listings' => $listingRows];
    }

    /**
     * A client's name for a reader: a link in it is dropped, and a name that holds markup, an address, a number or more than 80
     * characters is not shown as written (people put their own contact details in the name field, and a name is text anyone can write).
     */
    private static function clientName(string $name): string
    {
        $clean = self::plain($name, 80);

        return $clean === '' || $clean !== trim(preg_replace('/\s+/u', ' ', (string) preg_replace('~(?:https?://|www\.)\S+~i', '', $name))) ? 'A client' : $clean;
    }

    /** Text that people wrote, as one clean line of at most $max characters: no markup, no link, no hidden characters, no address or number. */
    private static function plain(string $text, int $max): string
    {
        $text = (string) preg_replace('~(?:https?://|www\.)\S+~i', '', $text);

        return trim(McpOutput::text(ClientText::fence($text, $max, 'a person')['text'] ?? ''));
    }
}
