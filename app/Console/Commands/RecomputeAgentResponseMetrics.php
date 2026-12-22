<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Services\Agent\AgentCachePurger;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RecomputeAgentResponseMetrics extends Command
{
    protected $signature = 'agents:recompute-response-metrics {--agent= : Limit recomputation to a single agent id}';

    protected $description = 'Recompute response-time metrics (median first reply, SLA hit rate, unanswered rate) for each agent over a rolling 30-day window.';

    private const WINDOW_DAYS = 30;
    private const UNANSWERED_THRESHOLD_DAYS = 7;
    private const SLA_THRESHOLD_SECONDS = 3600;

    public function handle(): int
    {
        $cutoff = Carbon::now()->subDays(self::WINDOW_DAYS);
        $unansweredThreshold = Carbon::now()->subDays(self::UNANSWERED_THRESHOLD_DAYS);

        $query = Agent::query()->whereNotNull('user_id');
        if ($agentId = $this->option('agent')) {
            $query->where('id', $agentId);
        }

        $processed = 0;
        $query->chunkById(200, function ($agents) use ($cutoff, $unansweredThreshold, &$processed) {
            foreach ($agents as $agent) {
                $this->recomputeForAgent($agent, $cutoff, $unansweredThreshold);
                $processed++;
            }
        });

        // response_speed feeds the /agents directory sort order — one
        // directory-wide purge after the run, not a purge per agent (this
        // touches every agent hourly; per-agent purges here is exactly the
        // thundering-herd Agent::saved was deliberately NOT hooked to avoid).
        app(AgentCachePurger::class)->purgeDirectory();

        $this->info("Recomputed response metrics for {$processed} agent(s).");
        return self::SUCCESS;
    }

    private function recomputeForAgent(Agent $agent, Carbon $cutoff, Carbon $unansweredThreshold): void
    {
        $userId = $agent->user_id;

        // The agent's wait starts when the inquiry was approved, or when a secretary handed it to them: the agent who took
        // it over is not blamed for the wait the first one caused. (A server not yet migrated has no reassigned_at.)
        $start = Schema::hasColumn('conversations', 'reassigned_at') ? 'COALESCE(c.reassigned_at, c.reviewed_at)' : 'c.reviewed_at';

        $convs = DB::table('conversations as c')
            ->leftJoin('messages as m', function ($join) use ($start) {
                $join->on('m.conversation_id', '=', 'c.id')
                    ->whereRaw("m.created_at > {$start}")
                    ->whereColumn('m.user_id', '=', 'c.agent_user_id')
                    ->whereIn('m.status', ['active', 'updated']);
            })
            ->where('c.agent_user_id', $userId)
            ->whereNotNull('c.reviewed_at')
            ->whereRaw("{$start} >= ?", [$cutoff])
            ->select('c.id', DB::raw("{$start} as reviewed_at"), DB::raw('MIN(m.created_at) as first_reply_at'))
            ->groupBy('c.id', DB::raw($start))
            ->get();

        $deltas = [];
        $sampleSize = 0;
        $within1h = 0;
        $unanswered = 0;

        foreach ($convs as $conv) {
            $reviewedAt = Carbon::parse($conv->reviewed_at);

            if ($conv->first_reply_at === null) {
                if ($reviewedAt->lessThan($unansweredThreshold)) {
                    $unanswered++;
                    $sampleSize++;
                }
                // else: still in flight (<7d old, no reply yet) — exclude entirely
                continue;
            }

            $secs = (int) $reviewedAt->diffInSeconds(Carbon::parse($conv->first_reply_at));
            $deltas[] = $secs;
            $sampleSize++;
            if ($secs <= self::SLA_THRESHOLD_SECONDS) {
                $within1h++;
            }
        }

        $median = null;
        if (!empty($deltas)) {
            sort($deltas);
            $count = count($deltas);
            $mid = intdiv($count, 2);
            if ($count % 2 === 1) {
                $median = $deltas[$mid];
            } else {
                $median = ($deltas[$mid - 1] + $deltas[$mid]) / 2;
            }
        }

        // Not an edit of the agent: leave updated_at alone. Saved hourly for every agent, it stamped them all as
        // changed every hour, which the website's agent sitemap gives Google as each profile's last change.
        $agent->timestamps = false;
        $agent->forceFill([
            'median_first_response_seconds' => $median !== null ? (int) round($median) : null,
            'within_1h_response_pct'        => $sampleSize > 0
                ? round(100 * $within1h / $sampleSize, 2)
                : null,
            'unanswered_response_pct'       => $sampleSize > 0
                ? round(100 * $unanswered / $sampleSize, 2)
                : null,
            'response_sample_size'          => $sampleSize,
            'response_metrics_window_days'  => self::WINDOW_DAYS,
            'response_metrics_updated_at'   => Carbon::now(),
        ])->save();
    }
}
