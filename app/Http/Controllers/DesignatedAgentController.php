<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\User;
use App\Services\Inquiry\DesignatedAgent;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The Designated Agent page (admin sidebar, under Reassign Inquiries): the Designated Agents and the cities and
 * provinces each covers, the agent for all other cities, after how many days an agent counts as inactive, and the inquiries forwarded
 * so far.
 *
 * Its own settings, separate from the Inquiry Filipinohomes Assistant's. See App\Services\Inquiry\DesignatedAgent.
 */
class DesignatedAgentController extends Controller
{
    /** How many forwarded inquiries the page lists, newest first. */
    private const LIST_LIMIT = 100;

    public function show(DesignatedAgent $designated): JsonResponse
    {
        return response()->json($this->state($designated));
    }

    public function update(Request $request, DesignatedAgent $designated): JsonResponse
    {
        $isAgent = function (string $attribute, mixed $value, Closure $fail): void {
            $user = $value ? User::with('agent')->find($value) : null;
            if ($value && (! $user || ! $user->agent)) {
                $fail('Only agents can be Designated Agents.');
            }
        };

        // Each row is an agent with either their cities and/or provinces, or "all cities" (every city no other row has: the agent for
        // all other cities, stored as other_cities_user_id).
        $data = $request->validate([
            'agents' => 'present|array|max:50',
            'agents.*.user_id' => ['required', 'integer', $isAgent],
            'agents.*.all_cities' => 'sometimes|boolean',
            'agents.*.city_ids' => 'sometimes|array|max:3000',
            'agents.*.city_ids.*' => 'integer|exists:cities,id',
            'agents.*.province_ids' => 'sometimes|array|max:100',
            'agents.*.province_ids.*' => 'integer|exists:provinces,id',
            'agents.*.category_ids' => 'sometimes|array|max:20',
            'agents.*.category_ids.*' => 'integer|exists:categories,id',
            // A row's own rule; null (or left out) is the page's.
            'agents.*.inactive_days' => 'nullable|integer|min:1|max:365',
            'agents.*.exclude_team_members' => 'nullable|boolean',
            'inactive_days' => 'sometimes|integer|min:1|max:365',
            'exclude_team_members' => 'sometimes|boolean',
            // What the Designated Agent's email, text and push open with ({agent}: their first name). Blank: none.
            'agent_note' => 'sometimes|nullable|string|max:300',
        ]);

        $byCity = [];
        $other = null;
        $otherCategories = [];
        $otherRule = ['inactive_days' => null, 'exclude_team_members' => null];
        $seen = [];   // city id => the category lists already given it ([] is every category)
        foreach ($data['agents'] as $entry) {
            $userId = (int) $entry['user_id'];
            $categories = array_values(array_unique(array_map('intval', $entry['category_ids'] ?? [])));
            sort($categories);
            $rule = [
                'inactive_days' => isset($entry['inactive_days']) ? (int) $entry['inactive_days'] : null,
                'exclude_team_members' => isset($entry['exclude_team_members']) ? (bool) $entry['exclude_team_members'] : null,
            ];

            if (! empty($entry['all_cities'])) {
                if ($other !== null && $other !== $userId) {
                    return response()->json(['message' => 'Only one agent can have All cities.'], 422);
                }
                $other = $userId;
                $otherCategories = $categories;
                $otherRule = $rule;

                continue;
            }

            $cities = array_values(array_unique(array_map('intval', $entry['city_ids'] ?? [])));
            $provinces = array_values(array_unique(array_map('intval', $entry['province_ids'] ?? [])));
            if ($cities === []) {
                return response()->json(['message' => 'Pick at least one city (or a province), or All cities, for each Designated Agent.'], 422);
            }
            if (isset($byCity[$userId])) {
                return response()->json(['message' => 'An agent is listed twice: give them all their cities in one row.'], 422);
            }
            foreach ($cities as $cityId) {
                foreach ($seen[$cityId] ?? [] as $given) {
                    if (DesignatedAgent::categoriesOverlap($given, $categories)) {
                        $name = DB::table('cities')->where('id', $cityId)->value('name') ?? 'A city';

                        return response()->json(['message' => "{$name} is given to two agents for the same category. Each city can have one Designated Agent per category."], 422);
                    }
                }
                $seen[$cityId][] = $categories;
            }
            $byCity[$userId] = ['user_id' => $userId, 'city_ids' => $cities, 'province_ids' => $provinces, 'category_ids' => $categories, ...$rule];
        }

        $designated->saveSettings([
            'agents' => array_values($byCity),
            'other_cities_user_id' => $other,
            'other_cities_category_ids' => $other ? $otherCategories : [],
            'other_cities_inactive_days' => $other ? $otherRule['inactive_days'] : null,
            'other_cities_exclude_team_members' => $other ? $otherRule['exclude_team_members'] : null,
            ...(isset($data['inactive_days']) ? ['inactive_days' => (int) $data['inactive_days']] : []),
            ...(isset($data['exclude_team_members']) ? ['exclude_team_members' => (bool) $data['exclude_team_members']] : []),
            ...(array_key_exists('agent_note', $data) ? ['agent_note' => (string) ($data['agent_note'] ?? '')] : []),
        ]);

        return response()->json($this->state($designated));
    }

