<?php

namespace App\Console\Commands;

use App\Mail\AdminMorningBriefMailer;
use App\Models\User;
use App\Services\AuditMailService;
use App\Services\Reports\Digest\MorningBrief;
use App\Services\Reports\Digest\MorningBriefSettings;
use App\Services\Reports\Executive\ReportRange;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails every admin their morning brief (MorningBrief): what is waiting for them, what is not running as it should, and
 * yesterday's inquiries by office region. Scheduled each morning at the Manila time an admin chose (routes/console.php); it
 * does nothing while the setting is off. Admins are the users with the admin role and an email address; the System Users
 * mute is not honored, as for the other digests (it exists to stop inquiry notifications).
 *
 * What may leave the server is config('digests.send_mode'), exactly as for the daily inquiry summary: off reports who WOULD
 * get one, whitelist sends to the test addresses only, live sends to the admins, each claimed per admin and day in a store
 * both hosts share. With {email} it sends one sample (that admin's own brief, if the address is an admin's) to that address
 * only, bypassing the setting and the mode: the settings card's "Send test to me".
 */
class SendMorningBrief extends Command
{
    protected $signature = 'reports:send-morning-brief
        {email? : Send one sample to this address only (test mode)}
        {--force : Run although the setting is off (the server\'s send mode still applies)}
        {--dry-run : Resolve and report, send nothing}';

    protected $description = 'Email every admin the morning brief (or one sample to an address).';

    public function handle(MorningBrief $briefs, MorningBriefSettings $settings, AuditMailService $audit): int
    {
        $mode = (string) config('digests.send_mode', 'off');

        if (! in_array($mode, ['off', 'whitelist', 'live'], true)) {
            $this->error("Unknown DIGEST_SEND_MODE '{$mode}'. Expected off, whitelist or live.");

            return self::FAILURE;
        }

        if ($only = $this->argument('email')) {
            return $this->sample((string) $only, $briefs);
        }

        if (! $settings->settings()['enabled'] && ! $this->option('force')) {
            $this->info('The morning brief is switched off in System Settings — skipping.');

            return self::SUCCESS;
        }

        $admins = User::query()->where('role_id', 1)->whereNotNull('email')->where('email', '<>', '')->orderBy('id')->get(['id', 'name', 'email']);
        $dry = (bool) $this->option('dry-run') || $mode === 'off';
        $whitelist = (array) config('digests.test_recipients');

        if ($mode === 'whitelist' && ! $dry && $whitelist === []) {
            $this->error('DIGEST_SEND_MODE=whitelist but DIGEST_TEST_RECIPIENTS is empty.');

            return self::FAILURE;
        }

        if ($dry) {
            $this->warn($mode === 'off' ? 'DIGEST_SEND_MODE=off — nothing will be sent.' : 'Dry run — nothing will be sent.');

            foreach ($admins as $admin) {
                $this->line("  {$admin->name} <{$admin->email}>");
            }

            $this->info('Morning brief: '.$admins->count().' admin(s), 0 sent (dry run).');

            return self::SUCCESS;
        }

        $shared = $briefs->shared();
        $today = now(ReportRange::TZ)->toDateString();
        $store = Cache::store((string) config('digests.claim_store', 'database'));
        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($admins as $admin) {
            $name = trim((string) $admin->name) ?: 'Boss';

            if ($mode === 'whitelist') {
                foreach ($whitelist as $to) {
                    $this->deliver($to, new AdminMorningBriefMailer($briefs->forAdmin((int) $admin->id, $shared), $name, "[TEST for {$admin->email}] "), $audit) ? $sent++ : $failed++;
                }

                continue;
            }

            $claim = "digest:brief:{$today}:{$admin->id}";

            try {
                if (! $store->add($claim, 1, now()->addDays(2))) {
                    $skipped++;

                    continue;
                }
            } catch (Throwable $e) {
                // Without the claim a second host could send it too: better not sent than sent twice.
                $failed++;
                Log::warning('Morning brief claim failed', ['error' => $e->getMessage()]);

                continue;
            }

            try {
                $sentOne = $this->deliver((string) $admin->email, new AdminMorningBriefMailer($briefs->forAdmin((int) $admin->id, $shared), $name), $audit);
            } catch (Throwable $e) {
                $sentOne = false;
                Log::warning('Morning brief could not be built', ['admin' => $admin->id, 'error' => $e->getMessage()]);
            }

            if ($sentOne) {
                $sent++;
            } else {
                $failed++;
                $store->forget($claim);
            }
        }

        Log::info('Morning brief run finished', ['mode' => $mode, 'sent' => $sent, 'skipped_already_sent' => $skipped, 'failed' => $failed]);
        $this->info("Morning brief: sent {$sent}, already sent {$skipped}, failed {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function sample(string $to, MorningBrief $briefs): int
    {
        $admin = User::query()->where('role_id', 1)->where('email', $to)->first(['id', 'name', 'email']);

        try {
            Mail::to($to)->send(new AdminMorningBriefMailer(
                $briefs->forAdmin((int) ($admin->id ?? 0), $briefs->shared()),
                trim((string) ($admin->name ?? '')) ?: 'Boss',
                '[SAMPLE] ',
            ));
        } catch (Throwable $e) {
            Log::warning('Morning brief sample failed', ['error' => $e->getMessage()]);
            $this->error('Send failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Sample morning brief sent to {$to}.");

        return self::SUCCESS;
    }

    private function deliver(string $to, AdminMorningBriefMailer $mail, AuditMailService $audit): bool
    {
        try {
            Mail::to($to)->send($mail);

            return true;
        } catch (Throwable $e) {
            Log::warning('Morning brief send failed', ['error' => $e->getMessage()]);
            $audit->recordFailure($e, class_basename(AdminMorningBriefMailer::class), [$to], $mail->envelope()->subject);

            return false;
        }
    }
}
