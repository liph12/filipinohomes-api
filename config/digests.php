<?php

/*
|--------------------------------------------------------------------------
| Scheduled digests: the daily inquiry summary and the admins' morning brief
|--------------------------------------------------------------------------
|
| Whether a digest is ON is an admin's choice (System Settings: the settings
| KV). This file is the server's own say on whether anything may leave:
|
|   off       — nothing is sent. The commands still resolve who would get what
|               and report it. THIS IS THE DEFAULT and what ships; flipping it
|               is a deliberate act.
|   whitelist — every email is redirected to `test_recipients`, with the real
|               audience named in the subject.
|   live      — real emails to the real recipients.
|
| It mirrors birthdays.send_mode and natcon.send_mode: the failure mode of a
| typo is "sends nothing", not "mails every secretary".
|
*/

return [
    'send_mode' => env('DIGEST_SEND_MODE', 'off'),

    'test_recipients' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('DIGEST_TEST_RECIPIENTS', ''))
    ))),

    /*
    | Where a live send is claimed, so that two hosts running the scheduler
    | never send the same email twice. It has to be a store both hosts share
    | (the database), never the per-host file cache.
    */
    'claim_store' => env('DIGEST_CLAIM_STORE', 'database'),

    /*
    | The extra addresses an admin can add to a region's daily summary may only be on these domains (comma separated, for
    | example the company's). Empty = any address. The summary names clients, agents and listings, so this is how it is kept
    | from going to an address outside the company. Every change to the list is in System Logs either way.
    */
    'extra_domains' => array_values(array_filter(array_map(
        fn (string $domain): string => strtolower(trim($domain)),
        explode(',', (string) env('DIGEST_EXTRA_DOMAINS', ''))
    ))),
];
