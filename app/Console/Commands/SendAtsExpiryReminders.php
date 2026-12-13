<?php

namespace App\Console\Commands;

use App\Mail\AtsExpiryMailer;
use App\Models\Agent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * Reminds agents that the Authority to Sell (ATS) of a listing is about to expire, and tells them the day it does.
 *
 * STAGES. How many days ahead comes from `listings.ats_reminder_days` (env ATS_REMINDER_DAYS, e.g. "30,14,7"); the
 * default is the one reminder there has always been, a week ahead. Stage 0, the notice on the expiry day itself, is
 * always there.
 *
 * ONE EMAIL PER AGENT PER RUN, listing every ATS of theirs that reached a stage, most urgent first. It used to be one
 * email per listing: an agent with twenty listings got twenty emails, and the sending account has a daily limit.
 *
 * WHO IS REMINDED. Only about a listing somebody can still act on and that is still on the site: public, not deleted,
 * the property still available (not sold / rented / leased), an ATS file on record, and an agent who can sign in. A
 * switched-off agent (resigned, terminated, inactive, deactivated) cannot renew anything, so they are skipped and
 * counted; an admin's own listings are reminded whatever their agent row says (Agent::isBlocked's rule).
 *
 * NEVER TWICE, AND A MISSED DAY IS CAUGHT UP. `ats_reminder_log` keeps which stage was sent for which expiry date. A
 * stage is due from its day until CATCH_UP_DAYS later, so a day the scheduler missed is made up the next day, and the
 * first run with an empty log does not mail every listing inside the whole window at once. When two stages are due
 * for one listing, only the nearest is sent and both are marked handled. Before the table exists (it arrives with a
 * migration run by hand) the command works as it always did: the exact day only, no catch-up.
 *
 * Everything is read with plain queries: loading a Property or a Listing model writes (an expired ATS is flipped, a
 * lapsed featured flag is cleared), and --dry-run has to write nothing at all.
 */
class SendAtsExpiryReminders extends Command
{
    public const LOG_TABLE = 'ats_reminder_log';

    /** A stage stays due this many days after its own day, when the log can vouch that it was not sent yet. */
    public const CATCH_UP_DAYS = 2;

    protected $signature = 'ats:expiry-reminders
        {--dry-run : Only count what would be sent, per stage: no email, nothing written}';

    protected $description = 'Email agents about the Authority to Sell of their listings: some days before it expires (ATS_REMINDER_DAYS) and on the day it does. One email per agent.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $today = Carbon::today();
        $stages = self::stages();
        $hasLog = Schema::hasTable(self::LOG_TABLE);
        $window = $hasLog ? self::CATCH_UP_DAYS : 0;

        $rows = $this->candidates($today, max([0, ...$stages]), $window);
        $logged = $hasLog ? $this->logged($rows->pluck('property_id')->unique()->values()->all()) : [];

        $skipped = 0;        // listings whose agent is switched off
        $byAgent = [];       // agent id => ['email', 'name', 'role', 'items' => [...]]

        foreach ($rows as $row) {
            $expires = Carbon::parse($row->ats_expiration_date)->startOfDay();
            $daysLeft = (int) $today->diffInDays($expires, false);
            $date = $expires->toDateString();

            $due = [];
            foreach ([0, ...$stages] as $stage) {
                if (! self::stageIsDue($stage, $daysLeft, (string) $row->ats_status, $window)) {
                    continue;
                }
                if (isset($logged["{$row->property_id}|{$stage}|{$date}"])) {
                    continue;
                }
                $due[] = $stage;
            }

            if ($due === []) {
                continue;
            }

            if (trim((string) $row->email) === '') {
                continue;
            }

            // A switched-off agent can't renew anything — EnsureAgentActive blocks them — so don't nag. An admin's own
            // listings still get the reminder (the rule of Agent::isBlocked, from the columns already read).
            if (Agent::isBlockedStatus($row->agent_status) && $row->role !== 'admin') {
                $skipped++;
                if (! $dry) {
                    Log::info('ATS expiry email skipped — agent is not active', [
                        'listing_id' => $row->listing_id, 'agent_status' => $row->agent_status,
                    ]);
                }

                continue;
            }

            sort($due);
            $stage = $due[0]; // the nearest one is the one worth saying; the others are marked handled with it

            $byAgent[(int) $row->agent_id] ??= [
                'email' => trim((string) $row->email),
                'name' => (string) ($row->user_name ?: 'Agent'),
                'role' => $row->role === 'admin' ? 'admin' : 'agent',
                'items' => [],
            ];
            $byAgent[(int) $row->agent_id]['items'][] = [
                'listing_id' => (int) $row->listing_id,
                'property_id' => (int) $row->property_id,
                'stage' => $stage,
                'handled' => $due,
                'date' => $date,
                'mode' => $stage === 0 ? 'expired' : 'soon',
                'title' => (string) $row->listing_name,
                'code' => (string) $row->listing_code,
                'expires' => $expires->format('F j, Y'),
                'days_left' => $daysLeft,
                'photo' => self::firstPhoto($row->featured_photo),
                'remarks' => $row->ats_remarks !== null && trim((string) $row->ats_remarks) !== '' ? (string) $row->ats_remarks : null,
            ];
        }

