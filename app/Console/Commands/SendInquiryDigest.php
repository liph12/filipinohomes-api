<?php

namespace App\Console\Commands;

use App\Mail\InquiryDigestMailer;
use App\Services\Reports\InquiryDigestService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sends the daily listing-inquiry report: yesterday's inquiries (a Manila day) on the listings of the agents a
 * person looks after, to every secretary (the agents of their office region) and every team leader (the members
 * of the teams they lead). Scheduled at midnight in Manila, when the day it reports has just ended
 * (routes/console.php). See InquiryDigestService.
 *
 * Nobody is written to about a day with nothing in it: a person whose agents had no inquiry gets no email.
 *
 * A person is sent a day's report once: a second run for the same day skips those already sent (a cache mark per
 * person and day), so a retry after a failure, or a second scheduler host, does not send twice. --force sends
 * again.
 *
 * To look before it sends:
 *   --dry-run        prints who would get what and sends nothing
 *   {email}          sends the reports to this address instead of the people they are for (at most --limit of
 *                    them, 2 unless said), and marks nobody as sent
 */
class SendInquiryDigest extends Command
{
    protected $signature = 'reports:send-inquiry-digest
        {email? : Test: send the reports to this address instead of their recipients}
        {--date= : The Manila day to report, Y-m-d (default: yesterday)}
        {--dry-run : Print who would get what; send nothing}
        {--limit=2 : With {email}: the most reports to send}
        {--force : Send again to people already sent this day}';

    protected $description = "Email yesterday's listing inquiries to each secretary (their region's agents) and team leader (their team).";

    public function handle(InquiryDigestService $digest): int
    {
        $date = $this->day();

        if ($date === null) {
            $this->error('--date must be a day like 2026-12-03.');

            return self::FAILURE;
        }

        $label = Carbon::parse($date, InquiryDigestService::TZ)->format('M j, Y');
        $day = $digest->build($date);
        $test = $this->argument('email');
        $dry = (bool) $this->option('dry-run');

        $sent = 0;
        $failed = 0;
        $skipped = 0;
        $empty = 0;
        $table = [];

        foreach ($digest->recipients() as $person) {
            $report = $digest->reportFor($day, $person['agent_user_ids']);

            if ($report['totals']['all'] === 0) {
                $empty++;

                continue;
            }

            $table[] = [$person['role'], $person['name'], $person['scope'], count($person['agent_user_ids']), $report['totals']['all'], $report['totals']['unanswered']];

            if ($dry) {
                continue;
            }

            if ($test !== null && $sent >= max(1, (int) $this->option('limit'))) {
                continue;
            }

            $mark = 'inquiry-digest:'.$date.':'.$person['role'].':'.$person['user_id'];

            // Claimed before the send, so two runs at once cannot both send; given back if the send fails.
            if ($test === null && ! $this->option('force') && ! Cache::add($mark, 1, now()->addDays(3))) {
                $skipped++;

                continue;
            }

            try {
                Mail::to($test ?? $person['email'])->send(new InquiryDigestMailer(
                    report: $report,
                    dateLabel: $label,
                    scope: $person['scope'],
                    role: $person['role'],
                    recipientName: $person['name'],
                    subjectSuffix: $test === null ? null : ' [test for '.$person['name'].', '.now(InquiryDigestService::TZ)->format('g:i:s A').']',
                ));
                $sent++;
            } catch (\Throwable $e) {
                $failed++;

                if ($test === null) {
                    Cache::forget($mark);
                }

                Log::warning('Inquiry digest send failed', ['user_id' => $person['user_id'], 'role' => $person['role'], 'error' => $e->getMessage()]);
            }
        }

        if ($dry || $this->output->isVerbose()) {
            $this->table(['Role', 'Name', 'For', 'Agents', 'Inquiries', 'Not answered'], $table);
        }

        $summary = "Inquiry report for {$label}: ".($dry ? count($table).' would be sent' : "sent {$sent}, failed {$failed}, already sent {$skipped}").", nothing to report for {$empty}.";
        Log::info('Inquiry digest run finished', ['date' => $date, 'dry_run' => $dry, 'test' => $test !== null, 'sent' => $sent, 'failed' => $failed, 'already_sent' => $skipped, 'nothing_to_report' => $empty]);
        $this->info($summary);

        return $failed > 0 && $sent === 0 ? self::FAILURE : self::SUCCESS;
    }

    /** The Manila day to report: --date, or yesterday. Null when --date is not a day. */
    private function day(): ?string
    {
        $asked = $this->option('date');

        if ($asked === null || $asked === '') {
            return now(InquiryDigestService::TZ)->subDay()->toDateString();
        }

        if (! is_string($asked) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $asked)) {
            return null;
        }

        try {
            $day = Carbon::createFromFormat('Y-m-d', $asked, InquiryDigestService::TZ);
        } catch (\Throwable) {
            return null;
        }

        return $day !== null && $day->toDateString() === $asked ? $asked : null;
    }
}
