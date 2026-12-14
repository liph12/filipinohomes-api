<?php

namespace App\Services;

use App\Mail\SiteUpdatesDigestMailer;
use App\Models\SiteUpdate;
use App\Models\User;
use App\Support\LeftCompany;
use App\Support\SiteUpdateAudience;
use App\Support\SiteUpdateStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The monthly "What's new" digest: who is in it, the queue, and the paced send.
 *
 * Two steps, the NATCON split (an outbox that is filled once and drained a few at a time), because 6,000 emails in one run
 * would hit the sending limit of the accounts that also carry sign-in codes:
 *
 *   queue()  on the 1st: one row per person who has at least one update from last month they have not opened, in
 *            site_update_digest_sends (unique per period and person, so a second run queues nobody twice);
 *   drain()  every few minutes: claims queued rows, sends a handful, and stops for the day at the daily cap.
 *
 * It stops the whole run at the first error that is about the sending ACCOUNT (a limit, a block, a login problem): the
 * row goes back to the queue untouched and the rest wait for the next run. An error about one address ends that address.
 *
 * Who: active agents (SiteUpdateAudience), not seen for under `stale_days`, with an address, not a seeded staff account.
 * What: the entries of that month whose audience includes them and that they have not opened (a receipt with `seen_at`),
 * checked again at send time, so someone who read everything meanwhile is skipped, not emailed.
 */
final class SiteUpdateDigest
{
    /** A row left "sending" this long (a run that died mid-send) goes back to the queue. */
    private const STALE_CLAIM_MINUTES = 15;

    public function __construct(private AuditMailService $audit, private MailHealthService $health) {}

    /** The month before this one, in Manila, as "2026-11". */
    public static function previousPeriod(): string
    {
        return now('Asia/Manila')->startOfMonth()->subMonth()->format('Y-m');
    }

    public static function isPeriod(string $period): bool
    {
        return (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period);
    }

    public static function label(string $period): string
    {
        return Carbon::createFromFormat('!Y-m', $period, 'Asia/Manila')->format('F Y');
    }

    /** The month as UTC instants, [start, end). */
    public static function bounds(string $period): array
    {
        $start = Carbon::createFromFormat('!Y-m', $period, 'Asia/Manila')->startOfMonth();

        return [$start->copy()->utc(), $start->copy()->addMonth()->utc()];
    }

    /**
     * The entries of the month that are meant for agents: live, published in that month, for agents or team leaders.
     *
     * @return Collection<int, SiteUpdate>
     */
    public function entries(string $period): Collection
    {
        [$from, $to] = self::bounds($period);

        return SiteUpdate::query()
            ->visibleTo(['agent', 'team_leader'])
            ->where('site_updates.published_at', '>=', $from)
            ->where('site_updates.published_at', '<', $to)
            ->orderBy('site_updates.published_at')
            ->get();
    }

    /**
     * Who would get the month's digest: user id => address (lowercased).
     *
     * @return array<int, string>
     */
    public function recipients(string $period): array
    {
        $found = [];
        $cutoff = now()->subDays((int) config('updates.digest.stale_days', 90));

        foreach ($this->entries($period) as $entry) {
            $rows = SiteUpdateStats::people($entry, 'not_seen')
                ->where('r.name', 'agent')
                ->where('u.last_online_at', '>=', $cutoff)
                ->whereNotNull('u.email')
                ->where('u.email', '<>', '')
                // The seeded staff accounts (staff.secretary@…) are for testing the roles.
                ->where('u.email', 'not like', 'staff.%')
                ->get();

            foreach ($rows as $row) {
                $found[(int) $row->user_id] = strtolower(trim((string) $row->email));
            }
        }

        return $found;
    }

    /** Fill the queue for the month. Returns how many people were newly queued. */
    public function queue(string $period): int
    {
        $queued = 0;
        $now = now();

        foreach (array_chunk($this->recipients($period), 500, true) as $chunk) {
            $rows = [];
            foreach ($chunk as $userId => $email) {
                $rows[] = ['period' => $period, 'user_id' => $userId, 'email' => $email, 'status' => 'queued', 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now];
            }
            $queued += (int) DB::table('site_update_digest_sends')->insertOrIgnore($rows);
        }

        return $queued;
    }

    /**
     * What a person has not opened of the month: the entries they could see (their audience, an account that was already
     * there), with no `seen_at` of theirs.
     *
     * @return Collection<int, SiteUpdate>
     */
    public function unseenFor(User $user, string $period): Collection
    {
        $keys = SiteUpdateAudience::keysFor($user, 'agent');
        [$from, $to] = self::bounds($period);

        return SiteUpdate::query()
            ->visibleTo($keys)
            ->leftJoin('site_update_receipts as dr', function ($join) use ($user) {
                $join->on('dr.site_update_id', '=', 'site_updates.id')->where('dr.user_id', '=', $user->id);
            })
            ->whereNull('dr.seen_at')
            ->where('site_updates.published_at', '>=', $from)
            ->where('site_updates.published_at', '<', $to)
            ->when($user->created_at, fn ($q) => $q->where('site_updates.published_at', '>=', $user->created_at))
            ->orderBy('site_updates.published_at')
            ->select('site_updates.*')
            ->get();
    }

    /**
     * Send what the queue allows right now.
     *
     * @return array{sent: int, skipped: int, failed: int, retry: int, stopped: ?string, budget: int, remaining: int}
     */
    public function drain(string $period): array
    {
        $cfg = (array) config('updates.digest');
        $out = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'retry' => 0, 'stopped' => null, 'budget' => 0, 'remaining' => 0];

