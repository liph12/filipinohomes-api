<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        // The admin Mailbox's own SMTP (info@ on Hostinger). Independent of
        // MAIL_* so switching the app's mailer never breaks the mailbox.
        // See config/mailbox.php.
        'mailbox' => [
            'transport' => 'smtp',
            'scheme' => env('MAILBOX_SMTP_SCHEME', 'smtps'),
            'host' => env('MAILBOX_SMTP_HOST', 'smtp.hostinger.com'),
            'port' => env('MAILBOX_SMTP_PORT', 465),
            'username' => env('MAILBOX_SMTP_USERNAME', env('MAILBOX_USERNAME', 'info@filipinohomes.com')),
            'password' => env('MAILBOX_SMTP_PASSWORD', env('MAILBOX_PASSWORD')),
            'timeout' => 30,
            'local_domain' => 'filipinohomes.com',
        ],

        // The admin Mailbox's SMTP for inquiry@ (same server as info@, its own
        // login): a reply written while viewing that mailbox is sent from it.
        'mailbox_inquiry' => [
            'transport' => 'smtp',
            'scheme' => env('MAILBOX_SMTP_SCHEME', 'smtps'),
            'host' => env('MAILBOX_SMTP_HOST', 'smtp.hostinger.com'),
            'port' => env('MAILBOX_SMTP_PORT', 465),
            'username' => env('MAILBOX_INQUIRY_USERNAME', 'inquiry@filipinohomes.com'),
            'password' => env('MAILBOX_INQUIRY_PASSWORD'),
            'timeout' => 30,
            'local_domain' => 'filipinohomes.com',
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        // The website's two SMTP accounts, used together by `failover` below
        // (MAIL_MAILER=failover). Each keeps its own login so switching never
        // means commenting lines out of .env.
        'gmail' => [
            'transport' => 'smtp',
            'label' => 'Googlemail',
            'host' => env('MAIL_GMAIL_HOST', 'smtp.googlemail.com'),
            'port' => env('MAIL_GMAIL_PORT', 465),
            'username' => env('MAIL_GMAIL_USERNAME'),
            'password' => env('MAIL_GMAIL_PASSWORD'),
            // Short, so a server that doesn't answer hands over to the next account quickly.
            'timeout' => (int) env('MAIL_TIMEOUT', 10),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'hostinger' => [
            'transport' => 'smtp',
            'label' => 'Hostinger',
            'host' => env('MAIL_HOSTINGER_HOST', 'smtp.hostinger.com'),
            'port' => env('MAIL_HOSTINGER_PORT', 465),
            'username' => env('MAIL_HOSTINGER_USERNAME'),
            'password' => env('MAIL_HOSTINGER_PASSWORD'),
            'timeout' => (int) env('MAIL_TIMEOUT', 10),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        // Every email goes through the first account; if it's refused or the
        // server doesn't answer, the same email is sent through the next one.
        // MAIL_FAILOVER is the default order; System Settings → Email Health
        // can pick which account goes first (App\Support\MailFailover). Our own
        // transport (App\Mail\Transport\FailoverTransport), not Laravel's, so
        // Email Health learns which account failed even when the next one
        // delivered the email.
        'failover' => [
            'transport' => 'fh_failover',
            'mailers' => array_values(array_filter(array_map('trim', explode(',', (string) env('MAIL_FAILOVER', 'gmail,hostinger'))))),
            // An account that just failed is tried last for this long.
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    // Reply-To on automated emails people should answer on the website
    // instead (chat reminders). Replies to it are not read.
    'no_reply_address' => env('MAIL_NO_REPLY_ADDRESS', 'no-reply@filipinohomes.com'),

    // Public base URL for email icons (App\Support\EmailAsset). Empty = the
    // API's APP_URL, or the live API when APP_URL is local (localhost /
    // 127.0.0.1), since Gmail can't load images from a developer's machine.
    'asset_url' => env('MAIL_ASSET_URL'),

    // Addresses that deliver INTO the info@ mailbox (Hostinger forwarders /
    // aliases, e.g. itadmin@filipinohomes.com → info@). Comma-separated.
    // The app treats them as info@ itself: never BCC'd next to info@ and not
    // sent their own copy of daily reports, so info@ gets each email once.
    'shared_inbox_aliases' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MAIL_SHARED_INBOX_ALIASES', '')),
    ))),

    // Mailboxes of their own that receive every email addressed to the shared
    // inbox (listing inquiries, Get In Touch, Contact Us, the website analytics
    // report): they are put in To: next to info@. Comma-separated; empty turns
    // it off. Receiving only: From and the SMTP accounts are not touched.
    // Not for a forwarder into info@ (that is MAIL_SHARED_INBOX_ALIASES above).
    'shared_inbox_copies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MAIL_SHARED_INBOX_COPIES', 'inquiry@filipinohomes.com')),
    ))),

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', 'Example'),
    ],

];
