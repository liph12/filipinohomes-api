<?php

namespace App\Services\McpActivity;

use App\Mcp\Support\McpAudit;
use App\Models\McpCall;
use App\Services\McpOAuth\OAuthClients;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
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

    /** The roles a call can be made in (McpRole). */
    public const ROLES = ['admin', 'team_leader', 'agent'];

    /** What the list can be sorted by, and the column each one is (`when` is the id: they rise together). */
    public const SORTS = [
        'id' => 'mcp_calls.id',
        'when' => 'mcp_calls.id',
        'who' => 'users.name',
        'tool' => 'mcp_calls.tool',
        'result' => 'mcp_calls.outcome',
        'took' => 'mcp_calls.duration_ms',
    ];

    /** The longest search text that is used. */
    public const SEARCH_MAX = 100;

    /** The most tools the picker offers (the server has fewer than this; names that are not its own are one label). */
    private const TOOLS_MAX = 100;

    /** Whether the sign-in tables, which say which AI a call came through, are there yet (a host not migrated has none). */
    private ?bool $knowsConnections = null;

    /**
     * @param  array{outcome?: string|null, tool?: string|null, person?: int|null, ai?: string|null, days?: int|null, role?: string|null, q?: string|null, sort?: string|null, dir?: string|null}  $filters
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
        $this->withNames($query);

        $column = self::SORTS[$filters['sort'] ?? 'id'] ?? 'mcp_calls.id';
        $direction = ($filters['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $query->orderBy($column, $direction);

        // Ties (the same person, tool, result or time) keep the newest first, so a page always holds the same rows.
        if ($column !== 'mcp_calls.id') {
            $query->orderByDesc('mcp_calls.id');
        }

        $rows = $query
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
     * One call as the list shows it, with the text it was told back when that was kept: for its details, opened from
     * the list or from a link (?act_call=). Null when there is no such call (it may have been pruned).
     *
     * @return array{call: array<string, mixed>, answer: string|null}|null
     */
    public function one(int $callId): ?array
    {
        $call = $this->withNames(McpCall::query()->where('mcp_calls.id', $callId))->first();

        return $call === null ? null : ['call' => $this->present($call), 'answer' => $this->answer($callId)];
    }

    /**
     * The calls with who asked, the key, the AI they came through, the summary of the answer and whether its text was
     * kept (never the text itself).
     *
     * @param  Builder<McpCall>  $query
     * @return Builder<McpCall>
     */
    private function withNames(Builder $query): Builder
    {
        $query->leftJoin('users', 'users.id', '=', 'mcp_calls.user_id')->leftJoin('mcp_keys', 'mcp_keys.id', '=', 'mcp_calls.mcp_key_id');

        if ($this->knowsConnections()) {
            $query->leftJoin('mcp_connections', 'mcp_connections.id', '=', 'mcp_calls.mcp_connection_id');
        }

        $answers = McpAudit::answersReady();

        if ($answers) {
            $query->leftJoin('mcp_call_answers', 'mcp_call_answers.mcp_call_id', '=', 'mcp_calls.id');
        }

        return $query->select(
            'mcp_calls.id', 'mcp_calls.created_at', 'mcp_calls.user_id', 'mcp_calls.role', 'mcp_calls.tool', 'mcp_calls.outcome',
            'mcp_calls.error', 'mcp_calls.arguments', 'mcp_calls.duration_ms', 'mcp_calls.bytes',
            'users.name as user_name', 'mcp_keys.name as key_name',
            $this->knowsConnections() ? 'mcp_connections.client_id as client_id' : new Expression('null as client_id'),
            $answers ? 'mcp_calls.summary as summary' : new Expression('null as summary'),
            $answers ? new Expression('(mcp_call_answers.mcp_call_id is not null) as has_answer') : new Expression('0 as has_answer'),
        );
    }

    /**
     * The text the AI was told back for a call, or null when none was kept (an older call, a tool that keeps none:
     * McpTool::keepsAnswer, a host that has not run the migration). Read when a call's details are opened.
     */
    private function answer(int $callId): ?string
    {
        if (! McpAudit::answersReady()) {
            return null;
        }

        $text = DB::table('mcp_call_answers')->where('mcp_call_id', $callId)->value('text');

        return is_string($text) ? $text : null;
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

        if (! empty($filters['role'])) {
            $query->where('mcp_calls.role', (string) $filters['role']);
        }

        $this->search($query, trim((string) ($filters['q'] ?? '')));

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

    /**
     * Every word of the search must be found in who asked, the tool, what was asked, the error or the summary. "#229" (or
     * a bare number) also finds that call.
     *
     * @param  Builder<McpCall>  $query
     */
    private function search(Builder $query, string $text): void
    {
        $text = mb_substr($text, 0, self::SEARCH_MAX);

        if ($text === '') {
            return;
        }

        if (preg_match('/^#?(\d{1,12})$/', $text, $id) === 1) {
            $query->where('mcp_calls.id', (int) $id[1]);

            return;
        }

        $summary = McpAudit::answersReady();

        // "!" escapes % and _ in the words, said in the query itself so MySQL and SQLite read it the same way.
        $like = "like ? escape '!'";

        foreach (array_slice(preg_split('/\s+/', $text) ?: [], 0, 6) as $word) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%';

            $query->where(function (Builder $match) use ($like, $pattern, $summary): void {
                $match->whereRaw("mcp_calls.tool {$like}", [$pattern])
                    ->orWhereRaw("cast(mcp_calls.arguments as char) {$like}", [$pattern])
                    ->orWhereRaw("mcp_calls.error {$like}", [$pattern])
                    ->orWhereIn('mcp_calls.user_id', fn ($users) => $users->select('id')->from('users')->whereRaw("name {$like}", [$pattern]));

                if ($summary) {
                    $match->orWhereRaw("mcp_calls.summary {$like}", [$pattern]);
                }
            });
        }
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
            // A short line about what was told back ("25 rows, 1,784 in all"), and whether its text can be opened.
            'summary' => $call->getAttribute('summary'),
            'has_answer' => (bool) $call->getAttribute('has_answer'),
        ];
    }
}
