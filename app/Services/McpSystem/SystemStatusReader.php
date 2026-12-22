<?php

namespace App\Services\McpSystem;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpLinks;
use App\Models\Setting;
use App\Services\Inquiry\InquiryAiReplyService;
use App\Services\Inquiry\InquiryAutoApprovalService;
use App\Services\ListingDrafts\DraftSwitch;
use App\Services\MailHealthService;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpOAuth\OAuthClients;
use App\Services\McpOAuth\OAuthSwitch;
use App\Services\Seo\SitemapStatusReader;
use App\Support\LeftCompany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * How the website is doing, as System Settings shows it to an admin: what the fh_system_status tool answers with.
 * Every part reads what the website's own pages read (the maintenance switches, the Email Health check, the automatic
 * approver and the assistant's settings and last runs, the queue, the AI switches), so it is not a second opinion; and
 * every part is read on its own, so one that cannot be read (a table a host has not got yet) says so and the others still answer.
 *
 * What it will not do, on purpose:
 *  - Say a contact detail. The assistant's settings hold the office's mobile number and WhatsApp: its settings are
 *    copied field by field, never as a whole. The email check's own answer names the SMTP accounts ("host - username",
 *    which is an address), the server's replies (they quote the recipient) and the address mail is sent from: none of
 *    them is taken, only the reason each failure was, how many, and when.
 *  - Say how many inquiries the approver would take now: its window (InquiryAutoApprovalService::eligibleQuery) is
 *    cut from the Manila wall clock and compared with times kept in UTC, so that number is not one to repeat.
 *  - Change a thing. A setting, a switch and a queue are looked at; they are moved on the website (the link says where).
 */
final class SystemStatusReader
{
    private const MANILA = 'Asia/Manila';

    /** A job that has been ready longer than this is not being picked up. */
    private const QUEUE_BEHIND_MINUTES = 15;

    private const QUEUE_STALLED_MINUTES = 360;

    /** @return array<string, mixed> */
    public function status(): array
    {
        $now = Carbon::now();

        return [
            'checked_at' => $now->copy()->setTimezone(self::MANILA)->toIso8601String(),
            'note' => 'Read from the website\'s own settings and logs. Nothing here is changed by this tool: the switches are moved on the System Settings page.',
            'maintenance' => $this->part(fn (): array => $this->maintenance()),
            'outgoing_messages' => $this->part(fn (): array => $this->outgoing()),
            'inquiry_auto_approval' => $this->part(fn (): array => $this->autoApproval($now)),
            'assistant' => $this->part(fn (): array => $this->assistant($now)),
            'queue' => $this->part(fn (): array => $this->queue($now)),
            'ai_access' => $this->part(fn (): array => $this->aiAccess($now)),
            // The latest daily sitemap check, in short (fh_sitemap_status has it in full).
            'sitemaps' => $this->part(fn (): array => app(SitemapStatusReader::class)->summary()),
            'open' => McpLinks::adminPage('/admin/system-settings'),
        ];
    }

    /**
     * One part, or the fact that it could not be read.
     *
     * @param  callable(): array<string, mixed>  $read
     * @return array<string, mixed>
     */
    private function part(callable $read): array
    {
        try {
            return $read();
        } catch (Throwable $e) {
            report($e->getPrevious() ?? $e);

            return ['unavailable' => true];
        }
    }

    /** A time as Manila reads it, whatever zone the service that kept it wrote it in (the checks write some in UTC and some in Manila). */
    private function manila(?string $time): ?string
    {
        return $time === null || $time === '' ? null : Carbon::parse($time)->setTimezone(self::MANILA)->toIso8601String();
    }

    /** @return array<string, mixed> */
    private function maintenance(): array
    {
        $minimum = trim((string) Setting::get('min_app_version'));

        return [
            'website' => Setting::get('maintenance_mode') === 'true',
            // Not "mobile_app": a key with the word "mobile" in it is dropped by McpOutput, whatever it holds.
            'app' => Setting::get('maintenance_mode_mobile') === 'true',
            'forced_update' => Setting::get('force_update_mobile') === 'true',
            'min_app_version' => $minimum === '' ? null : mb_substr($minimum, 0, 32),
            'message_set' => trim((string) Setting::get('maintenance_message')) !== '',
        ];
    }

