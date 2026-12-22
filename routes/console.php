<?php

use App\Services\Seo\SeoCommandRegistry;
use App\Services\Seo\SeoCommandRunRecorder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('listings:expire-featured')->daily();
Schedule::command('ats:expiry-reminders')->dailyAt('00:00')->withoutOverlapping();
// Verified / Fully Verified listings whose ATS has expired → pending review (re-audit).
Schedule::command('listings:review-expired-ats')->dailyAt('00:05')->withoutOverlapping();
Schedule::command('agents:recompute-response-metrics')->hourly()->withoutOverlapping();

// The words inside the magazines, for searching them (MCP magazines tool): any issue not read yet or whose PDF
// changed. An issue is read right after it is saved too; this catches the ones before that and any that failed.
Schedule::command('magazines:read-text')->hourlyAt(41)->withoutOverlapping(60);

// Automatic inquiry approver — admin-configured in System Settings (days +
// optional hour window, Asia/Manila). Gating happens INSIDE the command
// (InquiryAutoApprovalService::isWindowOpen), not here, so a settings change
// takes effect on the next tick with no deploy. withoutOverlapping(10) caps
// a stuck run's file-lock at 10 minutes, same guard as everything else in
// this file — the production scheduler uses file-based mutexes that can be
// left behind by a crashed run (see the api2-ops footgun notes).
Schedule::command('inquiries:auto-approve')->everyFiveMinutes()->withoutOverlapping(10);

// Inquiry Filipinohomes Assistant: first reply right after approval ("your agent will
// confirm…") and, if the agent still hasn't answered, an apology with the
// office numbers during office hours. Off until switched on in System
// Settings; settings are read inside the command. Each message is claimed in
// inquiry_ai_replies first, so EC2 and Laravel Cloud both running this can't
// double-send.
Schedule::command('inquiries:ai-reply')->everyFiveMinutes()->withoutOverlapping(10);

// Google Maps spend watch: our estimated use against the monthly budget, and an unusual day. Does nothing while the budget
// is 0 (System Settings > Listing Map Provider > Budget); emails follow DIGEST_SEND_MODE like the other alerts.
Schedule::command('maps:budget-check')->hourlyAt(23)->withoutOverlapping(10);

// Admin Mailbox index: copy the shared mailbox's website emails into the
// database so /admin/mailbox doesn't log in to the mail server per click.
// If this stops, the Mailbox falls back to live mail-server reads after 10 min.
Schedule::command('mailbox:sync')->everyMinute()->withoutOverlapping(5);

// Mailbox archive: website emails of finished periods (per year up to 2025,
// per quarter after, one month after the quarter ends) go to S3 and are
// removed from the mail server to free its storage. Daily so a missed night
// catches up; the command itself does nothing unless MAILBOX_ARCHIVE_ENABLED.
Schedule::command('mailbox:archive')->dailyAt('02:30')->timezone('Asia/Manila')->withoutOverlapping(120);

// Nightly boss digest — today's site activity to every un-muted admin, at the
// close of the Manila day. `php artisan reports:send-activity you@x.com` for a
// one-off test send.
Schedule::command('reports:send-activity')
    ->dailyAt('23:59')
    ->timezone('Asia/Manila')
    ->withoutOverlapping();

// Daily staff-birthdays digest — in the morning so today's celebrants can
// still be greeted. Same all-admins recipient policy as the activity report.
Schedule::command('reports:send-birthdays')
    ->dailyAt('07:00')
    ->timezone('Asia/Manila')
    ->withoutOverlapping();

// `reports:send-inquiry-digest` (InquiryDigestService: yesterday's inquiries to each secretary and team leader) is not
// scheduled: the daily inquiry summary below, `reports:send-inquiry-summaries`, counts the same inquiries, reaches the same
// people and is the one that is sent, with an off switch and a test mode. The digest command stays for running by hand
// (`php artisan reports:send-inquiry-digest --dry-run` prints who would get what and sends nothing).

// Daily Website Analytics (GA4) email — recipients + send time are admin-
// configured (settings KV, Website Analytics dashboard); sendTime() falls
// back to 07:30 and never throws, since this file runs on every artisan
// invocation. The command itself no-ops when disabled/unconfigured.
Schedule::command('reports:send-website-analytics')
    ->dailyAt(\App\Services\Reports\WebsiteAnalyticsReportService::sendTime())
    ->timezone('Asia/Manila')
    ->withoutOverlapping();