        // Most urgent agent first, so a cap never leaves an expired ATS waiting behind a 30-day reminder.
        foreach ($byAgent as &$agent) {
            usort($agent['items'], fn (array $a, array $b) => [$a['days_left'], $a['listing_id']] <=> [$b['days_left'], $b['listing_id']]);
        }
        unset($agent);
        uasort($byAgent, fn (array $a, array $b) => $a['items'][0]['days_left'] <=> $b['items'][0]['days_left']);

        $max = max(1, (int) config('listings.ats_reminder_max_emails', 100));

        if ($dry) {
            return $this->report($byAgent, $stages, $skipped, $max, $hasLog);
        }

        $sent = 0;
        $listings = 0;
        $perStage = [];
        $left = 0;

        foreach ($byAgent as $agentId => $agent) {
            if ($sent >= $max) {
                $left++;

                continue;
            }

            $items = $hasLog ? $this->claim($agent['items']) : $agent['items'];

            if ($items === []) {
                continue; // another run took them a moment ago
            }

            try {
                Mail::to($agent['email'])->send(new AtsExpiryMailer(
                    agentName: $agent['name'],
                    items: array_map(fn (array $i) => [
                        'mode' => $i['mode'], 'title' => $i['title'], 'code' => $i['code'], 'expires' => $i['expires'],
                        'days_left' => $i['days_left'], 'photo' => $i['photo'], 'remarks' => $i['remarks'],
                        'url' => 'https://filipinohomes.com/'.$agent['role'].'/create-listing?edit='.$i['listing_id'],
                    ], $items),
                    listingsUrl: 'https://filipinohomes.com/'.($agent['role'] === 'admin' ? 'admin/listings-projects/my-listings' : 'agent/my-listings'),
                ));
            } catch (\Throwable $e) {
                // Not sent: give the stages back, so the next run (inside the catch-up window) tries again.
                if ($hasLog) {
                    $this->release($items);
                }
                Log::warning('ATS expiry email failed', ['agent_id' => $agentId, 'error' => $e->getMessage()]);

                continue;
            }

            $sent++;
            $listings += count($items);
            foreach ($items as $i) {
                $perStage[$i['stage']] = ($perStage[$i['stage']] ?? 0) + 1;
            }

            Log::info('ATS expiry email sent', [
                'agent_id' => $agentId, 'to' => $agent['email'], 'listing_ids' => array_column($items, 'listing_id'),
            ]);
        }

        $soon = array_sum(array_diff_key($perStage, [0 => true]));
        $expired = $perStage[0] ?? 0;

        $this->info("ATS reminders sent — emails: {$sent} (one per agent) for {$listings} listing(s); expiring soon: {$soon}, expired: {$expired}; skipped (agent not active): {$skipped}.");

        if ($left > 0) {
            $this->warn("{$left} agent(s) were left for the next run: this run stops at {$max} emails (ATS_REMINDER_MAX_EMAILS)."
                .($hasLog ? '' : ' Without the '.self::LOG_TABLE.' table there is no catch-up, so those are not retried.'));
        }

