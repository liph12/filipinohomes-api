<?php

/*
|--------------------------------------------------------------------------
| Admin Mailbox — the info@filipinohomes.com inbox inside the dashboard
|--------------------------------------------------------------------------
|
| Deliberately separate from MAIL_*. MAIL_* is the app's outgoing mailer and
| gets switched between providers (Gmail, SES, …); the mailbox must keep
| reading and sending as info@ no matter what MAIL_* points at, so it has its
| own IMAP login and its own SMTP transport (the "mailbox" mailer in
| config/mail.php). The mailbox is hosted on Hostinger (MX mx1/mx2.hostinger.com).
|
| SMTP falls back to the IMAP login, so normally only MAILBOX_USERNAME and
| MAILBOX_PASSWORD need setting.
|
*/

return [

    // info@ — the mailbox the app's own replies are sent from and filed in.
    'username' => env('MAILBOX_USERNAME', 'info@filipinohomes.com'),
    'password' => env('MAILBOX_PASSWORD'),

    // The other mailboxes the dashboard can switch to (info@ above is always one
    // of them, under the key "info"). Same mail server as info@; each has its own
    // login and its own SMTP mailer (config/mail.php), so a reply written while
    // viewing a mailbox is sent from that mailbox.
    'accounts' => [
        'inquiry' => [
            'username' => env('MAILBOX_INQUIRY_USERNAME', 'inquiry@filipinohomes.com'),
            'password' => env('MAILBOX_INQUIRY_PASSWORD'),
            'password_env' => 'MAILBOX_INQUIRY_PASSWORD',
            'mailer' => 'mailbox_inquiry',
        ],
    ],

    // The mailbox the dashboard opens on. One with no password set is skipped,
    // so the page falls back to info@ until MAILBOX_INQUIRY_PASSWORD is there.
    'default' => env('MAILBOX_DEFAULT', 'inquiry'),

    'from_name' => env('MAILBOX_FROM_NAME', 'Filipino Homes'),

    'imap' => [
        'host' => env('MAILBOX_IMAP_HOST', 'imap.hostinger.com'),
        'port' => (int) env('MAILBOX_IMAP_PORT', 993),
        'encryption' => env('MAILBOX_IMAP_ENCRYPTION', 'ssl'),
        'timeout' => (int) env('MAILBOX_IMAP_TIMEOUT', 20),
    ],

    'smtp' => [
        'host' => env('MAILBOX_SMTP_HOST', 'smtp.hostinger.com'),
        'port' => (int) env('MAILBOX_SMTP_PORT', 465),
        // 465 = implicit TLS ("smtps"); 587 = STARTTLS ("smtp").
        'scheme' => env('MAILBOX_SMTP_SCHEME', 'smtps'),
    ],

    // Which website emails the dashboard shows (by the day they arrived):
    //   before `since`                      → hidden
    //   `since` … day before tag_required_from → a matching subject is enough
    //   from `tag_required_from` on            → must also carry the X-FH-Mailer
    //                                            header our app stamps on its mail
    'since' => env('MAILBOX_SINCE', '2026-04-01'),
    'tag_required_from' => env('MAILBOX_TAG_REQUIRED_FROM', '2026-11-16'),

    // Archive (`mailbox:archive`, daily): website emails whose period is done
    // are copied to S3 — the complete original email, gzipped, private — then
    // removed from the mail server to free its storage. The Mailbox keeps
    // listing them and opens them from S3. Other mail is never touched.
    //   up to `yearly_until` → one batch per year
    //   later                → one batch per quarter, archived `delay_months`
    //                          after the quarter ends (Q1 → May 1, Q2 → Aug 1,
    //                          Q3 → Nov 1, Q4 → Feb 1)
    // Periods follow Philippine time. Off unless MAILBOX_ARCHIVE_ENABLED=true;
    // `php artisan mailbox:archive --dry-run` shows what it would do.
    'archive' => [
        'enabled' => (bool) env('MAILBOX_ARCHIVE_ENABLED', false),
        'disk' => env('MAILBOX_ARCHIVE_DISK', 's3'),
        'prefix' => env('MAILBOX_ARCHIVE_PREFIX', 'filipinohomes-new/mailbox-archive'),
        'yearly_until' => (int) env('MAILBOX_ARCHIVE_YEARLY_UNTIL', 2025),
        'delay_months' => (int) env('MAILBOX_ARCHIVE_DELAY_MONTHS', 1),
        'timezone' => 'Asia/Manila',
    ],

    // Compose limits.
    'max_recipients' => 50,
    'max_attachment_mb' => 20, // total per message
];
