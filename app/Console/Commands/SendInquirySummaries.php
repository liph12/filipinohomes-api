<?php

namespace App\Console\Commands;

use App\Mail\InquiryDaySummaryMailer;
use App\Services\AuditMailService;
use App\Services\Reports\Digest\InquiryDaySummary;
use App\Services\Reports\Digest\InquirySummaryRecipients;
use App\Services\Reports\Digest\InquirySummarySettings;
use App\Services\Reports\Executive\ReportRange;
use App\Support\OfficeRegionMap;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails each office region's secretaries (and the extra addresses an admin set) and each team leader yesterday's inquiries
 * (InquiryDaySummary): one email to one person, only for a region or team that had an inquiry. Scheduled each morning at the Manila time an admin chose (routes/console.php); it does
 * nothing while the setting is off.
 *
 * What may leave the server is config('digests.send_mode'): off resolves everything and reports who WOULD get what (the
 * default), whitelist sends one email per region to the test addresses only, live sends to the real recipients. A live
 * send is claimed per region (or team), day and recipient in a store both hosts share, so two schedulers never send the same email
 * twice; a send that failed gives its claim back.
 *
 * With {email} it sends one sample to that address (the settings card's "Send test to me"): the region with the most
 * inquiries on the day, or the latest day within two weeks that had any. It bypasses the setting and the mode, because it
 * can only reach the address it was given.
 */
class SendInquirySummaries extends Command
{
    protected $signature = 'reports:send-inquiry-summaries
        {email? : Send one sample to this address only (test mode)}
        {--date= : The Manila day to summarize (Y-m-d); yesterday by default}
        {--region= : Only this office region}
        {--force : Run although the setting is off (the server\'s send mode still applies)}
        {--dry-run : Resolve and report, send nothing}';

    protected $description = "Email each office region's secretaries yesterday's inquiries (or one sample to an address).";

    public function handle(InquiryDaySummary $summaries, InquirySummaryRecipients $recipients, InquirySummarySettings $settings, AuditMailService $audit): int
    {
        $mode = (string) config('digests.send_mode', 'off');

        if (! in_array($mode, ['off', 'whitelist', 'live'], true)) {
            $this->error("Unknown DIGEST_SEND_MODE '{$mode}'. Expected off, whitelist or live.");

            return self::FAILURE;
        }

        $region = $this->option('region') ? (string) $this->option('region') : null;

        if ($region !== null && ! OfficeRegionMap::isValid($region)) {
            $this->error("'{$region}' is not an office region.");

            return self::FAILURE;
        }

        $date = (string) ($this->option('date') ?: now(ReportRange::TZ)->subDay()->toDateString());

        try {
            ReportRange::between($date, $date);
        } catch (\InvalidArgumentException) {
            $this->error('--date must be a real day like 2026-12-02.');

            return self::FAILURE;
        }

        if ($only = $this->argument('email')) {
            return $this->sample((string) $only, $summaries, $region, $date);
        }

        if (! $settings->settings()['enabled'] && ! $this->option('force')) {
            $this->info('The daily inquiry summary is switched off in System Settings — skipping.');

            return self::SUCCESS;
        }

        $loaded = $summaries->load($date);
        $summary = $summaries->forDay($date, $region, $loaded);
        $dry = (bool) $this->option('dry-run') || $mode === 'off';
        $whitelist = (array) config('digests.test_recipients');

        if ($mode === 'whitelist' && ! $dry && $whitelist === []) {
            $this->error('DIGEST_SEND_MODE=whitelist but DIGEST_TEST_RECIPIENTS is empty.');

            return self::FAILURE;
        }

        if ($dry) {
            $this->warn($mode === 'off' ? 'DIGEST_SEND_MODE=off — nothing will be sent.' : 'Dry run — nothing will be sent.');
        }

        // What goes out: one email per office region (to its secretaries and extra addresses), then one per team leader
        // (their team's cut). With --region only that region.
        $units = [];

        foreach ($summary['regions'] as $key => $data) {
            if ($key !== 'unassigned') {
                $units[] = ['key' => (string) $key, 'title' => $data['label'], 'data' => $data, 'addresses' => $recipients->addressesFor((string) $key)];
            }
        }

        if ($region === null && $settings->settings()['team_leaders']) {
            foreach ($recipients->teamLeaders() as $leader) {
                $data = $summaries->forAgents($date, $leader['agent_user_ids'], $leader['scope'], $loaded);
                $units[] = ['key' => 'team-'.$leader['user_id'], 'title' => $leader['scope'].' (team leader)', 'data' => $data, 'addresses' => [$leader['email']]];
            }
        }

        $sent = 0;
        $skipped = 0;
        $failed = 0;
        $withoutRecipient = 0;
        $emails = 0;
        $short = Carbon::createFromFormat('!Y-m-d', $date)->format('M j');

        foreach ($units as $unit) {
            $key = $unit['key'];
            $data = $unit['data'];
            $addresses = $unit['addresses'];

            if ($data['totals']['received'] === 0) {
                continue;
            }

            if ($addresses === []) {
                $withoutRecipient++;
                $this->warn("  {$unit['title']}: {$data['totals']['received']} inquiries, but nobody to send them to.");

                continue;
            }

            if ($dry) {
                $this->line("  {$unit['title']}: {$data['totals']['received']} inquiries -> ".count($addresses).' recipient(s): '.implode(', ', $addresses));

                continue;
            }

            if ($mode === 'whitelist') {
                $prefix = '[TEST for '.$unit['title'].': '.count($addresses).' recipient(s)] ';

                foreach ($whitelist as $to) {
                    $this->deliver($to, $data, $summary['label'], $short, $prefix, $audit) ? $sent++ : $failed++;
                }

                $emails++;

                continue;
            }

            foreach ($addresses as $to) {
                $claim = "digest:inquiries:{$date}:{$key}:".md5($to);

                try {
                    if (! Cache::store((string) config('digests.claim_store', 'database'))->add($claim, 1, now()->addDays(2))) {
                        $skipped++;

                        continue;
                    }
                } catch (Throwable $e) {
                    // Without the claim a second host could send it too: better not sent than sent twice.
                    $failed++;
                    Log::warning('Inquiry summary claim failed', ['region' => $key, 'error' => $e->getMessage()]);

                    continue;
                }

                if ($this->deliver($to, $data, $summary['label'], $short, '', $audit)) {
                    $sent++;
                } else {
                    $failed++;
                    Cache::store((string) config('digests.claim_store', 'database'))->forget($claim);
                }
            }

            $emails++;
        }

        Log::info('Inquiry summaries run finished', [
            'date' => $date, 'mode' => $mode, 'dry_run' => $dry, 'regions' => $emails,
            'sent' => $sent, 'skipped_already_sent' => $skipped, 'failed' => $failed, 'regions_without_recipient' => $withoutRecipient,
        ]);
        $this->info("Inquiry summaries for {$date}: sent {$sent}, already sent {$skipped}, failed {$failed}, regions with nobody to send to {$withoutRecipient}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** One sample to one address: the busiest region of the day, or of the latest busy day within two weeks. */
    private function sample(string $to, InquiryDaySummary $summaries, ?string $region, string $date): int
    {
        $day = $date;
        $summary = $summaries->forDay($day, $region);

        for ($back = 1; $summary['totals']['received'] === 0 && $back <= 14 && ! $this->option('date'); $back++) {
            $day = Carbon::createFromFormat('!Y-m-d', $date)->subDays($back)->toDateString();
            $summary = $summaries->forDay($day, $region);
        }

        // The group with no office region is never mailed, so it is not what a sample shows.
        $regions = array_filter($summary['regions'], fn (array $data): bool => $data['totals']['received'] > 0 && $data['region'] !== 'unassigned');

        if ($regions === []) {
            $this->error('There were no inquiries in the last two weeks to make a sample from.');

            return self::FAILURE;
        }

        usort($regions, fn (array $a, array $b): int => $b['totals']['received'] <=> $a['totals']['received']);
        $data = $regions[0];

        try {
            Mail::to($to)->send(new InquiryDaySummaryMailer(
                $data,
                $summary['label'],
                Carbon::createFromFormat('!Y-m-d', $day)->format('M j'),
                '[SAMPLE] ',
            ));
        } catch (Throwable $e) {
            Log::warning('Inquiry summary sample failed', ['error' => $e->getMessage()]);
            $this->error('Send failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Sample sent to {$to}: {$data['label']}, {$data['totals']['received']} inquiries on {$day}.");

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $data */
    private function deliver(string $to, array $data, string $dateLabel, string $short, string $prefix, AuditMailService $audit): bool
    {
        $mail = new InquiryDaySummaryMailer($data, $dateLabel, $short, $prefix);

        try {
            Mail::to($to)->send($mail);

            return true;
        } catch (Throwable $e) {
            Log::warning('Inquiry summary send failed', ['region' => $data['region'], 'error' => $e->getMessage()]);
            $audit->recordFailure($e, class_basename(InquiryDaySummaryMailer::class), [$to], $mail->envelope()->subject);

            return false;
        }
    }
}
