<?php

namespace App\Services\McpAdoption;

use App\Services\McpOAuth\OAuthClients;
use App\Services\Reports\Executive\TeamDirectory;
use App\Support\LeftCompany;
use App\Support\OfficeRegionMap;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Who has connected Claude to Filipino Homes, added up by team, office or role, or one team's members one by one:
 * fh_ai_adoption's reading (queries, which do not belong under app/Mcp). Only Claude (claude.ai and the Claude desktop and
 * phone apps, the "claude" client) is counted: Claude Code and ChatGPT connections, and their calls, are left out.
 *
 * A person counts once in a group however many connections they made (a new browser or device makes another).
 * "Signed in" is anyone who ever connected; "still connected" has a connection that is still good; "used it" had the
 * AI ask something (a tool call) in the window. Keys made by an admin are not connections and are not counted. People
 * who have left Filipino Homes are left out. The team is the one the AI Report credits an agent to (TeamDirectory: the
 * lowest-numbered active team), so the numbers agree with fh_agents and fh_metric.
 */
final class AiAdoptionReader
{
    public const GROUPS = ['team', 'office', 'role'];

    public const DEFAULT_DAYS = 30;

    public const MAX_DAYS = 90;

    /** A team's roster is listed whole up to this many members. */
    private const MAX_MEMBERS = 500;

    private const ROLE_WORD = ['admin' => 'Admin', 'team_leader' => 'Team leader', 'agent' => 'Agent'];

    public function __construct(private readonly TeamDirectory $teams) {}

    /**
     * @param  array<string, mixed>  $input  group_by, days, team_id
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when the team is not one
     */
    public function report(array $input): array
    {
        $days = max(1, min(self::MAX_DAYS, (int) ($input['days'] ?? self::DEFAULT_DAYS)));
        $people = $this->people($days);

        if (isset($input['team_id'])) {
            return $this->team((int) $input['team_id'], $people, $days);
        }

        $by = in_array($input['group_by'] ?? null, self::GROUPS, true) ? (string) $input['group_by'] : 'team';
        $groups = [];

        foreach ($people as $person) {
            foreach ($this->keysOf($person, $by) as [$key, $label]) {
                $groups[$key] ??= ['key' => $key, 'name' => $label, 'signed_in' => 0, 'still_connected' => 0, 'used_it' => 0, 'questions' => 0];
                $groups[$key]['signed_in']++;
                $groups[$key]['still_connected'] += $person['connected'] ? 1 : 0;
                $groups[$key]['used_it'] += $person['questions'] > 0 ? 1 : 0;
                $groups[$key]['questions'] += $person['questions'];
            }
        }

        $rows = array_values($groups);
        usort($rows, fn (array $a, array $b): int => [$b['signed_in'], $b['still_connected'], $b['used_it'], $a['name']] <=> [$a['signed_in'], $a['still_connected'], $a['used_it'], $b['name']]);

        // Only a team's key is an id another tool takes (fh_agents team_id, this tool's team_id); the others are just names.
        $rows = array_map(function (array $row) use ($by): array {
            $key = $row['key'];
            unset($row['key']);

            return $by === 'team' ? ['team_id' => $key] + $row : $row;
        }, $rows);

        return [
            'as_of' => Carbon::now('Asia/Manila')->format('Y-m-d H:i').' (Manila)',
            'grouped_by' => $by,
            'used_it_window_days' => $days,
            'rows' => $rows,
            'total' => [
                'signed_in' => count($people),
                'still_connected' => count(array_filter($people, fn (array $p): bool => $p['connected'])),
                'used_it' => count(array_filter($people, fn (array $p): bool => $p['questions'] > 0)),
                'questions' => array_sum(array_column($people, 'questions')),
            ],
            'notes' => array_values(array_filter([
                'signed_in: people who ever connected their own AI; still_connected: those with a connection that still works; used_it: those whose AI asked something in the last '.$days.' days; questions: how many times it asked. A person counts once however many connections they made.',
                $by === 'team' ? 'team is the one the AI Report credits an agent to (the lowest-numbered active team they sit in); team_id 0 is people in no team, admins among them. Give team_id for that team\'s members one by one, including those who never connected.' : null,
                $by === 'role' ? 'role is the one their newest connection was made with.' : null,
                'Only Claude is counted (claude.ai and the Claude desktop and phone apps); Claude Code and ChatGPT connections are not. People who have left Filipino Homes are not counted, nor keys made by an admin.',
            ])),
        ];
    }

