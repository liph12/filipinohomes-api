<?php

namespace App\Services\Reports\Digest;

use App\Mcp\Support\McpLinks;
use App\Services\McpSystem\SystemStatusReader;
use App\Services\McpToday\TodayService;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Seo\SitemapStatusReader;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * What an admin's morning email says: what is waiting for them (the numbers fh_today gives), what is not running as it
 * should (what fh_system_status reads), and yesterday's inquiries by office region (the daily summary's numbers, totals
 * only). Nothing is worked out here that another service does not already: this only reads them and puts them in order.
 *
 * problems() is also what the urgent alerts read: the two that are `alert` (the queue has stopped, email is on its
 * second account) are the ones worth an email at once.
 */
final class MorningBrief
{
    /** What each section of fh_today is called in the email. */
    public const TITLES = [
        'inquiries_pending_approval' => 'Inquiries waiting for approval',
        'inquiries_unanswered' => 'Inquiries nobody has answered',
        'contact_inbox_unread' => 'Contact Inbox messages you have not read',
        'new_leads' => 'New buyer and seller leads (last 3 days)',
        'reactivation_requests' => 'Agents asking to be reactivated',
        'audit_re_review' => 'Listings sent back for re-review',
        'audit_flagged' => 'Listings flagged by an auditor',
        'audit_not_audited' => 'Listings not audited yet',
        'ats' => 'Authority to Sell that needs attention',
        'events' => 'Company events in the next 14 days',
    ];

    public function __construct(
        private readonly TodayService $today,
        private readonly SystemStatusReader $status,
        private readonly InquiryDaySummary $summaries,
    ) {}

    /**
     * The part every admin gets alike, worked out once for a run.
     *
     * @return array{date: string, date_label: string, problems: list<array<string, mixed>>, inquiries: array<string, mixed>|null}
     */
    public function shared(): array
    {
        $yesterday = Carbon::now(ReportRange::TZ)->subDay()->toDateString();

        // One part failing (a database timeout) must not cost every admin their brief: it says it could not read that part.
        try {
            $summary = $this->summaries->forDay($yesterday);
            $inquiries = [
                'totals' => $summary['totals'],
                'regions' => array_values(array_map(fn (array $region): array => ['label' => $region['label'], 'totals' => $region['totals']], $summary['regions'])),
            ];
            $label = $summary['label'];
        } catch (Throwable $e) {
            report($e);
            $inquiries = null;
            $label = Carbon::createFromFormat('!Y-m-d', $yesterday, ReportRange::TZ)->format('l, F j, Y');
        }

        return [
            'date' => $yesterday,
            'date_label' => $label,
            'problems' => self::problems($this->status->status()),
            'inquiries' => $inquiries,
        ];
    }

    /**
     * One admin's brief: the shared part, and what is waiting for them (the Contact Inbox count is theirs alone).
     *
     * @param  array<string, mixed>  $shared  shared()
     * @return array<string, mixed>
     */
    public function forAdmin(int $adminUserId, array $shared): array
    {
        $waiting = [];
        $unread = [];

        foreach ($this->today->forAdmin($adminUserId)['sections'] as $section) {
            $title = self::TITLES[$section['key']] ?? $section['key'];

            if ($section['count'] === null) {
                $unread[] = $title;
            } elseif ($section['count'] > 0) {
                $waiting[] = ['key' => $section['key'], 'title' => $title, 'count' => (int) $section['count'], 'link' => $section['link']];
            }
        }

        return $shared + [
            'waiting' => $waiting,
            'could_not_read' => $unread,
            // Never "all clear" while a part could not be read: a number that is not there is not a number that is zero.
            'all_clear' => $waiting === [] && $shared['problems'] === [] && $unread === [] && $shared['inquiries'] !== null,
        ];
    }

