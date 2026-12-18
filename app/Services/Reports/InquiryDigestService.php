<?php

namespace App\Services\Reports;

use App\Services\McpInquiries\InquiryFacts;
use App\Support\OfficeRegionMap;
use App\Support\SecretaryRegions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The daily listing-inquiry report: one day's inquiries on the listings of the agents a person looks after, sent to
 * that person (reports:send-inquiry-digest).
 *
 *  - A secretary looks after one office region (User::secretaryRegion(): the region on their own agent profile), so
 *    theirs is every agent whose profile has that region. A secretary with no region gets nothing.
 *  - A team leader looks after the teams they lead (team_agents.is_leader, active, in an active team), so theirs is
 *    every active member of those teams, themselves included. Somebody who leads two teams gets one report.
 *
 * An inquiry is a listing chat's conversation started on that Manila day. It belongs to the agent it was given to
 * (conversations.agent_user_id) or, while nobody has been given it yet (still waiting for approval), to the agent
 * who owns the listing.
 *
 * What a report says about an inquiry: when, who asked (their name), which listing, whose it is and where it
 * stands. It carries no phone number, no email address and none of the message: those stay on the website.
 * A rejected inquiry (spam, mostly) is counted and not listed.
 *
 * The day is read ONCE (build()), then cut per person (reportFor()), so the number of queries does not grow with
 * the number of people. Plain selects through the query builder: nothing here writes or marks anything read.
 */
class InquiryDigestService
{
    public const TZ = 'Asia/Manila';

    /** The most inquiries one email lists; the counts above the list are always of all of them. */
    public const MAX_ROWS = 100;

    public const SECRETARY = 'secretary';

    public const TEAM_LEADER = 'team_leader';

    /** A status as the report words it. */
    private const LABELS = [
        'pending' => 'Waiting for approval',
        'answered' => 'Answered',
        'unanswered' => 'Not answered yet',
        'closed' => 'Closed',
    ];

    /**
     * Every inquiry of one Manila day, by the account of the agent it belongs to.
     *
     * @param  string  $date  the Manila day, Y-m-d
     * @return array{date: string, by_agent: array<int, list<array<string, mixed>>>, rejected: array<int, int>, agents: array<int, string>}
     */
    public function build(string $date): array
    {
        $from = Carbon::parse($date, self::TZ)->startOfDay()->utc();
        $to = Carbon::parse($date, self::TZ)->endOfDay()->utc();

        $rows = DB::table('conversations as c')
            ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->leftJoin('listings as l', 'l.id', '=', 'ch.type_id')
            ->leftJoin('agents as la', fn ($join) => $join->on('la.id', '=', 'l.agent_id')->whereNull('la.deleted_at'))
            ->leftJoin('users as cu', 'cu.id', '=', 'ch.user_id')
            ->where('ch.type', 'listing')
            ->whereNull('ch.deleted_at')
            ->whereNull('c.deleted_at')
            ->whereBetween('c.created_at', [$from, $to])
            // People who left FH are left out, the same as InquiryDaySummary
            // (the two reports agree): their listings and the inquiries handed to them.
            ->where(fn ($query) => \App\Support\LeftCompany::excludeUsers(\App\Support\LeftCompany::excludeAgents($query, 'l.agent_id'), 'c.agent_user_id'))
            ->orderBy('c.created_at')
            ->orderBy('c.id')
            ->get([
                'c.id', 'c.status', 'c.created_at', 'c.agent_user_id', 'ch.user_id as client_user_id',
                'cu.name as client_name', 'la.user_id as owner_user_id',
                'l.name as listing_name', 'l.code as listing_code', 'l.slug as listing_slug', 'l.deleted_at as listing_deleted_at',
            ]);

        $answered = $this->answered($rows->pluck('id')->all());
        $site = rtrim((string) config('services.frontend.url', 'https://filipinohomes.com'), '/');

        $byAgent = [];
        $rejected = [];

        foreach ($rows as $row) {
            $agentUserId = (int) ($row->agent_user_id ?? $row->owner_user_id ?? 0);

            if ($agentUserId === 0) {
                continue; // a listing with no agent: nobody's to report on
            }

            if ($row->status === 'rejected') {
                $rejected[$agentUserId] = ($rejected[$agentUserId] ?? 0) + 1;

                continue;
            }

            $state = match (true) {
                $row->status === 'pending' => 'pending',
                isset($answered[(int) $row->id]) => 'answered',
                $row->status === 'closed' => 'closed',
                default => 'unanswered',
            };
            $slug = (string) ($row->listing_slug ?? '');
            $live = $row->listing_deleted_at === null && $slug !== '';

            $byAgent[$agentUserId][] = [
                'time' => Carbon::parse((string) $row->created_at, 'UTC')->setTimezone(self::TZ)->format('g:i A'),
                'client' => self::oneLine($row->client_name, 60) ?? 'A client',
                'listing' => self::oneLine($row->listing_name, 90) ?? 'A listing that is no longer there',
                'code' => self::oneLine($row->listing_code, 40),
                'link' => $live ? $site.'/'.rawurlencode($slug) : null,
                'state' => $state,
                'state_label' => self::LABELS[$state],
            ];
        }

        return ['date' => $date, 'by_agent' => $byAgent, 'rejected' => $rejected, 'agents' => $this->agentNames(array_keys($byAgent))];
    }

