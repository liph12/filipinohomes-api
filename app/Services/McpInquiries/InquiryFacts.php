<?php

namespace App\Services\McpInquiries;

use App\Mcp\Support\ContactBlock;
use App\Services\Inquiry\InquiryAiReplyService;
use App\Services\Reports\Executive\ReportRange;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The small facts both inquiry readers (the queues and one thread) state the same way: a time as a Manila ISO
 * string and how long ago it was, a person's name, what is on file for how to reach someone (never the details
 * themselves: the database answers yes or no, so a number or an address is never even read into memory), and which
 * agents have been away from FH for the assistant's "inactive after" days.
 *
 * Plain selects only. Nothing here writes, and nothing touches what an inbox calls read.
 */
final class InquiryFacts
{
    /** A timestamp stored in UTC, as a Manila ISO string. */
    public static function manila(?string $utc): ?string
    {
        return $utc === null || $utc === '' ? null : Carbon::parse($utc, 'UTC')->setTimezone(ReportRange::TZ)->toIso8601String();
    }

    /** Whole minutes from a stored UTC time until now (never negative), or null without one. */
    public static function minutesSince(?string $utc): ?int
    {
        return $utc === null || $utc === '' ? null : max(0, (int) Carbon::parse($utc, 'UTC')->diffInMinutes(Carbon::now()));
    }

    /** How long it has been, in the plainest words: "20 minutes", "5 hours", "3 days 4 hours". */
    public static function waited(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes === 1 ? '1 minute' : $minutes.' minutes';
        }

        if ($minutes < 24 * 60) {
            $hours = intdiv($minutes, 60);

            return $hours === 1 ? '1 hour' : $hours.' hours';
        }

        $days = intdiv($minutes, 24 * 60);
        $hours = intdiv($minutes % (24 * 60), 60);

        return ($days === 1 ? '1 day' : $days.' days').($hours > 0 ? ' '.($hours === 1 ? '1 hour' : $hours.' hours') : '');
    }

    /**
     * A person's name as the inbox shows it: an agent by the first and last name of their profile (no middle name),
     * anyone else by their account's name. Cut short and on one line, since a person chose it.
     */
    public static function name(?string $first, ?string $last, ?string $account): ?string
    {
        $name = trim(trim((string) $first).' '.trim((string) $last));
        $name = $name !== '' ? $name : trim((string) $account);

        return $name === '' ? null : mb_substr((string) preg_replace('/\s+/u', ' ', $name), 0, 80);
    }

    /**
     * The columns that say whether a person has something on file to be reached by: yes or no, from the database.
     * Never the number or the address.
     *
     * @param  string  $user  the alias of the users table
     * @param  string  $agent  the alias of the agents table (their profile), which may be absent for a client
     * @return list<Expression>
     */
    public static function onFileColumns(string $user, string $agent, string $prefix): array
    {
        $filled = fn (string $column): string => "({$column} IS NOT NULL AND TRIM({$column}) <> '')";

        return [
            DB::raw('CASE WHEN '.$filled($user.'.mobile_no').' OR '.$filled($agent.'.mobile_no')." THEN 1 ELSE 0 END as {$prefix}_on_file_mobile"),
            DB::raw('CASE WHEN '.$filled($user.'.email')." THEN 1 ELSE 0 END as {$prefix}_on_file_email"),
            DB::raw('CASE WHEN '.$filled($agent.'.whats_app_no')." THEN 1 ELSE 0 END as {$prefix}_on_file_whatsapp"),
        ];
    }

    /**
     * @return array{on_file: bool, reach_by: list<string>, best_time: string|null}
     */
    public static function contact(object $row, string $prefix): array
    {
        return ContactBlock::of([
            'mobile' => (bool) $row->{$prefix.'_on_file_mobile'},
            'email' => (bool) $row->{$prefix.'_on_file_email'},
            'whatsapp' => (bool) $row->{$prefix.'_on_file_whatsapp'},
        ]);
    }

    /** The days after which the assistant counts an agent as away from FH. */
    public function inactiveDays(): int
    {
        return (int) app(InquiryAiReplyService::class)->settings()['inactive_agent_days'];
    }

    /**
     * Which of these agents (by user id) have not logged in or been active on FH for the assistant's "inactive
     * after" days: the Unanswered Inquiries page's own rule (its "Inactive agents" filter), for a handful of people
     * in two queries instead of a lookup per row.
     *
     * @param  list<int|string|null>  $userIds
     * @return array<int, true> the ones who have been away, by user id
     */
    public function away(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));

        if ($ids === []) {
            return [];
        }

        $cutoff = Carbon::now()->subDays($this->inactiveDays());

        $here = array_flip(array_map('intval', [
            ...DB::table('login_logs')->whereIn('user_id', $ids)->where('logged_in_at', '>=', $cutoff)->distinct()->pluck('user_id')->all(),
            ...DB::table('users')->whereIn('id', $ids)->where('last_online_at', '>=', $cutoff)->pluck('id')->all(),
        ]));

        $away = [];

        foreach ($ids as $id) {
            if (! isset($here[$id])) {
                $away[$id] = true;
            }
        }

        return $away;
    }
}