// Daily inquiry summary — yesterday's listing inquiries, one email to each office region's secretaries (and the extra
// addresses an admin added) and one to each team leader for their team. The Manila time is admin-set (System Settings); sendTime() falls back to 07:00 and never
// throws, since this file runs on every artisan invocation. The command itself does nothing while the setting is off,
// and what may leave the server is DIGEST_SEND_MODE (off by default). A live send is claimed in the shared database, so two
// scheduler hosts never send it twice.
Schedule::command('reports:send-inquiry-summaries')
    ->dailyAt(\App\Services\Reports\Digest\InquirySummarySettings::sendTime())
    ->timezone('Asia/Manila')
    ->withoutOverlapping();

// ── "What's new": the monthly digest ────────────────────────────────────────
//
// Two steps, because 6,000 emails in one run would hit the sending limit of the accounts that also carry sign-in codes:
// on the 1st it QUEUES who has last month's updates unopened, and every five minutes in the working day it SENDS a few
// (UPDATES_DIGEST_PER_RUN, UPDATES_DIGEST_DAILY_CAP), stopping at the first error about the sending account. What may
// leave is UPDATES_DIGEST_SEND_MODE (off by default; config/updates.php). A send is claimed in the shared database, so two
// scheduler hosts never send one email twice. Both do nothing until migration 2026_12_14_000001 has run.
Schedule::command('updates:queue-digest')->monthlyOn(1, '08:00')->timezone('Asia/Manila')->withoutOverlapping(30);
Schedule::command('updates:drain-digest')->everyFiveMinutes()->between('08:00', '18:00')->timezone('Asia/Manila')->withoutOverlapping(10);

// Admins' morning brief — what is waiting, what is not running, yesterday's inquiries by office region; one email to each admin.
// The Manila time is admin-set (System Settings), as for the summary above; the command does nothing while it is off.
Schedule::command('reports:send-morning-brief')
    ->dailyAt(\App\Services\Reports\Digest\MorningBriefSettings::sendTime())
    ->timezone('Asia/Manila')
    ->withoutOverlapping();

// Sitemap check — reads every sitemap of the website, as a crawler would, and a sample of their pages, and saves what is
// wrong for fh_sitemap_status and the morning brief. Read-only; about a minute.
Schedule::command('sitemap:check')->dailyAt('05:30')->timezone('Asia/Manila')->withoutOverlapping(30);

// Urgent alerts — the queue has stopped, or email is running on its second account: one email to the admins, not again for
// six hours. Does nothing while "Urgent alerts" is off in System Settings.
Schedule::command('alerts:check')->everyTenMinutes()->withoutOverlapping(10);

// Executive Report — agent replies saying a listing is already sold / rented /
// taken, read once into listing_sold_claims so the report never reads message
// text in a page request. Resumes from its own watermark (settings), so a
// missed hour only makes the next run longer; :17 keeps it off the top of the
// hour. The first deploy needs a one-off `reports:scan-sold-claims --max=0`.
Schedule::command('reports:scan-sold-claims')->hourlyAt(17)->withoutOverlapping(30);

// AI Report — the hub's and the Agents page's analyses written ahead for
// "Last 30 days" and "This month", so they open ready: at most four Claude
// calls a night. A lock in the shared database keeps a second scheduler host
// from paying twice; without ANTHROPIC_API_KEY it logs and writes nothing.
Schedule::command('reports:write-analyses')->dailyAt('05:00')->timezone('Asia/Manila')->withoutOverlapping(60);

// Personal greeting + poster TO each active agent celebrating today. Same
// 07:00 slot as the admin digest; renders/uploads the poster per agent so
// it runs in the background.
Schedule::command('birthdays:send-greetings')
    ->dailyAt('07:00')
    ->timezone('Asia/Manila')
    ->withoutOverlapping()
    ->runInBackground();

