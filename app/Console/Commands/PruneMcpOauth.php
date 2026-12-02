<?php

namespace App\Console\Commands;

use App\Models\McpCall;
use App\Models\McpConnection;
use App\Models\McpOauthRequest;
use App\Models\McpOauthToken;
use App\Services\AiActions\PendingActions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Clears out what signing Claude in leaves behind: sign-in requests that were
 * never answered or never finished, tokens that were spent or ran out long ago,
 * and connections that ended or expired months ago. It also clears the activity
 * list: what the server was asked stays on record for config fhmcp.calls_keep_days
 * (90 days), and the changes Claude prepared that were made, cancelled or ran out
 * long ago. Safe to run twice, and from two servers at once: it only ever deletes
 * what is already dead or old.
 */
class PruneMcpOauth extends Command
{
    protected $signature = 'fhmcp:prune';

    protected $description = 'Delete dead sign-in requests, spent tokens, long-ended connections and old activity';

    public function handle(): int
    {
        // A request is good for minutes; a day later nothing can use it.
        $requests = McpOauthRequest::query()->where('expires_at', '<', now()->subDay())->delete();

        // A pair whose refresh token was spent a week ago, or ran out a week ago, can no longer be told apart from any other.
        $tokens = McpOauthToken::query()
            ->where(fn ($query) => $query->where('rotated_at', '<', now()->subDays(7))->orWhere('refresh_expires_at', '<', now()->subDays(7)))
            ->delete();

        // Ended or expired three months ago; its tokens go with it.
        $connections = McpConnection::query()
            ->where(fn ($query) => $query->where('revoked_at', '<', now()->subDays(90))->orWhere('expires_at', '<', now()->subDays(90)))
            ->delete();

        // What the server was asked, past the days it is kept: a thousand at a time, so the table is never locked for long.
        $cutoff = now()->subDays(max(1, (int) config('fhmcp.calls_keep_days', 90)));
        $calls = 0;

        do {
            $batch = McpCall::query()->where('created_at', '<', $cutoff)->orderBy('id')->limit(1000)->delete();
            $calls += $batch;
        } while ($batch === 1000);

        // What was prepared for a person to confirm: what ran out is marked so, and what has been over for three months goes.
        // The table may not be there yet on a server that has not migrated.
        $changes = 0;

        if (Schema::hasTable('mcp_pending_actions')) {
            $actions = app(PendingActions::class);
            $actions->sweep();
            $changes = $actions->prune(90);
        }

        $this->info("Deleted {$requests} sign-in requests, {$tokens} token pairs, {$connections} connections, {$calls} old calls and {$changes} old changes.");

        return self::SUCCESS;
    }
}