        // A run that died after claiming a row would leave it "sending" forever.
        DB::table('site_update_digest_sends')
            ->where('status', 'sending')
            ->where('updated_at', '<', now()->subMinutes(self::STALE_CLAIM_MINUTES))
            ->update(['status' => 'queued', 'updated_at' => now()]);

        $dayStart = now('Asia/Manila')->startOfDay()->utc();
        $sentToday = DB::table('site_update_digest_sends')->where('status', 'sent')->where('sent_at', '>=', $dayStart)->count();
        $out['budget'] = max(0, min((int) ($cfg['per_run'] ?? 20), (int) ($cfg['daily_cap'] ?? 300) - $sentToday));
        $maxAttempts = (int) ($cfg['max_attempts'] ?? 3);

        // One try per address per run: a failed one goes back to the queue for the NEXT run, not straight to the front of this one.
        $tried = [];

        for ($i = 0; $i < $out['budget']; $i++) {
            $row = DB::table('site_update_digest_sends')
                ->where('period', $period)->where('status', 'queued')->where('attempts', '<', $maxAttempts)
                ->whereNotIn('id', $tried)
                ->orderBy('id')->first();
            if (! $row) {
                break;
            }
            $tried[] = $row->id;

            // Claimed by a status flip that only one run can win.
            $claimed = DB::table('site_update_digest_sends')->where('id', $row->id)->where('status', 'queued')
                ->update(['status' => 'sending', 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
            if ($claimed !== 1) {
                continue;
            }

            $user = User::query()->find($row->user_id);
            $entries = $user && ! LeftCompany::isLeftUserId($user->id) && $this->isActiveAgent($user)
                ? $this->unseenFor($user, $period)
                : collect();

            if ($entries->isEmpty()) {
                $this->mark($row->id, 'skipped');
                $out['skipped']++;

                continue;
            }

            $mail = $this->mailFor($user, $entries, $period);

            try {
                Mail::to($row->email)->send($mail);
                DB::table('site_update_digest_sends')->where('id', $row->id)->update(['status' => 'sent', 'sent_at' => now(), 'error' => null, 'updated_at' => now()]);
                $out['sent']++;
            } catch (Throwable $e) {
                $this->audit->recordFailure($e, class_basename(SiteUpdatesDigestMailer::class), [$row->email], $mail->envelope()->subject);
                $reason = $this->health->classify($e->getMessage());
                Log::warning('Updates digest send failed', ['user_id' => $row->user_id, 'reason' => $reason, 'error' => $e->getMessage()]);

                if (in_array($reason, MailHealthService::ACCOUNT_LEVEL, true)) {
                    // About the sending account, not this person: back in the queue, attempt not counted, and nobody
                    // else is tried this run (the next one finds out whether the account is back).
                    DB::table('site_update_digest_sends')->where('id', $row->id)->update([
                        'status' => 'queued', 'attempts' => DB::raw('attempts - 1'), 'error' => mb_substr($reason.': '.$e->getMessage(), 0, 300), 'updated_at' => now(),
                    ]);
                    $out['stopped'] = $reason;

                    break;
                }

                $final = $reason === 'recipient' || ((int) $row->attempts + 1) >= $maxAttempts;
                DB::table('site_update_digest_sends')->where('id', $row->id)->update([
                    'status' => $final ? 'failed' : 'queued', 'error' => mb_substr($reason.': '.$e->getMessage(), 0, 300), 'updated_at' => now(),
                ]);
                $out[$final ? 'failed' : 'retry']++;
            }
        }

        $out['remaining'] = DB::table('site_update_digest_sends')->where('period', $period)->where('status', 'queued')->count();

        return $out;
    }

    /**
     * One preview email to an address, built from the first person in the queue (or the first recipient): the real
     * layout and content, with the size of the real send in the subject. Marks nobody sent.
     */
    public function sample(string $to, string $period): bool
    {
        $recipients = $this->recipients($period);
        if ($recipients === []) {
            return false;
        }

        $user = User::query()->find(array_key_first($recipients));
        $entries = $user ? $this->unseenFor($user, $period) : collect();
        if (! $user || $entries->isEmpty()) {
            return false;
        }

        $mail = $this->mailFor($user, $entries, $period, '[TEST: '.number_format(count($recipients)).' people would get this] ');

        try {
            Mail::to($to)->send($mail);

            return true;
        } catch (Throwable $e) {
            $this->audit->recordFailure($e, class_basename(SiteUpdatesDigestMailer::class), [$to], $mail->envelope()->subject);
            Log::warning('Updates digest sample failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /** @param  Collection<int, SiteUpdate>  $entries */
    private function mailFor(User $user, Collection $entries, string $period, string $prefix = ''): SiteUpdatesDigestMailer
    {
        $first = trim((string) strtok((string) $user->name, ' '));

        return new SiteUpdatesDigestMailer(
            $first !== '' ? $first : 'there',
            $entries->map(fn (SiteUpdate $u) => ['title' => $u->title, 'summary' => $u->summary, 'where_to_find' => $u->where_to_find, 'kind' => $u->kind])->values()->all(),
            self::label($period),
            rtrim((string) env('FRONTEND_URL', 'https://filipinohomes.com'), '/').'/agent/whats-new',
            $prefix,
        );
    }

    private function isActiveAgent(User $user): bool
    {
        return DB::table('agents')->where('user_id', $user->id)->whereNull('deleted_at')->where('status', 'active')->exists();
    }

    private function mark(int|string $id, string $status): void
    {
        DB::table('site_update_digest_sends')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
    }
}