// Fills agents.birthdate from Leuterio Realty for agents who have never
// logged in — the login-time backfill is the only other source, so coverage
// tracks logins rather than headcount and the greeting above would otherwise
// reach almost nobody. Chunked + paced to stay under LR's 60 req/min; drains
// over a couple of days, then no-ops cheaply forever.
Schedule::command('birthdays:backfill-birthdates')
    ->hourly()
    ->withoutOverlapping();

// SEO compute pipeline. Commands + cron times live in SeoCommandRegistry —
// the SAME source the admin SEO Manage page reads for its trigger whitelist
// and next-run display, so the two can't drift. Each scheduled run records a
// seo_command_runs row (via the hooks) sharing one history with manual admin
// triggers; ->skip() defers the nightly run while a manual run is still in
// flight (RunSeoCommand's guards cover the opposite direction). The recorder
// is fully defensive — a bookkeeping failure never breaks the pipeline.
// Verify after ANY change here: `php artisan schedule:list`.
foreach (SeoCommandRegistry::scheduled() as $command => $meta) {
    Schedule::command($command)
        ->cron($meta['cron'])
        ->withoutOverlapping()
        ->skip(fn () => SeoCommandRunRecorder::hasActiveRun($command))
        ->before(fn () => SeoCommandRunRecorder::startScheduled($command))
        ->onSuccess(fn () => SeoCommandRunRecorder::finishScheduled($command, true))
        ->onFailure(fn () => SeoCommandRunRecorder::finishScheduled($command, false));
}
// Automated YouTube listing videos — inert until YOUTUBE_UPLOADS_ENABLED=true
// (the command exits immediately when disabled). Half-hourly pacing + the
// daily_upload_cap config keep renders light on the box and inside quota.
Schedule::command('youtube:process-uploads')->everyThirtyMinutes()->withoutOverlapping();

// ── NATCON 2026 photo-collection campaign ───────────────────────────────────
//
// Sending is a cron drain, not a queue: production has no `queue:work` worker
// (see the comment in app/Mail/MessageNotificationMailer.php, where a previous
// ShouldQueue mailer silently dropped every message into the `jobs` table).
// The admin's Send button only writes natcon_outbox rows; this drains them.
//
// Inert until NATCON_SEND_MODE is flipped off `off` — the drain reports what it
// would send and stops.
//
// ⚠️ config('app.timezone') is UTC and no other entry in this file sets a
//    timezone. ->timezone('Asia/Manila') here is deliberate: without it the
//    reminder pass fires at 17:00 Manila, which is the worst send hour of the
//    day and the highest complaint risk.
//    Verify after ANY change here: `php artisan schedule:list` (it prints UTC).
Schedule::command('natcon:drain-outbox')
    ->everyMinute()
    ->withoutOverlapping();

// The live stream's YouTube chat, stored while the admin's Live switch is on (the live-page raffle's
// commenter list). Each run reads for ~50s; no-ops when nothing is live or no YouTube credential is set.
Schedule::command('natcon:collect-live-chat')
    ->everyMinute()
    ->withoutOverlapping();

// Self-checks against natcon_events.reminder_offsets vs photo_deadline_at and
// no-ops on any other day, so this is safe to leave scheduled forever. Default
// offsets [4,3,2] against the Aug 24 2026 deadline == Aug 20 / 21 / 22. Moving
// the deadline in the admin moves the reminders with it — no deploy.
Schedule::command('natcon:queue-reminders')
    ->dailyAt('09:00')
    ->timezone('Asia/Manila')
    ->withoutOverlapping();

// Backfills Leuterio Realty awardee data for recipients still pending or errored.
// Import deliberately doesn't call LR inline (they rate-limit to 60 req/min from
// a single IP), so this drains the backlog and heals a transient LR outage
// without anyone having to notice.
Schedule::command('natcon:hydrate-awardees --limit=200')
    ->hourly()
    ->withoutOverlapping();