    /**
     * One person's cut of the day: the inquiries of the agents they look after, agent by agent.
     *
     * @param  array{date: string, by_agent: array<int, list<array<string, mixed>>>, rejected: array<int, int>, agents: array<int, string>}  $day  build()'s answer
     * @param  list<int>  $agentUserIds  the accounts of the agents this person looks after
     * @return array{totals: array{all: int, answered: int, unanswered: int, pending: int, closed: int, rejected: int}, agents: list<array{name: string, count: int, unanswered: int, rows: list<array<string, mixed>>}>, listed: int, not_listed: int}
     */
    public function reportFor(array $day, array $agentUserIds): array
    {
        $totals = ['all' => 0, 'answered' => 0, 'unanswered' => 0, 'pending' => 0, 'closed' => 0, 'rejected' => 0];
        $agents = [];

        foreach (array_unique(array_map('intval', $agentUserIds)) as $userId) {
            $totals['rejected'] += $day['rejected'][$userId] ?? 0;
            $rows = $day['by_agent'][$userId] ?? [];

            if ($rows === []) {
                continue;
            }

            $unanswered = 0;

            foreach ($rows as $row) {
                $totals['all']++;
                $totals[$row['state']]++;
                $unanswered += $row['state'] === 'unanswered' ? 1 : 0;
            }

            $agents[] = ['name' => $day['agents'][$userId] ?? 'Agent', 'count' => count($rows), 'unanswered' => $unanswered, 'rows' => $rows];
        }

        // The agents with the most inquiries first, then by name, so the order is the same every day.
        usort($agents, fn (array $a, array $b): int => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        // The counts stay whole; only the list is cut, from the end.
        $left = self::MAX_ROWS;

        foreach ($agents as $i => $agent) {
            $agents[$i]['rows'] = array_slice($agent['rows'], 0, max(0, $left));
            $left -= count($agents[$i]['rows']);
        }

        $listed = self::MAX_ROWS - max(0, $left);

        return ['totals' => $totals, 'agents' => $agents, 'listed' => $listed, 'not_listed' => $totals['all'] - $listed];
    }

    /**
     * Who gets a report, and whose inquiries are theirs. A person with no email address is left out.
     *
     * @return list<array{user_id: int, name: string, email: string, role: string, scope: string, agent_user_ids: list<int>}>
     */
    public function recipients(): array
    {
        return [...$this->secretaries(), ...$this->teamLeaders()];
    }

    /** @return list<array{user_id: int, name: string, email: string, role: string, scope: string, agent_user_ids: list<int>}> */
    private function secretaries(): array
    {
        $secretaries = DB::table('users as u')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->join('agents as a', fn ($join) => $join->on('a.user_id', '=', 'u.id')->whereNull('a.deleted_at'))
            ->where('r.name', 'secretary')
            ->when(\App\Support\TeamSecretaries::ready(), fn ($q) => $q->whereNotIn('u.id', DB::table('team_secretaries')->whereNotNull('user_id')->select('user_id')))
            ->whereNotNull('u.email')->where('u.email', '!=', '')
            ->orderBy('u.id')
            ->get(['u.id', 'u.name', 'u.email', 'a.region']);

        if ($secretaries->isEmpty()) {
            return [];
        }

        // The regions a secretary covers: the one Leuterio Realty gives them plus the ones an admin added.
        $extras = SecretaryRegions::allExtras($secretaries->pluck('id')->map(fn ($id) => (int) $id)->all());
        $regionsOf = [];

        foreach ($secretaries as $secretary) {
            $regionsOf[(int) $secretary->id] ??= SecretaryRegions::merge((string) $secretary->region, $extras[(int) $secretary->id] ?? []);
        }

        $byRegion = [];
        $wanted = array_values(array_unique(array_merge([], ...array_values($regionsOf))));

        if ($wanted !== []) {
            foreach (DB::table('agents')->whereNull('deleted_at')->whereNotNull('user_id')
                ->whereIn('region', $wanted)
                ->get(['user_id', 'region']) as $agent) {
                $byRegion[(string) $agent->region][] = (int) $agent->user_id;
            }
        }

        $out = [];
        $seen = [];

        foreach ($secretaries as $secretary) {
            if (isset($seen[(int) $secretary->id])) {
                continue; // one report a person, even with two agent rows
            }

            $seen[(int) $secretary->id] = true;
            $regions = $regionsOf[(int) $secretary->id];

            if ($regions === []) {
                continue; // no region at all: nothing to report on
            }

            $out[] = [
                'user_id' => (int) $secretary->id,
                'name' => self::oneLine($secretary->name, 80) ?? 'Secretary',
                'email' => (string) $secretary->email,
                'role' => self::SECRETARY,
                'scope' => 'Agents under '.SecretaryRegions::labels($regions),
                'agent_user_ids' => array_values(array_unique(array_merge([], ...array_map(fn (string $r) => $byRegion[$r] ?? [], $regions)))),
            ];
        }

        return $out;
    }

    /** @return list<array{user_id: int, name: string, email: string, role: string, scope: string, agent_user_ids: list<int>}> */
    private function teamLeaders(): array
    {
        $led = DB::table('team_agents as ta')
            ->join('teams as t', 't.id', '=', 'ta.team_id')
            ->join('agents as a', fn ($join) => $join->on('a.id', '=', 'ta.agent_id')->whereNull('a.deleted_at'))
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('ta.is_leader', true)
            ->where('ta.status', 'active')
            ->where('t.status', 'active')
            ->where('a.status', 'active')
            ->whereNotNull('u.email')->where('u.email', '!=', '')
            ->orderBy('u.id')->orderBy('t.id')
            ->get(['u.id', 'u.name', 'u.email', 'a.first_name', 'a.last_name', 't.id as team_id', 't.name as team_name']);

        if ($led->isEmpty()) {
            return [];
        }

        $members = [];

        foreach (DB::table('team_agents as ta')
            ->join('agents as a', fn ($join) => $join->on('a.id', '=', 'ta.agent_id')->whereNull('a.deleted_at'))
            ->where('ta.status', 'active')
            ->whereIn('ta.team_id', $led->pluck('team_id')->unique()->all())
            ->whereNotNull('a.user_id')
            ->get(['ta.team_id', 'a.user_id']) as $member) {
            $members[(int) $member->team_id][] = (int) $member->user_id;
        }

        $out = [];

        foreach ($led->groupBy('id') as $userId => $teams) {
            $first = $teams->first();
            $names = $teams->pluck('team_name')->map(fn ($name): string => trim((string) $name))->filter()->unique()->values()->all();
            $userIds = [];

            foreach ($teams as $team) {
                array_push($userIds, ...($members[(int) $team->team_id] ?? []));
            }

            $out[] = [
                'user_id' => (int) $userId,
                'name' => InquiryFacts::name($first->first_name, $first->last_name, $first->name) ?? 'Team Leader',
                'email' => (string) $first->email,
                'role' => self::TEAM_LEADER,
                // "Team Alpha"; a team already called "Team A" is not made "Team Team A".
                'scope' => $names === [] ? 'Your team' : implode(', ', array_map(
                    fn (string $name): string => preg_match('/^team\b/i', $name) ? $name : 'Team '.$name,
                    $names,
                )),
                'agent_user_ids' => array_values(array_unique($userIds)),
            ];
        }

        return $out;
    }

    /**
     * The conversations somebody on our side has written in: a person, not the assistant, and not the client
     * (the inbox's own "answered", InboxReader::ourSideHasWritten()).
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
     * @param  list<int>  $userIds
     * @return array<int, string> an agent's name by their account id
     */
    private function agentNames(array $userIds): array
    {
        $names = [];

        foreach (array_chunk($userIds, 500) as $ids) {
            $rows = DB::table('users as u')
                ->leftJoin('agents as a', fn ($join) => $join->on('a.user_id', '=', 'u.id')->whereNull('a.deleted_at'))
                ->whereIn('u.id', $ids)
                ->get(['u.id', 'u.name', 'a.first_name', 'a.last_name']);

            foreach ($rows as $row) {
                $names[(int) $row->id] ??= InquiryFacts::name($row->first_name, $row->last_name, $row->name) ?? 'Agent';
            }
        }

        return $names;
    }

    /** A text somebody typed, on one line and cut short; null when there is nothing in it. */
    private static function oneLine(mixed $text, int $max): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
