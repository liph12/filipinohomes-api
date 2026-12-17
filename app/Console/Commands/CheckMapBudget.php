<?php

namespace App\Console\Commands;

use App\Http\Controllers\MapSettingsController;
use App\Mail\AdminAlertMailer;
use App\Models\User;
use App\Services\Maps\MapBudget;
use App\Services\Maps\MapProviderAudit;
use App\Support\SharedInbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Hourly: is our estimated Google Maps spend this month past a budget level, or is today far above the last 14 days?
 * Each level is emailed to the admins once a month, an unusual day once a day, and at 100% the site can switch itself
 * to OpenStreetMap (when "switch at the limit" is on). Nothing happens while the budget is 0.
 *
 * Emails follow the same switch as the other digests (DIGEST_SEND_MODE): off sends nothing and does not use the level
 * up, whitelist goes to the test recipients, live goes to every admin in BCC behind the shared inbox.
 * The numbers are what OUR code is estimated to have used (System Settings > Listing Map Provider), not Google's bill.
 */
class CheckMapBudget extends Command
{
    protected $signature = 'maps:budget-check {--dry-run : Say what would be sent, send and switch nothing}';

    protected $description = 'Email the admins when the estimated Google Maps spend passes a budget level or a day looks unusual.';

    public function handle(): int
    {
        $config = MapBudget::config();
        $state = MapBudget::state();
        $dry = (bool) $this->option('dry-run');
        $alerts = [];

        if ($config['monthly_usd'] > 0 && $state['pct'] !== null) {
            $sent = MapBudget::sent($state['month']);
            $new = array_values(array_filter($config['levels'], fn (int $l) => $state['pct'] >= $l && ! in_array($l, $sent['levels'], true)));

            if ($new !== []) {
                $top = max($new);
                $alerts[] = [
                    'kind' => 'level',
                    'levels' => $new,
                    'title' => "Google Maps: {$state['pct']}% of this month's budget",
                    'detail' => 'Our code is estimated to have used US$'.number_format($state['cost'], 2).' of Google Maps this month, '.$state['pct'].'% of the US$'.number_format($config['monthly_usd'], 2).' budget (level '.$top.'% passed). This is our own count at the prices saved in System Settings, not Google\'s bill.'
                        .($top >= 100 && $config['switch_at_limit'] ? ' The site is switching to OpenStreetMap now.' : ''),
                ];
            }

            if ($state['pct'] >= 100 && $config['switch_at_limit'] && MapSettingsController::nearbyProvider() === 'google' && ! $dry) {
                MapSettingsController::switchForBudget('The estimated spend this month reached the US$'.number_format($config['monthly_usd'], 2).' budget.');
            }
        }

        $spike = MapBudget::spike();
        if ($spike['unusual'] && MapBudget::sent()['spike_day'] !== now('Asia/Manila')->toDateString()) {
            $alerts[] = [
                'kind' => 'spike',
                'title' => 'Google Maps: an unusual day',
                'detail' => 'Today our code made '.$spike['today'].' paid Google Maps calls so far, against an average of '.$spike['average'].' a day over the last 14 days. Open the Usage tab to see which part of the site it is.',
            ];
        }

        if ($alerts === []) {
            $this->info('Nothing to alert about.');

            return self::SUCCESS;
        }

        $mode = (string) config('digests.send_mode', 'off');
        $link = rtrim((string) env('FRONTEND_URL', 'https://filipinohomes.com'), '/').'/admin/system-settings/map-provider';

        foreach ($alerts as $alert) {
            if ($dry || $mode === 'off') {
                $this->warn('Would alert: '.$alert['title'].($mode === 'off' ? ' (DIGEST_SEND_MODE is off)' : ''));

                continue;
            }

            if ($this->send($alert, $link, $mode)) {
                $sent = MapBudget::sent();
                if ($alert['kind'] === 'level') {
                    $sent['levels'] = array_values(array_unique([...$sent['levels'], ...$alert['levels']]));
                } else {
                    $sent['spike_day'] = now('Asia/Manila')->toDateString();
                }
                MapBudget::markSent($sent);
                MapProviderAudit::record(null, 'budget_alert_sent', 'Listing Map Provider: '.$alert['title'].' (emailed to the admins).', [], ['title' => $alert['title']], 'System (budget check)');
            }
        }

        return self::SUCCESS;
    }

    private function send(array $alert, string $link, string $mode): bool
    {
        $mail = new AdminAlertMailer($alert['title'], $alert['detail'], $link, $mode === 'whitelist' ? '[TEST] ' : '');

        try {
            if ($mode === 'whitelist') {
                $to = (array) config('digests.test_recipients');
                if ($to === []) {
                    return false;
                }
                Mail::to($to)->send($mail);

                return true;
            }

            $admins = User::query()->where('role_id', 1)->whereNotNull('email')->where('email', '<>', '')->pluck('email')
                ->map(fn ($e) => strtolower(trim((string) $e)))->reject(fn (string $e) => str_starts_with($e, 'staff.'))->unique()->values()->all();
            $to = (string) env('MAIL_FROM_ADDRESS', SharedInbox::ADDRESS);
            Mail::to($to)->bcc(SharedInbox::bccWithout($admins, $to))->send($mail);

            return true;
        } catch (Throwable $e) {
            Log::warning('Map budget alert send failed', ['alert' => $alert['title'], 'error' => $e->getMessage()]);

            return false;
        }
    }
}