    /**
     * One team's members one by one (team 0: the people in no team who connected), most active first, with the team's own
     * numbers. Members who never connected are listed too, so "who has not used it yet" has an answer.
     *
     * @param  array<int, array<string, mixed>>  $people
     * @return array<string, mixed>
     */
    private function team(int $teamId, array $people, int $days): array
    {
        if ($teamId !== 0 && ! DB::table('teams')->where('id', $teamId)->exists()) {
            throw new InvalidArgumentException('There is no team with that id. fh_find finds a team by name, and this tool without team_id lists the teams with their ids.');
        }

        if ($teamId === 0) {
            $roster = array_values(array_filter($people, fn (array $p): bool => $p['team_id'] === null));
        } else {
            $agentIds = array_slice($this->teams->members($teamId), 0, self::MAX_MEMBERS);
            $agents = DB::table('agents')->join('users', 'users.id', '=', 'agents.user_id')
                ->whereIn('agents.id', $agentIds ?: [0])
                ->get(['agents.id as agent_id', 'agents.user_id', 'users.name']);
            $leaders = $this->teams->leaders($teamId);
            $byUser = [];

            foreach ($people as $person) {
                $byUser[$person['user_id']] = $person;
            }

            $roster = $agents->map(fn (object $a): array => ($byUser[(int) $a->user_id] ?? [
                'user_id' => (int) $a->user_id, 'agent_id' => (int) $a->agent_id, 'name' => $a->name, 'role' => null,
                'connected' => false, 'questions' => 0, 'last_asked_at' => null, 'signed_in' => false,
            ]) + ['is_leader' => in_array((int) $a->agent_id, $leaders, true)])->all();
        }

        usort($roster, fn (array $a, array $b): int => [$b['questions'], $b['connected'], $b['signed_in'], $a['name'] ?? ''] <=> [$a['questions'], $a['connected'], $a['signed_in'], $b['name'] ?? '']);

        $members = array_map(fn (array $p): array => [
            'name' => $p['name'],
            'agent_id' => $p['agent_id'],
            'is_leader' => $p['is_leader'] ?? false,
            'signed_in' => $p['signed_in'],
            'still_connected' => $p['connected'],
            'questions' => $p['questions'],
            'last_asked' => $p['last_asked_at'] === null ? null : Carbon::parse($p['last_asked_at'])->timezone('Asia/Manila')->format('Y-m-d H:i'),
            'connected_as' => $p['role'] === null ? null : (self::ROLE_WORD[$p['role']] ?? $p['role']),
        ], $roster);

        return [
            'as_of' => Carbon::now('Asia/Manila')->format('Y-m-d H:i').' (Manila)',
            'team' => ['team_id' => $teamId, 'name' => $teamId === 0 ? 'No team' : ($this->teams->name($teamId) ?? (string) DB::table('teams')->where('id', $teamId)->value('name'))],
            'used_it_window_days' => $days,
            'summary' => [
                'members' => $teamId === 0 ? null : count($members),
                'signed_in' => count(array_filter($members, fn (array $m): bool => $m['signed_in'])),
                'still_connected' => count(array_filter($members, fn (array $m): bool => $m['still_connected'])),
                'used_it' => count(array_filter($members, fn (array $m): bool => $m['questions'] > 0)),
                'never_connected' => $teamId === 0 ? null : count(array_filter($members, fn (array $m): bool => ! $m['signed_in'])),
            ],
            'members' => $members,
            'notes' => [
                $teamId === 0
                    ? 'Team 0 lists only the people in no team who connected (admins among them): everyone in no team would be thousands.'
                    : 'Every member the AI Report credits to this team, those who never connected included. Most active first.',
                'Claude only. questions and last_asked are for the last '.$days.' days (Manila time). No contact details.',
            ],
        ];
    }

    /**
     * Everyone who ever connected Claude and has not left Filipino Homes, keyed by user id.
     *
     * @return array<int, array<string, mixed>>
     */
    private function people(int $days): array
    {
        $now = Carbon::now();

        $connections = LeftCompany::excludeUsers(DB::table('mcp_connections'), 'mcp_connections.user_id')
            ->where('mcp_connections.client_id', OAuthClients::HOSTED)
            ->orderBy('mcp_connections.id')
            ->get(['mcp_connections.id', 'mcp_connections.user_id', 'mcp_connections.client_id', 'mcp_connections.role', 'mcp_connections.revoked_at', 'mcp_connections.expires_at']);

        if ($connections->isEmpty()) {
            return [];
        }

        $userIds = $connections->pluck('user_id')->unique()->values()->all();
        $names = DB::table('users')->whereIn('id', $userIds)->pluck('name', 'id');
        $agents = DB::table('agents')->whereIn('user_id', $userIds)->orderBy('id')->get(['id', 'user_id', 'region'])->keyBy('user_id');

        $calls = DB::table('mcp_calls as k')
            ->join('mcp_connections as c', 'c.id', '=', 'k.mcp_connection_id')
            ->whereIn('c.user_id', $userIds)
            ->where('c.client_id', OAuthClients::HOSTED)
            ->where('k.created_at', '>=', $now->copy()->subDays($days))
            ->groupBy('c.user_id')
            ->selectRaw('c.user_id, count(*) as n, max(k.created_at) as last_at')
            ->get()
            ->keyBy('user_id');

        $people = [];

        // Oldest first, so the role left on a person is the one of their newest connection.
        foreach ($connections as $c) {
            $id = (int) $c->user_id;
            $agent = $agents->get($id);
            $live = $c->revoked_at === null && Carbon::parse($c->expires_at)->greaterThan($now);

            $people[$id] ??= [
                'user_id' => $id,
                'agent_id' => $agent === null ? null : (int) $agent->id,
                'name' => $names->get($id),
                'team_id' => $agent === null ? null : $this->teams->teamOf((int) $agent->id),
                'office' => $agent !== null && $agent->region && OfficeRegionMap::isValid((string) $agent->region) ? OfficeRegionMap::label((string) $agent->region) : null,
                'role' => null,
                'connected' => false,
                'signed_in' => true,
                'questions' => (int) ($calls->get($id)->n ?? 0),
                'last_asked_at' => $calls->get($id)->last_at ?? null,
            ];

            $people[$id]['role'] = $c->role;
            $people[$id]['connected'] = $people[$id]['connected'] || $live;
        }

        return $people;
    }

    /**
     * The group a person counts in: [key, label].
     *
     * @param  array<string, mixed>  $person
     * @return list<array{0: int|string, 1: string}>
     */
    private function keysOf(array $person, string $by): array
    {
        return match ($by) {
            'team' => [[$person['team_id'] ?? 0, $person['team_id'] === null ? 'No team' : ($this->teams->name($person['team_id']) ?? 'Team '.$person['team_id'])]],
            'office' => [[$person['office'] ?? '', $person['office'] ?? 'No office region']],
            'role' => [[(string) $person['role'], self::ROLE_WORD[$person['role']] ?? (string) $person['role']]],
        };
    }
}
