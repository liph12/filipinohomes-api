<?php

/*
|--------------------------------------------------------------------------
| Leuterio Realty → teams and team leaders
|--------------------------------------------------------------------------
|
| Read through config() everywhere, NEVER env() — once `php artisan
| config:cache` runs, env() returns null outside config files.
|
| Three pieces, kept apart on purpose (App\Services\LeuterioreRealty\LrTeamReconciler has the rules):
|
|   agents:sync-lr-status   also RECORDS the team LR names for each agent (agents.lr_team_*). Changes nobody's team.
|   agents:apply-lr-teams   compares the record with team_agents. A report unless --force, and --force is a reviewed batch.
|   sign-in                 the one place a team changes without a review, and only in the ways listed below.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | What sign-in may do
    |--------------------------------------------------------------------------
    |
    | additive  put an agent on the team LR names (join, or move when they have exactly one membership and no admin set it
    |           by hand), and make them its leader only when the team has no leader. It never takes a leader's flag away
    |           and never replaces one leader with another: those are for the reviewed apply.
    | off       sign-in changes no team. The record is still refreshed for the report.
    |
    */
    'signin' => env('LR_TEAM_SIGNIN', 'additive'),

    // Sign-in asks LR again only when the record is older than this; the hourly sync keeps it fresher than that for most.
    'signin_fresh_hours' => (int) env('LR_TEAM_SIGNIN_FRESH_HOURS', 24),

    /*
    |--------------------------------------------------------------------------
    | How old a record may be
    |--------------------------------------------------------------------------
    |
    | The sync re-asks about a found agent every 7 days (config/lr_status.php), so a record older than this means the sync
    | has stopped or keeps failing for that agent. Such a record is reported as stale and never applied.
    |
    */
    'max_record_age_days' => (int) env('LR_TEAM_MAX_RECORD_AGE_DAYS', 8),

    // agents:apply-lr-teams --force with only a --limit takes agents from the live differences, so it is capped; anything
    // bigger has to be a list somebody reviewed (--from-csv).
    'max_unreviewed_batch' => (int) env('LR_TEAM_MAX_UNREVIEWED_BATCH', 50),

];