    private function state(DesignatedAgent $designated): array
    {
        $s = $designated->settings();

        return [
            ...$designated->info($s),
            'inactive_days' => $s['inactive_days'],
            'categories' => Category::orderBy('id')->get(['id', 'name'])->map(fn ($c) => ['id' => (int) $c->id, 'name' => trim((string) $c->name)])->all(),
            'exclude_team_members' => $s['exclude_team_members'],
            'agent_note' => $s['agent_note'],
            'default_agent_note' => DesignatedAgent::DEFAULT_NOTE,
            'totals' => [
                'all' => $this->forwardedQuery()->count(),
                'this_month' => $this->forwardedQuery()->where('r.created_at', '>=', now('Asia/Manila')->startOfMonth()->utc())->count(),
            ],
            'forwarded' => $this->forwarded(),
        ];
    }

    private function forwardedQuery()
    {
        return DB::table('inquiry_reassignments as r')
            ->where('r.reason', DesignatedAgent::REASON)
            ->whereNull('r.reassigned_by');
    }

    /**
     * The inquiries forwarded so far, newest first: the listing, the inquiry number, the inactive owner, the agent who
     * got it, and whether that agent has replied in the chat since.
     *
     * @return list<array<string, mixed>>
     */
    private function forwarded(): array
    {
        $rows = $this->forwardedQuery()
            ->leftJoin('conversations as c', 'c.id', '=', 'r.conversation_id')
            ->leftJoin('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->leftJoin('listings as l', 'l.id', '=', 'ch.type_id')
            ->leftJoin('properties as p', 'p.id', '=', 'l.property_id')
            ->leftJoin('barangays as b', 'b.id', '=', 'p.address_id')
            ->leftJoin('cities as ci', 'ci.id', '=', 'b.city_id')
            ->leftJoin('provinces as pv', 'pv.id', '=', 'ci.province_id')
            ->leftJoin('categories as cat', 'cat.id', '=', 'l.category_id')
            ->leftJoin('users as fu', 'fu.id', '=', 'r.from_agent_user_id')
            ->leftJoin('agents as fa', 'fa.user_id', '=', 'r.from_agent_user_id')
            ->leftJoin('users as tu', 'tu.id', '=', 'r.to_agent_user_id')
            ->leftJoin('agents as ta', 'ta.user_id', '=', 'r.to_agent_user_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'ch.user_id')
            ->orderByDesc('r.id')
            ->limit(self::LIST_LIMIT)
            ->get([
                'r.id', 'r.conversation_id', 'r.to_agent_user_id', 'r.created_at',
                'c.chat_id', 'l.name as listing_name', 'ci.name as city_name', 'pv.name as province_name', 'cat.name as category_name',
                'fu.name as from_account', 'fa.first_name as from_first', 'fa.last_name as from_last',
                'tu.name as to_account', 'ta.first_name as to_first', 'ta.last_name as to_last',
                'cu.name as client_name',
            ]);

        // Replied: a message the receiving agent wrote in that conversation after it was forwarded.
        $replied = $rows->isEmpty() ? collect() : DB::table('messages')
            ->whereIn('conversation_id', $rows->pluck('conversation_id')->filter()->all())
            ->select('conversation_id', 'user_id', DB::raw('MIN(created_at) as first_at'))
            ->groupBy('conversation_id', 'user_id')
            ->get()
            ->groupBy('conversation_id');

        $name = fn ($first, $last, $account) => trim(trim((string) $first).' '.trim((string) $last)) ?: (trim((string) $account) ?: null);

        return $rows->map(function ($r) use ($replied, $name) {
            $reply = ($replied->get($r->conversation_id) ?? collect())
                ->first(fn ($m) => (int) $m->user_id === (int) $r->to_agent_user_id && $m->first_at >= $r->created_at);

            return [
                'id' => (int) $r->id,
                'conversation_id' => (int) $r->conversation_id,
                'chat_id' => $r->chat_id !== null ? (int) $r->chat_id : null,
                'listing' => $r->listing_name,
                'city' => $r->city_name,
                'province' => $r->province_name,
                'category' => $r->category_name,
                'client' => $r->client_name,
                'from_agent' => $name($r->from_first, $r->from_last, $r->from_account),
                'to_agent' => $name($r->to_first, $r->to_last, $r->to_account),
                'forwarded_at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null,
                'replied' => $reply !== null,
            ];
        })->values()->all();
    }
}
