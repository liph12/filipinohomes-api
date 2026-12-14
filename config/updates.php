<?php

/*
|--------------------------------------------------------------------------
| "What's new": the monthly digest email
|--------------------------------------------------------------------------
|
| The Updates page and the pop-up need no setting. Only the digest leaves the building, so its switch lives here, on the
| host that runs the scheduler (api2's .env), and it ships OFF:
|
|   off       — nothing is sent and nothing is queued. The commands report who would get it.
|   whitelist — the audience is queued, but nothing goes to them. `updates:drain-digest --sample` sends ONE preview
|               to `test_recipients`, with how many people would get the real one named in the subject.
|   live      — the queue is drained to the real people, a few at a time (see per_run and daily_cap).
|
| A typo in the mode means "sends nothing" (the command refuses it), never "mails every agent".
|
| Why the pace: about 6,000 agents on one send would run into the sending limit of the accounts that also carry sign-in
| codes, and a limit that stops login emails stops everyone. So the digest is queued once a month and drained in small
| batches, and it stops at the first account-level error (a limit, a block, a login problem), leaving the rest queued.
|
*/

return [
    'digest' => [
        'send_mode' => env('UPDATES_DIGEST_SEND_MODE', 'off'),

        'test_recipients' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('UPDATES_DIGEST_TEST_RECIPIENTS', ''))
        ))),

        // The most emails one run (every five minutes, 08:00-18:00 Manila) sends, and the most in one Manila day.
        'per_run' => (int) env('UPDATES_DIGEST_PER_RUN', 20),
        'daily_cap' => (int) env('UPDATES_DIGEST_DAILY_CAP', 300),

        // Not seen for this long: not emailed. An agent who has not signed in for three months is not reading a digest.
        'stale_days' => 90,

        // One address is tried this many times before it is marked failed (an account-level error does not count).
        'max_attempts' => 3,
    ],
];
