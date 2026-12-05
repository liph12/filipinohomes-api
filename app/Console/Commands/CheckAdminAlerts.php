<?php

namespace App\Console\Commands;

use App\Mail\AdminAlertMailer;
use App\Models\User;
use App\Services\AuditMailService;
use App\Services\McpSystem\SystemStatusReader;
use App\Services\Reports\Digest\MorningBrief;
use App\Services\Reports\Digest\MorningBriefSettings;
use App\Support\SharedInbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Looks at how the website is doing (SystemStatusReader, the same reading as fh_system_status and the morning brief) every ten
 * minutes and emails the admins when something has gone wrong that cannot wait for the morning: the queue has stopped, or
 * email is running on its second account. Each problem is mailed once, then not again for six hours however often it is seen.
 * When email is down altogether an email cannot say so: the push alert (MailDownAlertService) is the signal for that.
 *
 * One email for all the admins, the same text to each: To is the shared inbox and the admins are BCC, as every admin
 * fan-out is (SharedInbox). It does nothing while "Urgent alerts" is off in System Settings, and what may leave the server is
 * config('digests.send_mode') as for the other digests.
 */
class CheckAdminAlerts extends Command
{
    /** How long a problem is not mailed again once it has been. */
    public const REPEAT_HOURS = 6;

    protected $signature = 'alerts:check
        {--force : Run although urgent alerts are off (the server\'s send mode still applies)}
        {--dry-run : Resolve and report, send nothing}';

    protected $description = 'Email the admins when the queue has stopped or email is on its fallback account.';

    public function handle(SystemStatusReader $status, MorningBriefSettings $settings, AuditMailService $audit): int
    {
        $mode = (string) config('digests.send_mode', 'off');

        if (! in_array($mode, ['off', 'whitelist', 'live'], true)) {
            $this->error("Unknown DIGEST_SEND_MODE '{$mode}'. Expected off, whitelist or live.");

            return self::FAILURE;
        }

        if (! $settings->settings()['alerts_enabled'] && ! $this->option('force')) {
            return self::SUCCESS;
        }

        $alerts = array_values(array_filter(MorningBrief::problems($status->status()), fn (array $problem): bool => $problem['alert']));

        if ($alerts === []) {
            $this->info('Nothing to alert about.');

            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry-run') || $mode === 'off';
        $whitelist = (array) config('digests.test_recipients');

        if ($mode === 'whitelist' && ! $dry && $whitelist === []) {
            $this->error('DIGEST_SEND_MODE=whitelist but DIGEST_TEST_RECIPIENTS is empty.');

            return self::FAILURE;
        }

        $admins = User::query()->where('role_id', 1)->whereNotNull('email')->where('email', '<>', '')->pluck('email')->map(fn ($email) => strtolower(trim((string) $email)))
            // The seeded staff mailbox (staff.admin@...) may not exist, and one refused address fails the whole BCC.
            ->reject(fn (string $email): bool => str_starts_with($email, 'staff.'))->unique()->values()->all();
        $store = Cache::store((string) config('digests.claim_store', 'database'));
        $sent = 0;
        $failed = 0;

        foreach ($alerts as $alert) {
            if ($dry) {
                $this->warn('Would alert '.count($admins)." admin(s): {$alert['title']}");

                continue;
            }

            // A whitelist run is a test: it has a claim of its own, so it does not use up the live one for six hours.
            $claim = 'digest:alert:'.($mode === 'whitelist' ? 'test:' : '').$alert['key'];

            if (! $store->add($claim, 1, now()->addHours(self::REPEAT_HOURS))) {
                continue;
            }

            $mail = new AdminAlertMailer($alert['title'], $alert['detail'], $alert['link'], $mode === 'whitelist' ? '[TEST] ' : '');

            try {
                if ($mode === 'whitelist') {
                    Mail::to($whitelist)->send($mail);
                } else {
                    $to = (string) env('MAIL_FROM_ADDRESS', SharedInbox::ADDRESS);
                    Mail::to($to)->bcc(SharedInbox::bccWithout($admins, $to))->send($mail);
                }

                $sent++;
            } catch (Throwable $e) {
                $failed++;
                $store->forget($claim);
                Log::warning('Admin alert send failed', ['alert' => $alert['key'], 'error' => $e->getMessage()]);
                $audit->recordFailure($e, class_basename(AdminAlertMailer::class), $admins, $mail->envelope()->subject);
            }
        }

        Log::info('Admin alerts run finished', ['mode' => $mode, 'dry_run' => $dry, 'alerts' => count($alerts), 'sent' => $sent, 'failed' => $failed]);
        $this->info('Admin alerts: '.count($alerts)." seen, sent {$sent}, failed {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
