<?php

/*
| Duplicate Names page (Agents & Teams). Read through config(), never env() outside this file.
*/

return [

    /*
    | When sign-in started requiring a Leuterio Realty account (and 3 FIRE certificates for agents). An account made before
    | this that LR no longer vouches for is badged "Legacy". Display only: nothing here blocks a sign-in.
    |
    | Code shipped 2026-03-18, but users.created_at was re-stamped by an import on 2026-04-23, so the date is a second
    | opinion: the badge also needs LR's answer to fail the rule.
    */
    'lr_gate_at' => env('LR_SIGNIN_GATE_AT', '2026-04-24 00:00:00'),

    // Live "Check LR now" calls, all admins together, per minute (LR allows 60 a minute per IP, shared with sign-ins).
    'live_checks_per_minute' => 20,
];