    /**
     * The Email Health check (named for what it does, because an answer's key that says "email" is dropped whole by
     * McpOutput), without the SMTP accounts' addresses, the servers' replies and the sender address.
     *
     * @return array<string, mixed>
     */
    private function outgoing(): array
    {
        $health = app(MailHealthService::class)->status();
        $labels = MailHealthService::LABELS;
        $cause = is_array($health['cause'] ?? null) ? $health['cause'] : null;

        return [
            'status' => $health['status'],
            'window_hours' => $health['window_hours'],
            'sent' => $health['sent'],
            'failed' => $health['failed'],
            'last_sent_at' => $this->manila($health['last_sent_at']),
            'last_failed_at' => $this->manila($health['last_failed_at']),
            'cause' => $cause === null ? null : [
                'reason' => $cause['reason'],
                'meaning' => $labels[$cause['reason']] ?? null,
                'account' => $cause['account'],
                'at' => $this->manila($cause['at']),
                'kind' => $cause['email'],
            ],
            'failover' => $health['failover'],
            'accounts' => array_map(fn (array $account): array => [
                'position' => $account['position'],
                'account' => $account['label'],
                'status' => $account['status'],
                'sent' => $account['sent'],
                'failed' => $account['failed'],
                'rescued' => $account['rescued'],
                'last_sent_at' => $this->manila($account['last_sent_at']),
                'last_failed_at' => $this->manila($account['last_failed_at']),
                'last_reason' => $account['last_reason'],
            ], (array) $health['accounts']),
            'failures_by_reason' => array_map(fn (array $reason): array => [
                'reason' => $reason['reason'],
                'meaning' => $labels[$reason['reason']] ?? null,
                'account' => $reason['account'],
                'count' => $reason['count'],
                'delivered_anyway' => $reason['rescued'],
                'last_at' => $this->manila($reason['last_at']),
            ], (array) $health['reasons']),
            'status_meaning' => 'ok: sending. idle: nothing was sent in the window. partial: an email failed on every account in the last hour but sending works again. fallback: the first account is failing and the next one delivers. down: the latest email that failed everywhere is newer than the latest one delivered.',
        ];
    }

    /** @return array<string, mixed> */
    private function autoApproval(Carbon $now): array
    {
        $service = app(InquiryAutoApprovalService::class);
        $settings = $service->settings();
        $last = $service->lastRun();

        return [
            'enabled' => $settings['enabled'],
            'summary' => $service->summary($settings),
            'window_open_now' => $settings['enabled'] ? $service->isWindowOpen($settings, $now) : null,
            'days' => $settings['days'],
            'restrict_hours' => $settings['restrict_hours'],
            'hours' => $settings['restrict_hours'] ? $settings['start_time'].'-'.$settings['end_time'] : null,
            'delay_minutes' => $settings['delay_minutes'],
            'max_age_hours' => $settings['max_age_hours'],
            'max_per_run' => $settings['max_per_run'],
            'pending_inquiries' => $service->pendingTotal(),
            'last_run' => $last === null ? null : [
                'ran_at' => $this->manila($last['ran_at'] ?? null),
                'approved' => (int) ($last['approved'] ?? 0),
                'failed' => (int) ($last['failed'] ?? 0),
            ],
        ];
    }

    /**
     * The Filipinohomes Assistant (the automatic first reply to an inquiry), without the office's mobile number and
     * WhatsApp that its settings hold.
     *
     * @return array<string, mixed>
     */
    private function assistant(Carbon $now): array
    {
        $service = app(InquiryAiReplyService::class);
        $settings = $service->settings();
        $last = $service->lastRun();

        return [
            'enabled' => $settings['enabled'],
            'summary' => $service->summary($settings),
            'enabled_since' => $this->manila($settings['enabled_since']),
            'first_reply' => $settings['ack_enabled'],
            'first_reply_delay_minutes' => $settings['ack_delay_minutes'],
            'thank_you_follow_up' => $settings['followup_enabled'],
            'escalation' => $settings['escalation_enabled'],
            'escalation_after_minutes' => $settings['escalation_after_minutes'],
            'inactive_agent_reply' => $settings['inactive_agent_enabled'],
            'inactive_agent_days' => $settings['inactive_agent_days'],
            'direct_messages' => $settings['direct_enabled'],
            'office_open_now' => $service->isOfficeOpen($settings, $now),
            'office_hours' => $service->officeHoursLabel($settings),
            'max_age_hours' => $settings['max_age_hours'],
            'daily_cap' => $settings['daily_cap'],
            'sent_today' => $service->sentToday(),
            'last_run' => $last === null ? null : [
                'ran_at' => $this->manila($last['ran_at'] ?? null),
                'first_replies' => (int) ($last['acks'] ?? 0),
                'escalations' => (int) ($last['escalations'] ?? 0),
                'failed' => (int) ($last['failed'] ?? 0),
            ],
        ];
    }