// Retry sweep for gallery photos whose Rekognition indexing failed at upload
// time (uploads index inline — no queue worker in production) — and the
// backfill for photos uploaded before the face columns existed
// (faces_indexed_at NULL is the whole work-list). No-ops when everything is
// indexed, so it is safe to leave scheduled forever.
Schedule::command('natcon:index-gallery-faces --limit=25')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// The 45-day agent dormancy rule. Deliberately scheduled WITHOUT --force, so
// this is a daily DRY RUN: it writes nothing and only logs how many agents the
// rule would deactivate.
//
// The rule used to be evaluated at sign-in, where it could only ever catch
// agents on their way back (see User::recordLoginActivity). Nobody absent has
// ever been swept, so the first enforcing run carries a backlog reaching to
// the policy start — and deactivating an agent pulls their listings from the
// public site, the directory and the sitemap. Enforcing that blind could be a
// site-wide SEO event, so the number goes in the log first and someone decides.
//
// To enforce, run it by hand in batches — `agents:deactivate-dormant --force
// --limit=50` — and only add --force here once the steady-state daily figure
// is small and understood.
Schedule::command('agents:deactivate-dormant')
    ->dailyAt('02:30')
    ->timezone('Asia/Manila')
    ->withoutOverlapping(10);

// ── Leuterio Realty → agent status ──────────────────────────────────────────
//
// Two commands, kept apart on purpose (config/lr_status.php has the why):
//
//   agents:sync-lr-status   asks LR about each agent and RECORDS the answer in
//                           agents.lr_employment_*. Never touches agents.status.
//   agents:apply-lr-status  the only thing that demotes. Scheduled as a REPORT
//                           only (no --force) and logged, not emailed — two
//                           hosts running this schedule would send it twice.
//                           Applying is always a reviewed, by-hand batch:
//                           agents:apply-lr-status --force --status=… --from-csv=…
//
// Both are OFF until LR_STATUS_SYNC_ENABLED=true: this schedule goes live on
// the next scheduler deploy, which can land before the migration has run. The
// flag is read when the scheduler RUNS, not when this file loads, because
// `schedule:list` runs without a database in CI.
//
// :40 keeps the sync clear of natcon:hydrate-awardees and
// birthdays:backfill-birthdates (both at :00), which share LR's 60 req/min —
// and so do real sign-ins. withoutOverlapping(90): a run can take half an hour,
// and the default 24 h file mutex would outlive a crashed one (see above); the
// command also takes a lock in the shared database, since file locks are per host.
// runInBackground: a foreground event holds up everything scheduled after it in
// the same schedule:run — and, on a host whose scheduler is one long loop rather
// than a process a minute, every later run too (the NATCON outbox drain among them).
Schedule::command('agents:sync-lr-status')
    ->hourlyAt(40)
    ->withoutOverlapping(90)
    ->runInBackground()
    ->when(fn () => (bool) config('lr_status.enabled'));

Schedule::command('agents:apply-lr-status')
    ->dailyAt('02:45')
    ->timezone('Asia/Manila')
    ->withoutOverlapping(30)
    ->when(fn () => (bool) config('lr_status.enabled'));

// Teams and team leaders against the team LR has each agent on (the status sync above records it). Scheduled as a
// REPORT only, logged: applying is always a reviewed, by-hand batch (agents:apply-lr-teams --force --only=… --from-csv=…),
// or the admin's LR Match page. It asks LR nothing, so it shares no budget; behind the same flag because it has nothing
// to compare until the sync runs.
Schedule::command('agents:apply-lr-teams')
    ->dailyAt('02:50')
    ->timezone('Asia/Manila')
    ->withoutOverlapping(30)
    ->when(fn () => (bool) config('lr_status.enabled'));

// Sign-in for Claude leaves requests, spent tokens and old connections behind (docs/mcp.md). Only dead
// rows are deleted, so it is safe on both hosts that run the scheduler.
Schedule::command('fhmcp:prune')
    ->dailyAt('03:15')
    ->timezone('Asia/Manila')
    ->withoutOverlapping(10);

// Prepared listings that were not finished in time are expired (the agent's list stops showing them), and
// dead ones are deleted after a while. Only what is already over is touched.
Schedule::command('fhmcp:prune-drafts')
    ->dailyAt('03:20')
    ->timezone('Asia/Manila')
    ->withoutOverlapping(10);

// Keep this last, so it covers every entry above. On ECS (LOG_SCHEDULE_OUTPUT, see
// config/logging.php) each command's output and stderr log lines go to the scheduler
// container's log instead of /dev/null. Unset, nothing changes.
if ($scheduleOutput = config('logging.schedule_output')) {
    foreach (Schedule::events() as $event) {
        $event->appendOutputTo($scheduleOutput);
    }
}
