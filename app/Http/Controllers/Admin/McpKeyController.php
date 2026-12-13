<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mcp\Support\McpKeys;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\McpUrl;
use App\Models\Agent;
use App\Models\McpCall;
use App\Models\McpKey;
use App\Models\TeamAgent;
use App\Models\User;
use App\Services\McpActivity\CallLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Admin: the keys of the MCP server (Claude reading FH's numbers), from the
 * dashboard (System Settings > AI access). Admin role only, see routes/api.php.
 * What the server is, and why a key can only read: docs/mcp.md.
 *
 * A key is shown ONCE, in the answer that makes it (never cached), and nowhere
 * else: only its hash is stored, so the list has the key's first characters and
 * nothing that could be used. An admin makes a key for any admin, team leader
 * or active agent (a key acts as its person: an agent's sees only their own
 * numbers, a team leader's their team). Who made and who revoked a key is on
 * the key, and every tool call is in mcp_calls (GET /admin/mcp-calls).
 */
class McpKeyController extends Controller
{
    /** GET /admin/mcp-keys: every key, newest first, and what a client needs to connect. */
    public function index(): JsonResponse
    {
        $keys = McpKey::query()->with('user.role', 'user.agent', 'creator')->orderByDesc('id')->limit(300)->get();

        $calls = McpCall::query()
            ->where('created_at', '>=', now()->subDays(7))
            ->whereIn('mcp_key_id', $keys->pluck('id'))
            ->selectRaw('mcp_key_id, count(*) as n')
            ->groupBy('mcp_key_id')
            ->pluck('n', 'mcp_key_id');

        return response()->json([
            'data' => $keys->map(fn (McpKey $key): array => $this->present($key, (int) ($calls[$key->id] ?? 0)))->values(),
            'server' => [
                'url' => McpUrl::server(),
                'max_keys' => (int) config('fhmcp.max_keys', 3),
                'default_days' => (int) config('fhmcp.default_days', 30),
                'max_days' => (int) config('fhmcp.max_days', 90),
                // The kinds of person the new-key dialog can search for; a dialog that does not find
                // this (an older API) falls back to its own two choices.
                'pickers' => ['admin', 'team_leader', 'agent'],
            ],
        ]);
    }

    /** POST /admin/mcp-keys: make a key. The key is in this answer and never again. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:80'],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('fhmcp.max_days', 90)],
            // No end date: it works until it is revoked. Instead of days, never with them.
            'permanent' => ['sometimes', 'boolean'],
        ]);

        $admin = $request->user();
        $person = isset($data['user_id']) ? User::query()->with('role', 'agent')->find($data['user_id']) : $admin;

        if ($person === null) {
            return response()->json(['message' => 'There is no such person.', 'errors' => ['user_id' => ['There is no such person.']]], 422);
        }

        // A key for anyone who has a role here: an admin, a team leader or an active agent.
        if (McpRole::of($person) === null) {
            return response()->json(['message' => 'A key can be made for an admin, a team leader or an active agent.', 'errors' => ['user_id' => ['A key can be made for an admin, a team leader or an active agent.']]], 422);
        }

        try {
            $issued = McpKeys::issue($person, $data['name'], $data['days'] ?? null, $admin, (bool) ($data['permanent'] ?? false));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['name' => [$e->getMessage()]]], 422);
        }

        return response()->json([
            'key' => $issued['key'],
            'url' => McpUrl::server(),
            'data' => $this->present($issued['record']->load('user.role', 'user.agent', 'creator')),
        ], 201, ['Cache-Control' => 'no-store, private']);
    }

    /** DELETE /admin/mcp-keys/{id}: switch a key off. It stops working on its next request. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $key = McpKey::query()->with('user.role', 'user.agent', 'creator')->find($id);

        if ($key === null) {
            return response()->json(['message' => 'There is no such key.'], 404);
        }

        McpKeys::revoke($key, $request->user());

        return response()->json(['data' => $this->present($key->refresh()->load('user.role', 'user.agent', 'creator'))]);
    }

    /**
     * GET /admin/mcp-keys/people?kind=&q=: who a key can be made for, by name or email.
     * kind is admin, team_leader or agent (agent when left out). Admins and team leaders are
     * few, so they list without a search; agents are thousands, so they need two letters.
     */
    public function people(Request $request): JsonResponse
    {
        $kind = in_array($request->query('kind'), ['admin', 'team_leader'], true) ? (string) $request->query('kind') : 'agent';
        $text = trim((string) $request->query('q', ''));
        $like = '%'.addcslashes($text, '%_\\').'%';

        $people = match ($kind) {
            'admin' => $this->admins($request, $text, $like),
            'team_leader' => $this->teamLeaders($text, $like),
            default => mb_strlen($text) < 2 ? collect() : $this->agents($like),
        };

        return response()->json(['data' => $people->values()]);
    }

    /** @return Collection<int, array<string, mixed>> admins, the signed-in one first */
    private function admins(Request $request, string $text, string $like): Collection
    {
        return User::query()
            ->with('role', 'agent')
            ->whereHas('role', fn ($role) => $role->where('name', 'admin'))
            ->when($text !== '', fn ($query) => $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('email', 'like', $like)))
            ->orderBy('name')
            ->limit(25)
            ->get()
            ->filter(fn (User $user): bool => McpRole::of($user) === McpRole::Admin)
            ->map(fn (User $user): array => [
                'user_id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => McpRole::Admin->value,
                'you' => $user->id === $request->user()->id,
            ])
            ->sortByDesc('you');
    }

    /** @return Collection<int, array<string, mixed>> people who lead an active team that the reports can see */
    private function teamLeaders(string $text, string $like): Collection
    {
        return TeamAgent::query()
            ->with(['agent.user.role', 'agent.user.agent', 'team:id,name'])
            ->where('is_leader', true)
            ->where('status', 'active')
            ->whereHas('team', fn ($team) => $team->where('status', 'active'))
            ->whereHas('agent', fn ($agent) => $agent->where('status', 'active'))
            ->when($text !== '', fn ($query) => $query->whereHas('agent', fn ($agent) => $agent->where(fn ($q) => $q
                ->where('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $like)->orWhere('email', 'like', $like)))))
            ->limit(200)
            ->get()
            ->filter(fn (TeamAgent $row): bool => $row->agent?->user !== null && McpRole::of($row->agent->user) === McpRole::TeamLeader)
            ->groupBy(fn (TeamAgent $row): int => (int) $row->agent->user->id)
            ->map(fn (Collection $rows): array => [
                'user_id' => $rows->first()->agent->user->id,
                'name' => $rows->first()->agent->user->name,
                'email' => $rows->first()->agent->user->email,
                'role' => McpRole::TeamLeader->value,
                'team' => $rows->map(fn (TeamAgent $row): string => (string) $row->team?->name)->filter()->unique()->join(', '),
            ])
            ->sortBy('name')
            ->take(25);
    }

    /** @return Collection<int, array<string, mixed>> active agents who do not lead a team (those are found as team leaders) */
    private function agents(string $like): Collection
    {
        return Agent::query()
            ->with('user.role', 'user.agent')
            ->where('status', 'active')
            ->where(fn ($query) => $query
                ->whereHas('user', fn ($user) => $user->where('name', 'like', $like)->orWhere('email', 'like', $like))
                ->orWhere('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like))
            ->orderBy('last_name')
            ->limit(10)
            ->get()
            ->filter(fn (Agent $agent): bool => $agent->user !== null && McpRole::of($agent->user) === McpRole::Agent)
            ->map(fn (Agent $agent): array => [
                'user_id' => $agent->user->id,
                'name' => $agent->user->name,
                'email' => $agent->user->email,
                'role' => McpRole::Agent->value,
            ]);
    }

    /**
     * GET /admin/mcp-calls?outcome=&tool=&person=&ai=&role=&q=&days=&sort=&dir=&page=&per_page=: what the AI was asked,
     * newest first unless sorted otherwise, a page at a time, with how many calls each outcome has within the rest of
     * what was asked for. (`limit` is what the first version of the list sent, and still works as a page size.)
     */
    public function calls(Request $request, CallLog $log): JsonResponse
    {
        $data = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'outcome' => ['nullable', Rule::in(CallLog::OUTCOMES)],
            'tool' => ['nullable', 'string', 'max:80'],
            'person' => ['nullable', 'integer', 'min:1'],
            'ai' => ['nullable', Rule::in(CallLog::AIS)],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'role' => ['nullable', Rule::in(CallLog::ROLES)],
            'q' => ['nullable', 'string', 'max:'.CallLog::SEARCH_MAX],
            'sort' => ['nullable', Rule::in(array_keys(CallLog::SORTS))],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        return response()->json($log->page($data, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? $data['limit'] ?? 50)));
    }

    /**
     * GET /admin/mcp-calls/{id}: one call as the list shows it, with what the AI was told back when its text was kept
     * (every tool's, since the answers' migration). Read when a call's details are opened, so the list does not carry every answer.
     */
    public function call(int $id, CallLog $log): JsonResponse
    {
        $one = $log->one($id);

        abort_if($one === null, 404);

        return response()->json($one);
    }

    /**
     * A key as the dashboard shows it: never the key itself, nor its hash.
     *
     * @return array<string, mixed>
     */
    private function present(McpKey $key, int $calls = 0): array
    {
        $user = $key->user;

        return [
            'id' => $key->id,
            'name' => $key->name,
            'key_start' => $key->prefix.'…',
            'state' => $key->state(),
            'person' => $user === null ? null : ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            // What the key can do right now: null once its person may no longer use the server.
            'acts_as' => $user === null ? null : McpRole::of($user)?->value,
            'created_by' => $key->creator === null ? null : ['id' => $key->creator->id, 'name' => $key->creator->name],
            'created_at' => $key->created_at?->toIso8601String(),
            // Null for a permanent key.
            'expires_at' => $key->expires_at?->toIso8601String(),
            'last_used_at' => $key->last_used_at?->toIso8601String(),
            'revoked_at' => $key->revoked_at?->toIso8601String(),
            'calls_7d' => $calls,
        ];
    }
}