        return self::SUCCESS;
    }

    /**
     * The days-ahead stages, from the setting: unique whole days from 1 to 365, nearest first. A value nobody can read
     * ("soon", "") falls back to the one reminder a week ahead, so a typo never silences every reminder.
     *
     * @return list<int>
     */
    public static function stages(): array
    {
        $raw = config('listings.ats_reminder_days', '7');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);

        $days = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part !== '' && ctype_digit($part) && (int) $part >= 1 && (int) $part <= 365) {
                $days[(int) $part] = true;
            }
        }

        $days = array_keys($days);
        sort($days);

        return $days === [] ? [7] : $days;
    }

    /**
     * Whether a stage applies to an ATS with this many days left. Stage 0 is the expiry day (the model treats the date
     * itself as expired, so the status may be either); a days-ahead stage needs a still-approved ATS whose date has not
     * come. With the log, a stage stays due for $window more days (the catch-up).
     */
    public static function stageIsDue(int $stage, int $daysLeft, string $status, int $window): bool
    {
        if ($stage === 0) {
            return $daysLeft <= 0 && $daysLeft >= -$window && in_array($status, ['approve', 'expired'], true);
        }

        return $status === 'approve' && $daysLeft >= max(1, $stage - $window) && $daysLeft <= $stage;
    }

    /** Every listing whose ATS date falls where some stage could be due, with what the email and the gates need. */
    private function candidates(Carbon $today, int $ahead, int $window): Collection
    {
        return DB::table('listings as l')
            ->join('properties as p', 'p.id', '=', 'l.property_id')
            ->join('agents as a', 'a.id', '=', 'l.agent_id')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->whereNull('l.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereNull('a.deleted_at')
            ->where('l.visibility', 'public')
            ->where('p.status', 'active')
            ->where('p.has_ats_files', 1)
            ->whereIn('p.ats_status', ['approve', 'expired'])
            ->whereNotNull('p.ats_expiration_date')
            ->whereDate('p.ats_expiration_date', '>=', $today->copy()->subDays($window)->toDateString())
            ->whereDate('p.ats_expiration_date', '<=', $today->copy()->addDays($ahead)->toDateString())
            ->orderBy('l.id')
            ->get([
                'l.id as listing_id', 'l.name as listing_name', 'l.code as listing_code', 'l.featured_photo',
                'p.id as property_id', 'p.ats_status', 'p.ats_expiration_date', 'p.ats_remarks',
                'a.id as agent_id', 'a.status as agent_status', 'u.name as user_name', 'u.email', 'r.name as role',
            ]);
    }

    /**
     * @param  list<int>  $propertyIds
     * @return array<string, true> "property|stage|date" of the reminders already sent
     */
    private function logged(array $propertyIds): array
    {
        $out = [];

        foreach (array_chunk($propertyIds, 1000) as $chunk) {
            foreach (DB::table(self::LOG_TABLE)->whereIn('property_id', $chunk)->get(['property_id', 'stage', 'expiration_date']) as $row) {
                $out[$row->property_id.'|'.$row->stage.'|'.Carbon::parse($row->expiration_date)->toDateString()] = true;
            }
        }

        return $out;
    }

    /**
     * Mark the items' stages as sent BEFORE sending, so two runs can never both mail one. An item whose stage was taken
     * by another run in the meantime is dropped.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function claim(array $items): array
    {
        $mine = [];

        foreach ($items as $item) {
            $row = fn (int $stage) => [
                'property_id' => $item['property_id'], 'stage' => $stage, 'expiration_date' => $item['date'], 'sent_at' => now(),
            ];

            // The stage being sent decides: when its row is already there, somebody else has this one.
            if (DB::table(self::LOG_TABLE)->insertOrIgnore($row($item['stage'])) === 0) {
                continue;
            }

            foreach ($item['handled'] as $stage) {
                if ($stage !== $item['stage']) {
                    DB::table(self::LOG_TABLE)->insertOrIgnore($row($stage));
                }
            }

            $mine[] = $item;
        }

        return $mine;
    }

    /** @param  list<array<string, mixed>>  $items */
    private function release(array $items): void
    {
        foreach ($items as $item) {
            DB::table(self::LOG_TABLE)
                ->where('property_id', $item['property_id'])
                ->whereIn('stage', $item['handled'])
                ->whereDate('expiration_date', $item['date'])
                ->delete();
        }
    }

    /**
     * --dry-run: per stage, how many listings and how many agents; and the emails a real run would send.
     *
     * @param  array<int, array<string, mixed>>  $byAgent
     * @param  list<int>  $stages
     */
    private function report(array $byAgent, array $stages, int $skipped, int $max, bool $hasLog): int
    {
        $this->line('Dry run: nothing is sent and nothing is written.');
        $this->line('Stages: '.implode(', ', array_map(fn (int $s) => "{$s} days", array_reverse($stages))).', and the expiry day.'
            .($hasLog ? '' : ' (No '.self::LOG_TABLE.' table yet: exact days only, no catch-up.)'));

        foreach ([...array_reverse($stages), 0] as $stage) {
            $listings = 0;
            $agents = 0;
            foreach ($byAgent as $agent) {
                $n = count(array_filter($agent['items'], fn (array $i) => $i['stage'] === $stage));
                $listings += $n;
                $agents += $n > 0 ? 1 : 0;
            }
            $label = $stage === 0 ? 'expiry day' : "{$stage} days ahead";
            $this->line("  {$label}: {$listings} listing(s), {$agents} agent(s)");
        }

        $emails = count($byAgent);
        $would = min($emails, $max);
        $this->info("Emails a real run would send: {$would} (one per agent)".($emails > $max ? ", {$emails} are due but a run stops at {$max}" : '')."; skipped (agent not active): {$skipped}.");

        return self::SUCCESS;
    }

    /** First photo of listings.featured_photo (a JSON list, or one URL). */
    private static function firstPhoto(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        $first = is_array($decoded) ? ($decoded[0] ?? null) : $raw;

        return is_string($first) && str_starts_with($first, 'http') ? $first : null;
    }
}
