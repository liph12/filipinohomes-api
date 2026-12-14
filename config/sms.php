<?php

$numbers = fn (string $key): array => array_values(array_filter(array_map('trim', explode(',', (string) env($key, '')))));

return [
    /*
    | Semaphore, the SMS gateway: the account the NATCON SMS Manager sends through from its own API. The sender name
    | must be one registered on that account (at most 11 letters or digits); unset, the account's default is used.
    | Read through config() only: config:cache runs on every deploy, and env() outside a config file is null after it.
    */
    'semaphore' => [
        'key' => (string) env('SEMAPHORE_API_KEY', ''),
        'sender_name' => env('SEMAPHORE_SENDER_NAME'),
        // The text goes out after the response, so nobody waits on it: this only bounds a call that hangs.
        'timeout' => (int) env('SEMAPHORE_TIMEOUT', 10),
    ],

    /*
    | "You have a new inquiry" texts to the agent (App\Services\Inquiry\InquirySmsNotifier), sent where the agent's
    | email and push are sent.
    |
    | off       → nothing is sent and nothing is written. The default: a text costs a credit and cannot be recalled.
    | whitelist → every text goes to test_numbers instead of the agent, marked "[TEST -> the agent's name]".
    | live      → the agent's own phone.
    |
    | Its own switch, not the NATCON API's: the two are separate servers, and going live there must not go live here.
    |
    | The caps hold whatever arrives (a burst of inquiries, a wave of fake accounts, a bug that loops): at most
    | daily_cap texts in all, and agent_daily_cap to one agent, in any 24 hours. 0 is no cap. Past a cap the inquiry is
    | still delivered by email and push as before; only the text is left out.
    |
    | daily_cap is what stands between a mistake and the account's credits. agent_daily_cap keeps one agent's phone
    | from being flooded: 30 is well above a busy agent's day, and one person can open only 10 new conversations a day
    | (ChatRateLimitService), so reaching it takes several senders at once.
    */
    'inquiry' => [
        'send_mode' => env('INQUIRY_SMS_SEND_MODE', 'off'),
        'test_numbers' => $numbers('INQUIRY_SMS_TEST_NUMBERS'),
        'agent_daily_cap' => (int) env('INQUIRY_SMS_AGENT_DAILY_CAP', 30),
        'daily_cap' => (int) env('INQUIRY_SMS_DAILY_CAP', 500),
    ],
];