    /**
     * Whether the queue is being worked, from how long the oldest job that is ready has waited (a worker that is running
     * leaves almost none, and none at all for more than a few minutes means it is not). The count is the span of the
     * ids, which a table of millions can answer at once and an exact count cannot; it is a ceiling.
     *
     * @return array<string, mixed>
     */
    private function queue(Carbon $now): array
    {
        $driver = (string) config('queue.default');

        if ($driver !== 'database') {
            return ['driver' => $driver, 'measurable' => false];
        }

        // Ready, and not held by a worker that is running it (a long job is not a queue that is behind); a hold that has lasted an
        // hour is not a worker running it, but one that has gone.
        $oldest = DB::table('jobs')
            ->where('available_at', '<=', $now->getTimestamp())
            ->where(fn ($q) => $q->whereNull('reserved_at')->orWhere('reserved_at', '<=', $now->getTimestamp() - 3600))
            ->orderBy('id')->first(['id', 'available_at']);
        $newest = DB::table('jobs')->orderByDesc('id')->value('id');

        $minutes = $oldest === null ? 0 : max(0, (int) floor(($now->getTimestamp() - (int) $oldest->available_at) / 60));
        $failed = DB::table('failed_jobs')->where('failed_at', '>=', $now->copy()->subDay())->count();

        return [
            'driver' => $driver,
            'measurable' => true,
            'waiting_at_most' => $oldest === null ? 0 : max(1, (int) $newest - (int) $oldest->id + 1),
            'oldest_ready_job_minutes' => $minutes,
            'verdict' => match (true) {
                $oldest === null => 'empty: nothing is waiting',
                $minutes < self::QUEUE_BEHIND_MINUTES => 'keeping up: the oldest job is minutes old',
                $minutes < self::QUEUE_STALLED_MINUTES => 'behind: jobs are waiting longer than they should',
                default => 'stalled: the oldest job has waited for hours; no worker is taking them',
            },
            'failed_jobs_last_24h' => $failed,
            'meaning' => 'Message notifications and inquiry review notifications are queued jobs: when the queue is stalled they are not sent.',
        ];
    }

    /** @return array<string, mixed> */
    private function aiAccess(Carbon $now): array
    {
        $capabilities = [];

        foreach (Capability::shippedOnes() as $capability) {
            $capabilities[$capability->title()] = CapabilitySwitch::mode($capability);
        }

        return [
            'sign_in' => OAuthSwitch::mode(),
            'chatgpt_sign_in' => OAuthSwitch::providerMode(OAuthClients::PROVIDER_CHATGPT),
            'prepared_listings' => DraftSwitch::mode(),
            'what_the_ai_can_do' => $capabilities,
            'connections' => $this->part(fn (): array => $this->connections($now)),
            'calls_last_24h' => $this->part(fn (): array => $this->calls($now)),
            'modes' => 'off: nobody. admins: admins only. on: every admin, team leader and agent who may use the server.',
        ];
    }

    /** @return array<string, int> the AI connections that are open now, by the kind of AI (not those of people who have left Filipino Homes) */
    private function connections(Carbon $now): array
    {
        return LeftCompany::excludeUsers(DB::table('mcp_connections')->whereNull('revoked_at')->where('expires_at', '>', $now), 'mcp_connections.user_id')
            ->selectRaw('client_id, COUNT(*) as n')->groupBy('client_id')->orderByDesc('n')->limit(10)->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->client_id => (int) $row->n])
            ->all();
    }

    /** @return array<string, int> how the last day's calls to this server went */
    private function calls(Carbon $now): array
    {
        return DB::table('mcp_calls')->where('created_at', '>=', $now->copy()->subDay())
            ->selectRaw('outcome, COUNT(*) as n')->groupBy('outcome')->orderBy('outcome')->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->outcome => (int) $row->n])
            ->all();
    }
}
