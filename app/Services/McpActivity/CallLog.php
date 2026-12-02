<?php

namespace App\Services\McpActivity;

use App\Models\McpCall;
use App\Services\McpOAuth\OAuthClients;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Schema;

/**
 * What the MCP server was asked, for the activity list on System Settings > AI access: newest first, a page at a
 * time, narrowed by outcome, tool, person, which AI and how many days back. The counts say how many calls each
 * outcome has within everything else asked for (the outcome filter aside), so the list can say "3 refused" before
 * anyone presses it.
 *
 * Outcomes: ok; refused (a rule said no: a limit, a role, a state); error (a mistake in the arguments, or something
 * that went wrong on our side); denied (a tool that was never offered to the caller).
 */
final class CallLog
{
    public const OUTCOMES = ['ok', 'refused', 'error', 'denied'];

    /** Claude, ChatGPT, or a key (a call made with a key, not through a person's own sign-in). */
    public const AIS = ['claude', 'chatgpt', 'key'];

    /** The most tools the picker offers (the server has fewer than this; names that are not its own are one label). */
    private const TOOLS_MAX = 100;

    /** Whether the sign-in tables, which say which AI a call came through, are there yet (a host not migrated has none). */
    private ?bool $knowsConnections = null;

    /**
     * @param  array{outcome?: string|null, tool?: string|null, person?: int|null, ai?: string|null, days?: int|null}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array{total: int, page: int, per_page: int, last_page: int}, counts: array<string, int>, tools: list<string>}
     */
    public function page(array $filters, int $page, int $perPage): array
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);

        $counts = array_fill_keys(self::OUTCOMES, 0);

        foreach ($this->narrowed($filters)->reorder()->selectRaw('mcp_calls.outcome as outcome, count(*) as n')->groupBy('mcp_calls.outcome')->get() as $row) {
            $counts[(string) $row->outcome] = (int) $row->n;
        }

        // The tools asked for within everything else, for the picker (the tool filter itself aside).
        $tools = $this->narrowed(array_diff_key($filters, ['tool' => true]))->reorder()->distinct()->orderBy('mcp_calls.tool')->limit(self::TOOLS_MAX)->pluck('mcp_calls.tool')->map(fn ($tool): string => (string) $tool)->values()->all();

        $query = $this->narrowed($filters);

        if (($filters['outcome'] ?? null) !== null) {
            $query->where('mcp_calls.outcome', $filters['outcome']);
        }

        $total = (clone $query)->reorder()->count();

        // The names are only needed for the rows that are shown, so only this query joins for them.
        $query->leftJoin('users', 'users.id', '=', 'mcp_calls.user_id')->leftJoin('mcp_keys', 'mcp_keys.id', '=', 'mcp_calls.mcp_key_id');

        if ($this->knowsConnections()) {
            $query->leftJoin('mcp_connections', 'mcp_connections.id', '=', 'mcp_calls.mcp_connection_id');
        }

        $rows = $query
            ->select('mcp_calls.*', 'users.name as user_name', 'mcp_keys.name as key_name', $this->knowsConnections() ? 'mcp_connections.client_id as client_id' : new Expression('null as client_id'))
            ->orderByDesc('mcp_calls.id')
            ->forPage($page, $perPage)
            ->get();

        return [
            'data' => $rows->map(fn (McpCall $call): array => $this->present($call))->values()->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => max(1, (int) ceil($total / $perPage))],
            'counts' => $counts,
            'tools' => $tools,
        ];
    }

    /**
     * Everything asked for except the outcome.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<McpCall>
     */
    private function narrowed(array $filters): Builder
    {
        $query = McpCall::query();

        if (! empty($filters['tool'])) {
            $query->where('mcp_calls.tool', (string) $filters['tool']);
        }

        if (! empty($filters['person'])) {
            $query->where('mcp_calls.user_id', (int) $filters['person']);
        }

        if (! empty($filters['days'])) {
            $query->where('mcp_calls.created_at', '>=', now()->subDays((int) $filters['days']));
        }

        // Without the sign-in tables every call is a key's, so no call is Claude's or ChatGPT's and all of them are keys'.
        match ($filters['ai'] ?? null) {
            OAuthClients::PROVIDER_CLAUDE, OAuthClients::PROVIDER_CHATGPT => $this->knowsConnections()
                ? $query->whereIn('mcp_calls.mcp_connection_id', fn ($connections) => $connections->select('id')->from('mcp_connections')->whereIn('client_id', OAuthClients::clientsOf((string) $filters['ai'])))
                : $query->whereRaw('1 = 0'),
            'key' => $this->knowsConnections() ? $query->whereNull('mcp_calls.mcp_connection_id') : null,
            default => null,
        };

        return $query;
    }

    private function knowsConnections(): bool
    {
        return $this->knowsConnections ??= Schema::hasTable('mcp_connections') && Schema::hasColumn('mcp_calls', 'mcp_connection_id');
    }

    /** @return array<string, mixed> */
    private function present(McpCall $call): array
    {
        $client = $call->getAttribute('client_id');
        $provider = $client === null ? null : OAuthClients::providerOf((string) $client);

        return [
            'id' => $call->id,
            'at' => $call->created_at?->toIso8601String(),
            'person' => ['id' => $call->user_id, 'name' => $call->getAttribute('user_name')],
            'role' => $call->role,
            'tool' => $call->tool,
            'outcome' => $call->outcome,
            'error' => $call->error,
            'arguments' => $call->arguments,
            // Which AI asked: a person's own sign-in is Claude's or ChatGPT's; anything else was made with a key.
            'ai' => $provider === null ? ['id' => 'key', 'name' => 'Key', 'app' => $call->getAttribute('key_name')] : ['id' => $provider, 'name' => OAuthClients::providerName($provider), 'app' => OAuthClients::name((string) $client)],
            'key_name' => $call->getAttribute('key_name'),
            'duration_ms' => $call->duration_ms,
            'bytes' => $call->bytes,
        ];
    }
}
