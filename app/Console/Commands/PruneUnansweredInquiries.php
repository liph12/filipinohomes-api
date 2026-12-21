<?php

namespace App\Console\Commands;

use App\Services\Inquiry\InquiryAutoApprovalService;
use App\Services\Inquiry\UnansweredInquiryPruner;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Clears out old listing inquiries nobody on our side ever answered: a soft delete, so nothing is erased.
 * The rule, and why the chat and its conversations are both marked, is in App\Services\Inquiry\UnansweredInquiryPruner.
 *
 *   php artisan inquiries:prune-unanswered                      what it would clear out (September 2026 and older)
 *   php artisan inquiries:prune-unanswered --force              clear them out
 *   php artisan inquiries:prune-unanswered --force --limit=500  in batches
 *   php artisan inquiries:prune-unanswered --before=2026-09-01  another cutoff: sent before that day, Philippine time
 *
 * Like agents:deactivate-dormant it only reports unless --force: a cleared-out inquiry leaves its client's inbox, its
 * agent's inbox, the admin lists and the inquiry counts of the reports, for thousands of rows at once. It is run by hand
 * and is not scheduled.
 */
class PruneUnansweredInquiries extends Command
{
    protected $signature = 'inquiries:prune-unanswered
                            {--before=2026-10-01 : Clear out inquiries sent before this day, Philippine time. The default is September 2026 and older.}
                            {--force : Apply the changes. Without it the run only reports.}
                            {--limit=0 : Stop after this many inquiries (0 = no cap), to go in batches.}';

    protected $description = 'Soft delete old listing inquiries nobody on our side ever answered (reports only unless --force).';

    public function handle(UnansweredInquiryPruner $pruner): int
    {
        $date = trim((string) $this->option('before'));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            $this->error('--before takes a day as YYYY-MM-DD, for example 2026-10-01.');

            return self::INVALID;
        }

        $before = UnansweredInquiryPruner::cutoff($date);
        // A day that has not begun would take in every unanswered inquiry up to this minute, yesterday's included.
        if ($before->greaterThan(Carbon::now())) {
            $this->error("--before={$date} has not begun yet. Give today or an earlier day.");

            return self::INVALID;
        }

        $force = (bool) $this->option('force');
        $limit = max(0, (int) $this->option('limit'));
        $day = $this->day($before);
        $summary = $pruner->summary($before);
        $total = $summary['total'];

        if ($total === 0) {
            $this->info("No unanswered listing inquiries sent before {$day}. Nothing to do.");

            return self::SUCCESS;
        }

        $this->line(sprintf('%s sent before %s (Philippine time) with no reply from our side.', $this->count($total, 'listing inquiry', 'listing inquiries'), $day));
        $this->line(sprintf('Sent between %s and %s.', $this->day($summary['oldest']), $this->day($summary['newest'])));
        $this->newLine();
        $this->table(['Status', 'Inquiries'], collect($summary['by_status'])->map(fn ($n, $status) => [$status, $n])->values()->all());
        $this->line(sprintf(
            'Left alone: %d that someone answered, %d where the client wrote again on or after %s.',
            $summary['kept_answered'],
            $summary['kept_followed_up'],
            $day,
        ));

        if (! $force) {
            $this->sample($pruner, $before, $total);
            $this->newLine();
            $this->warn('Dry run: nothing was changed.');
            $this->line('A cleared-out inquiry leaves the inbox of its client and its agent, the admin lists and the inquiry counts in the reports.');
            $this->line(sprintf('Re-run with --force (and --limit=N to go in batches) to clear out %s.', $this->count($total, 'inquiry', 'inquiries')));

            return self::SUCCESS;
        }

        $done = $pruner->prune($before, $limit);

        $this->newLine();
        $this->info(sprintf(
            'Cleared out %s (%s), marked deleted at %s UTC.',
            $this->count($done['chats'], 'inquiry', 'inquiries'),
            $this->count($done['conversations'], 'conversation', 'conversations'),
            $done['deleted_at'],
        ));
        $this->line('Nothing was erased: every row of this run carries that deleted_at, which is how the run can be undone.');

        if ($total > $done['chats']) {
            $this->line(sprintf('%d still to go. Re-run to continue.', $total - $done['chats']));
        }

        Log::info('Unanswered inquiries cleared out', [
            'before' => $before->toDateTimeString(),
            'chats' => $done['chats'],
            'conversations' => $done['conversations'],
            'deleted_at' => $done['deleted_at'],
            'matched' => $total,
        ]);

        return self::SUCCESS;
    }

    private function sample(UnansweredInquiryPruner $pruner, Carbon $before, int $total): void
    {
        $rows = $pruner->sample($before);
        if ($rows === []) {
            return;
        }

        $this->newLine();
        $this->table(
            ['Inquiry', 'Sent', 'Status', 'Listing'],
            array_map(fn ($r) => ['#'.$r->id, $this->day($r->created_at), $r->status ?? 'none', Str::limit((string) ($r->listing ?? 'listing removed'), 50)], $rows),
        );

        if ($total > count($rows)) {
            $this->line(sprintf('… and %d more.', $total - count($rows)));
        }
    }

    /** A stored (UTC) time as a Philippine day: "30 Sep 2026". */
    private function day(Carbon|string|null $at): string
    {
        if ($at === null) {
            return 'unknown';
        }

        return Carbon::parse($at, config('app.timezone'))->setTimezone(InquiryAutoApprovalService::TIMEZONE)->format('j M Y');
    }

    private function count(int $n, string $one, string $many): string
    {
        return number_format($n).' '.($n === 1 ? $one : $many);
    }
}
