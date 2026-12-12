<?php

return [
    /*
    | Stale inquiries: an approved listing inquiry nobody on our side has answered is "stale" when its agent has not been
    | seen for `inactive_days`, or it has waited `reply_hours` since it was approved (or last reassigned). A secretary sees
    | the stale inquiries of their regions and can hand them to an active agent there.
    */
    'stale' => [
        'inactive_days' => (int) env('INQUIRY_STALE_INACTIVE_DAYS', 14),
        'reply_hours' => (int) env('INQUIRY_STALE_REPLY_HOURS', 24),
        // The page opens on inquiries that have waited this long or less; older ones are one click away.
        'recent_days' => (int) env('INQUIRY_STALE_RECENT_DAYS', 30),
    ],
];