    /**
     * What is not as it should be, from a SystemStatusReader answer. Each has a plain title, a line on what it means, a
     * link to where it is looked at, and `alert` when it is worth an email the moment it is seen.
     *
     * @param  array<string, mixed>  $status
     * @return list<array{key: string, level: string, alert: bool, title: string, detail: string, link: string}>
     */
    public static function problems(array $status): array
    {
        $link = (string) ($status['open'] ?? McpLinks::adminPage('/admin/system-settings'));
        $out = [];
        $add = function (string $key, string $level, bool $alert, string $title, string $detail) use (&$out, $link): void {
            $out[] = ['key' => $key, 'level' => $level, 'alert' => $alert, 'title' => $title, 'detail' => $detail, 'link' => $link];
        };

        $maintenance = (array) ($status['maintenance'] ?? []);

        if (($maintenance['website'] ?? false) === true) {
            $add('maintenance_website', 'warn', false, 'The website is in maintenance mode', 'Visitors see the maintenance page until it is switched off in System Settings.');
        }

        if (($maintenance['app'] ?? false) === true) {
            $add('maintenance_app', 'warn', false, 'The app is in maintenance mode', 'The mobile app shows its maintenance message until it is switched off in System Settings.');
        }

        $mail = (array) ($status['outgoing_messages'] ?? []);
        $mailStatus = (string) ($mail['status'] ?? '');
        $cause = (array) ($mail['cause'] ?? []);
        $why = isset($cause['meaning']) ? ' The reason: '.$cause['meaning'].'.' : '';

        if ($mailStatus === 'down') {
            $add('mail_down', 'urgent', false, 'Emails are not going out', 'The latest email failed on every sending account.'.$why);
        } elseif ($mailStatus === 'partial') {
            $add('mail_partial', 'warn', false, 'An email failed on every sending account in the last hour', 'Sending works again.'.$why);
        } elseif ($mailStatus === 'fallback') {
            $add('mail_fallback', 'urgent', true, 'Email is running on its second account', 'The first sending account is failing and the next one is delivering.'.$why.' If that one fails too, emails stop.');
        }

        $queue = (array) ($status['queue'] ?? []);
        $verdict = (string) ($queue['verdict'] ?? '');
        $minutes = (int) ($queue['oldest_ready_job_minutes'] ?? 0);

        if (str_starts_with($verdict, 'stalled')) {
            $add('queue_stalled', 'urgent', true, 'The queue has stopped', 'The oldest waiting job has waited '.self::duration($minutes).'. Message and inquiry-review notifications ride on the queue, so they are not being sent.');
        } elseif (str_starts_with($verdict, 'behind')) {
            $add('queue_behind', 'warn', false, 'The queue is behind', 'The oldest waiting job has waited '.self::duration($minutes).'.');
        }

        // The sitemaps: only once a check has run (nothing is said before the first), never an urgent email.
        $sitemaps = (array) ($status['sitemaps'] ?? []);

        if (($sitemaps['checked'] ?? false) === true) {
            if (($sitemaps['stale'] ?? false) === true) {
                $add('sitemaps_stale', 'warn', false, 'The sitemap check has stopped', 'The last sitemap check is more than '.SitemapStatusReader::STALE_HOURS.' hours old: the daily sitemap:check is not running.');
            } elseif ((int) ($sitemaps['bad'] ?? 0) > 0) {
                $n = (int) $sitemaps['bad'];
                $add('sitemaps_bad', 'warn', false, $n === 1 ? 'A sitemap problem' : $n.' sitemap problems', 'The latest sitemap check found: '.rtrim((string) ($sitemaps['first_bad'] ?? 'a problem'), '.').($n > 1 ? ', and more' : '').'. Ask Claude (fh_sitemap_status) for the details.');
            }
        }

        foreach (['maintenance' => 'maintenance', 'outgoing_messages' => 'outgoing email', 'queue' => 'the queue', 'inquiry_auto_approval' => 'the inquiry approver', 'assistant' => 'the assistant', 'sitemaps' => 'the sitemaps'] as $part => $label) {
            if (($status[$part]['unavailable'] ?? false) === true) {
                $add('unavailable_'.$part, 'warn', false, 'Could not check '.$label, 'The check failed just now; it is in the server log.');
            }
        }

        return $out;
    }

    private static function duration(int $minutes): string
    {
        return $minutes >= 120 ? intdiv($minutes, 60).' hours' : $minutes.' minutes';
    }
}
