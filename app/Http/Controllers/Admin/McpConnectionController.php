<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mcp\Support\McpUrl;
use App\Models\McpCall;
use App\Models\McpConnection;
use App\Models\McpKey;
use App\Models\Setting;
use App\Models\User;
use App\Services\McpCapabilities\McpSwitchAudit;
use App\Services\McpOAuth\McpConnections;
use App\Services\McpOAuth\OAuthClients;
use App\Services\McpOAuth\OAuthSwitch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Admin: people's Claude connections and the switch that lets them be made
 * (System Settings > AI access). Admin role only, see routes/api.php.
 * What a connection is, and what the switch does: docs/mcp.md, "Sign-in".
 *
 * An admin can see every connection and end any of them, and end all of them
 * at once; neither is a side effect of the switch, which only decides who may
 * connect and use one. They can also tell everyone who is affected, once, that
 * the address Claude connects to has changed.
 */
class McpConnectionController extends Controller
{
    private const NOTIFIED = 'fhmcp.address_notified';

    /** GET /admin/mcp-oauth: the switch, the address, and who a change of address would touch. */
    public function show(): JsonResponse
    {
        return response()->json($this->state());
    }

    /** PUT /admin/mcp-oauth: set the switch to off, admins or on. It is Claude's, and the master of the others. */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['mode' => ['required', Rule::in(OAuthSwitch::MODES)]]);
        $from = OAuthSwitch::mode();

        OAuthSwitch::set($data['mode']);

        if ($from !== $data['mode']) {
            McpSwitchAudit::record($request->user(), 'People connect their own AI', OAuthSwitch::KEY, $from, $data['mode']);
        }

        return response()->json($this->state());
    }

    /**
     * PUT /admin/mcp-oauth/providers/{provider}: set one AI's own switch (ChatGPT's; Claude's is the one above).
     * It can only narrow the master: a person uses the AI where both allow them.
     */
    public function updateProvider(Request $request, string $provider): JsonResponse
    {
        abort_unless($provider === OAuthClients::PROVIDER_CHATGPT, 404);

        $data = $request->validate(['mode' => ['required', Rule::in(OAuthSwitch::MODES)]]);
        $from = OAuthSwitch::providerMode($provider);

        OAuthSwitch::setProvider($provider, $data['mode']);

        if ($from !== $data['mode']) {
            McpSwitchAudit::record($request->user(), OAuthClients::providerName($provider), OAuthSwitch::CHATGPT_KEY, $from, $data['mode']);
        }

        return response()->json($this->state());
    }

    /** GET /admin/mcp-connections?q=&page=: connections, newest first, a page at a time. */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:80'], 'page' => ['nullable', 'integer', 'min:1']]);

        $text = trim((string) $request->query('q', ''));
        $like = '%'.addcslashes($text, '%_\\').'%';

        $page = McpConnection::query()
            ->with('user:id,name,email')
            ->when($text !== '', fn ($query) => $query->whereHas('user', fn ($user) => $user->where('name', 'like', $like)->orWhere('email', 'like', $like)))
            ->orderByDesc('id')
            ->paginate(25);

        $calls = McpCall::query()
            ->where('created_at', '>=', now()->subDays(7))
            ->whereIn('mcp_connection_id', $page->getCollection()->pluck('id'))
            ->selectRaw('mcp_connection_id, count(*) as n')
            ->groupBy('mcp_connection_id')
            ->pluck('n', 'mcp_connection_id');

        return response()->json([
            'data' => $page->getCollection()->map(fn (McpConnection $connection): array => $this->present($connection, (int) ($calls[$connection->id] ?? 0)))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /**
     * GET /admin/mcp-connections/people: one row for each person who has ever connected an AI, with what their connections
     * add up to. Every person at once (a few hundred at most): the page sorts, filters, counts and pages them itself.
     * Calls are kept 90 days (mcp:prune-oauth), so "all" is the last 90 days.
     */
    public function people(): JsonResponse
    {
        $now = now();
        $week = $now->copy()->subDays(7);
        $month = $now->copy()->subDays(30);
        $active = 'case when revoked_at is null and expires_at > ? then 1 else 0 end';

        $groups = DB::table('mcp_connections')
            ->select('user_id')
            ->selectRaw('count(*) as total')
            ->selectRaw("sum($active) as active", [$now])
            ->selectRaw('min(created_at) as first_connected_at, max(created_at) as last_connected_at, max(last_used_at) as last_used_at, max(id) as latest_id')
            ->groupBy('user_id')
            ->limit(5000)
            ->get();

        $userIds = $groups->pluck('user_id')->all();

        $users = User::query()->whereIn('id', $userIds)->get(['id', 'name', 'email'])->keyBy('id');
        $roles = DB::table('mcp_connections')->whereIn('id', $groups->pluck('latest_id')->all())->pluck('role', 'user_id');

        $apps = DB::table('mcp_connections')
            ->select('user_id', 'client_id')
            ->selectRaw('count(*) as total')
            ->selectRaw("sum($active) as active", [$now])
            ->groupBy('user_id', 'client_id')
            ->get()
            ->groupBy('user_id');

        $calls = DB::table('mcp_calls as k')
            ->join('mcp_connections as c', 'c.id', '=', 'k.mcp_connection_id')
            ->select('c.user_id')
            ->selectRaw('sum(case when k.created_at >= ? then 1 else 0 end) as d7', [$week])
            ->selectRaw('sum(case when k.created_at >= ? then 1 else 0 end) as d30', [$month])
            ->selectRaw('count(*) as total')
            ->groupBy('c.user_id')
            ->get()
            ->keyBy('user_id');

        $rows = $groups->map(function ($g) use ($users, $roles, $apps, $calls): array {
            $user = $users->get($g->user_id);
            $call = $calls->get($g->user_id);

            return [
                'user_id' => (int) $g->user_id,
                'name' => $user?->name,
                'email' => $user?->email,
                'role' => $roles->get($g->user_id),
                'connections' => (int) $g->total,
                'active' => (int) $g->active,
                'apps' => collect($apps->get($g->user_id, []))->map(fn ($a): array => [
                    'client' => OAuthClients::name($a->client_id),
                    'provider' => OAuthClients::providerOf($a->client_id),
                    'connections' => (int) $a->total,
                    'active' => (int) $a->active,
                ])->sortByDesc('active')->values()->all(),
                'first_connected_at' => self::iso($g->first_connected_at),
                'last_connected_at' => self::iso($g->last_connected_at),
                'last_used_at' => self::iso($g->last_used_at),
                'calls_7d' => (int) ($call->d7 ?? 0),
                'calls_30d' => (int) ($call->d30 ?? 0),
                'calls_total' => (int) ($call->total ?? 0),
            ];
        })->values();

        return response()->json(['data' => $rows, 'generated_at' => $now->toIso8601String()]);
    }

    /**
     * GET /admin/mcp-connections/people/{userId}: one person's connections in full, where each was made from (the browser
     * the person said yes in, kept since 2026-12-15), the addresses its requests came from, and what the AI asked lately.
     */
    public function person(int $userId): JsonResponse
    {
        $user = User::query()->find($userId, ['id', 'name', 'email']);
        $connections = McpConnection::query()->where('user_id', $userId)->orderByDesc('id')->get();

        if ($user === null || $connections->isEmpty()) {
            return response()->json(['message' => 'This person has no AI connections.'], 404);
        }

        $ids = $connections->pluck('id')->all();
        $week = now()->subDays(7);
        $month = now()->subDays(30);

        $counts = DB::table('mcp_calls')
            ->whereIn('mcp_connection_id', $ids)
            ->select('mcp_connection_id')
            ->selectRaw('sum(case when created_at >= ? then 1 else 0 end) as d7', [$week])
            ->selectRaw('sum(case when created_at >= ? then 1 else 0 end) as d30', [$month])
            ->selectRaw('count(*) as total, max(created_at) as last_call_at')
            ->groupBy('mcp_connection_id')
            ->get()
            ->keyBy('mcp_connection_id');

        $ips = DB::table('mcp_calls')
            ->whereIn('mcp_connection_id', $ids)
            ->whereNotNull('ip')
            ->select('mcp_connection_id', 'ip')
            ->selectRaw('count(*) as n, max(created_at) as last_at')
            ->groupBy('mcp_connection_id', 'ip')
            ->orderByDesc('n')
            ->get()
            ->groupBy('mcp_connection_id');

        $withSummary = Schema::hasColumn('mcp_calls', 'summary');
        $activity = DB::table('mcp_calls')
            ->whereIn('mcp_connection_id', $ids)
            ->orderByDesc('id')
            ->limit(100)
            ->get(array_merge(['id', 'mcp_connection_id', 'tool', 'outcome', 'error', 'duration_ms', 'ip', 'created_at'], $withSummary ? ['summary'] : []))
            ->map(fn ($c): array => [
                'id' => (int) $c->id,
                'connection_id' => (int) $c->mcp_connection_id,
                'tool' => $c->tool,
                'outcome' => $c->outcome,
                'error' => $c->error,
                'summary' => $c->summary ?? null,
                'duration_ms' => (int) $c->duration_ms,
                'ip' => $c->ip,
                'created_at' => self::iso($c->created_at),
            ])->values();

        $tools = DB::table('mcp_calls')
            ->whereIn('mcp_connection_id', $ids)
            ->where('created_at', '>=', $month)
            ->select('tool')
            ->selectRaw('count(*) as n')
            ->groupBy('tool')
            ->orderByDesc('n')
            ->limit(10)
            ->get()
            ->map(fn ($t): array => ['tool' => $t->tool, 'calls' => (int) $t->n])->values();

        $tracks = McpConnections::tracksSignin();

        return response()->json([
            'person' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'tracks_signin' => $tracks,
            'connections' => $connections->map(function (McpConnection $connection) use ($counts, $ips, $tracks): array {
                $count = $counts->get($connection->id);

                return $this->present($connection, (int) ($count->d7 ?? 0)) + [
                    'kind' => $connection->client_kind,
                    'calls_30d' => (int) ($count->d30 ?? 0),
                    'calls_total' => (int) ($count->total ?? 0),
                    'last_call_at' => self::iso($count->last_call_at ?? null),
                    'signin' => $tracks ? ['ip' => $connection->signin_ip, 'user_agent' => $connection->signin_user_agent] : null,
                    'request_ips' => collect($ips->get($connection->id, []))->take(5)->map(fn ($r): array => [
                        'ip' => $r->ip,
                        'calls' => (int) $r->n,
                        'last_at' => self::iso($r->last_at),
                    ])->values()->all(),
                ];
            })->values(),
            'activity' => $activity,
            'tools' => $tools,
        ]);
    }

    /** POST /admin/mcp-connections/people/{userId}/disconnect: end every connection this person still has. */
    public function disconnectPerson(Request $request, int $userId): JsonResponse
    {
        $ended = 0;

        McpConnection::query()->where('user_id', $userId)->active()->get()->each(function (McpConnection $connection) use ($request, &$ended): void {
            McpConnections::end($connection, $request->user(), McpConnections::ADMIN);
            $ended++;
        });

        return response()->json(['ended' => $ended]);
    }

    /** A stored time (as the database gives it back) in the form the other answers use. */
    private static function iso(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : Carbon::parse((string) $value)->toIso8601String();
    }

    /** DELETE /admin/mcp-connections/{id}: end one. Claude would have to sign in again. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $connection = McpConnection::query()->with('user:id,name,email')->find($id);

        if ($connection === null) {
            return response()->json(['message' => 'There is no such connection.'], 404);
        }

        McpConnections::end($connection, $request->user(), McpConnections::ADMIN);

        return response()->json(['data' => $this->present($connection->refresh()->load('user:id,name,email'))]);
    }

    /** POST /admin/mcp-connections/disconnect-all: end every connection that is still good. */
    public function disconnectAll(Request $request): JsonResponse
    {
        $ended = 0;

        // By id, not by page: ending a connection takes it out of the set being walked, and a page-by-page walk
        // would skip the rows that slide into the pages already passed.
        McpConnection::query()->active()->chunkById(500, function ($connections) use ($request, &$ended): void {
            foreach ($connections as $connection) {
                McpConnections::end($connection, $request->user(), McpConnections::ADMIN);
                $ended++;
            }
        });

        return response()->json(['ended' => $ended]);
    }

    /**
     * POST /admin/mcp-oauth/notify-address-change: a bell notification (and a push) to each person whose
     * Claude was connected at an address that is no longer the current one, and to key holders when an
     * address has been retired. Once for each person for the address that is current.
     */
    public function notifyAddressChange(): JsonResponse
    {
        // One run at a time (on this server; the setting below is what a second server goes by).
        $lock = Cache::lock('fhmcp-address-notify', 120);

        if (! $lock->get()) {
            return response()->json(['message' => 'These are already being sent. Try again in a moment.'], 409);
        }

        try {
            $current = (string) McpUrl::canonical(McpUrl::server());
            $done = json_decode((string) Setting::get(self::NOTIFIED, '{}'), true);
            $done = is_array($done) ? $done : [];
            $already = array_map('intval', (array) ($done[$current] ?? []));
            $told = $already;
            $notified = 0;
            $failed = 0;

            $people = User::query()->whereIn('id', $this->affectedIds())->whereNotIn('id', $already)->get();

            // What is remembered is who was reached, a batch at a time: a person it failed for is asked again next time,
            // and a run that dies halfway does not tell everyone it got to again.
            foreach ($people->chunk(25) as $batch) {
                foreach ($batch as $user) {
                    if (McpConnections::tell($user, 'AI address changed', 'The address your AI assistant connects to has changed. Please connect it again from your portal.', ['type' => 'mcp_address_changed'])) {
                        $told[] = $user->id;
                        $notified++;
                    } else {
                        $failed++;
                    }
                }

                // Only the current address is kept, so a later change starts clean.
                Setting::set(self::NOTIFIED, json_encode([$current => array_values(array_unique($told))]));
            }

            return response()->json(['notified' => $notified, 'already_notified' => count($already), 'failed' => $failed]);
        } finally {
            $lock->release();
        }
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        return [
            'mode' => OAuthSwitch::mode(),
            // The switch is on but the address is not one Claude can sign in to (not https): nothing answers.
            'address_usable' => OAuthSwitch::addressIsUsable(),
            'enabled' => OAuthSwitch::enabled(),
            'address' => McpUrl::server(),
            // For the owner of a Claude Team or Enterprise workspace, who adds the connector for everyone in it.
            'owner_link' => McpUrl::ownerLink(),
            'former_addresses' => array_values((array) config('fhmcp.former_urls', [])),
            'consent_url' => McpUrl::consent(),
            'connections' => [
                'active' => McpConnection::query()->active()->count(),
                'needing_reconnect' => $this->staleConnections()->count(),
            ],
            'affected_people' => count($this->affectedIds()),
            // Each AI's own switch (Claude's is `mode` above) and what it holds; ChatGPT's is set apart, below the master.
            'providers' => $this->providers(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function providers(): array
    {
        $providers = [];

        foreach (OAuthClients::providers() as $id => $name) {
            $clients = OAuthClients::clientsOf($id);

            $providers[] = [
                'id' => $id,
                'name' => $name,
                'mode' => OAuthSwitch::providerMode($id),
                'connections' => [
                    'active' => McpConnection::query()->active()->whereIn('client_id', $clients)->count(),
                    'needing_reconnect' => $this->staleConnections()->whereIn('client_id', $clients)->count(),
                ],
            ];
        }

        return $providers;
    }

    /** Active connections made for an address other than the current one (a connection's address is kept in its canonical form). */
    private function staleConnections(): Builder
    {
        return McpConnection::query()->active()->where('resource', '!=', (string) McpUrl::canonical(McpUrl::server()));
    }

    /**
     * The people an address change touches: those whose connection was made for another address, and, once
     * an address has been retired, everyone who holds a key (they typed the old address into Claude).
     *
     * @return list<int>
     */
    private function affectedIds(): array
    {
        $ids = $this->staleConnections()->distinct()->pluck('user_id');

        if ((array) config('fhmcp.former_urls', []) !== []) {
            $ids = $ids->merge(McpKey::query()->active()->pluck('user_id'));
        }

        return User::query()->whereIn('id', $ids->unique()->values()->all())->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @return array<string, mixed> */
    private function present(McpConnection $connection, int $calls = 0): array
    {
        $user = $connection->user;

        return [
            'id' => $connection->id,
            'person' => $user === null ? null : ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'role' => $connection->role,
            'client' => OAuthClients::name($connection->client_id),
            'provider' => OAuthClients::providerOf($connection->client_id),
            'state' => $connection->state(),
            'needs_reconnect' => $connection->needsReconnect(),
            'created_at' => $connection->created_at?->toIso8601String(),
            'last_used_at' => $connection->last_used_at?->toIso8601String(),
            'expires_at' => $connection->expires_at->toIso8601String(),
            'revoked_at' => $connection->revoked_at?->toIso8601String(),
            'revoked_reason' => $connection->revoked_reason,
            'calls_7d' => $calls,
        ];
    }
}
