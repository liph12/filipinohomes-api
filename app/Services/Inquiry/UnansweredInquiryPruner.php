<?php

namespace App\Services\Inquiry;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Old listing inquiries nobody on our side ever answered, and clearing them out (`inquiries:prune-unanswered`).
 *
 * An inquiry is cleared out when all of this holds:
 *
 *   - it is a listing inquiry sent before the cutoff (the chat's own date: when the client first wrote);
 *   - no person on our side ever wrote in it: not the listing's agent, not an agent it was handed to, not a team leader, a
 *     secretary or an admin. Wider than "the listing owner" on purpose: a thread someone did answer is a real exchange,
 *     whoever answered. The assistant's automatic messages are not an answer;
 *   - its client has been quiet since the cutoff: no message from them, and no new inquiry in the same chat. Someone who
 *     wrote again last week is still waiting, however old their first message is.
 *
 * "Cleared out" is a soft delete of the chat AND of its conversations. Both, because the lists and the reports read one or
 * the other: with only the chat marked, a query that starts from the conversations would go on counting it. Every row of
 * one run carries the same `deleted_at`, so a run can be told apart and undone. Nothing is erased, and a client who writes
 * about that listing again gets the chat back with a new inquiry in it (ChatController::store).
 *
 * Written with plain updates, not through the models: a run can cover thousands of rows, and a model delete would write an
 * audit row for each conversation. The command logs one line for the run instead.
 */
class UnansweredInquiryPruner
{
    /** How many chats one write covers. */
    private const CHUNK = 500;

    /** The first moment of that day in the Philippines, in the clock the tables are kept in (UTC). */
    public static function cutoff(string $date): Carbon
    {
        return Carbon::parse($date, InquiryAutoApprovalService::TIMEZONE)->startOfDay()->setTimezone(config('app.timezone'));
    }

    /** Listing inquiries sent before the cutoff that are still there, answered or not. */
    private function old(Carbon $before): Builder
    {
        return DB::table('chats as ch')
            ->where('ch.type', 'listing')
            ->whereNull('ch.deleted_at')
            ->where('ch.created_at', '<', $before);
    }

    /** Of those, the ones a person on our side wrote in. */
    private function answered(Builder $query, bool $answered = true): Builder
    {
        $reply = fn ($q) => $q->select(DB::raw(1))
            ->from('conversations as rc')
            ->join('messages as rm', 'rm.conversation_id', '=', 'rc.id')
            ->whereColumn('rc.chat_id', 'ch.id')
            ->whereColumn('rm.user_id', '!=', 'ch.user_id')
            ->where('rm.automated', false);

        return $answered ? $query->whereExists($reply) : $query->whereNotExists($reply);
    }

    /** The inquiries a run clears out (the rule at the top of the class), as a query on `chats as ch` with no columns chosen. */
    public function query(Carbon $before): Builder
    {
        return $this->answered($this->old($before), false)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('conversations as lc')
                ->whereColumn('lc.chat_id', 'ch.id')
                ->where(fn ($w) => $w
                    ->where('lc.created_at', '>=', $before)
                    ->orWhereExists(fn ($m) => $m->select(DB::raw(1))
                        ->from('messages as lm')
                        ->whereColumn('lm.conversation_id', 'lc.id')
                        ->whereColumn('lm.user_id', 'ch.user_id')
                        ->where('lm.created_at', '>=', $before))));
    }

    /**
     * What a run would clear out and what it would leave, in numbers.
     *
     * @return array{total:int, by_status:array<string,int>, oldest:?string, newest:?string, kept_answered:int, kept_followed_up:int}
     */
    public function summary(Carbon $before): array
    {
        // Where each one stands: the status of its newest conversation.
        $status = "COALESCE((SELECT sc.status FROM conversations sc WHERE sc.chat_id = ch.id AND sc.deleted_at IS NULL ORDER BY sc.id DESC LIMIT 1), 'none')";
        $byStatus = $this->query($before)
            ->selectRaw("{$status} as status, COUNT(*) as n")
            ->groupBy('status')
            ->orderByDesc('n')
            ->pluck('n', 'status')
            ->map(fn ($n) => (int) $n)
            ->all();

        $total = array_sum($byStatus);
        $range = $this->query($before)->selectRaw('MIN(ch.created_at) as oldest, MAX(ch.created_at) as newest')->first();
        $old = $this->old($before)->count();
        $answered = $this->answered($this->old($before))->count();

        return [
            'total' => $total,
            'by_status' => $byStatus,
            'oldest' => $range?->oldest,
            'newest' => $range?->newest,
            'kept_answered' => $answered,
            // Unanswered, but its client wrote again since the cutoff.
            'kept_followed_up' => max(0, $old - $answered - $total),
        ];
    }

    /**
     * The first few a run would clear out, oldest first: for a person to look at before applying it.
     *
     * @return list<object{id:int, created_at:string, listing:?string, status:?string}>
     */
    public function sample(Carbon $before, int $take = 10): array
    {
        return $this->query($before)
            ->leftJoin('listings as l', 'l.id', '=', 'ch.type_id')
            ->orderBy('ch.id')
            ->limit($take)
            ->get([
                'ch.id', 'ch.created_at', 'l.name as listing',
                DB::raw('(SELECT sc.status FROM conversations sc WHERE sc.chat_id = ch.id AND sc.deleted_at IS NULL ORDER BY sc.id DESC LIMIT 1) as status'),
            ])
            ->all();
    }

    /**
     * Clears them out, oldest first, `$limit` at most (0 = all of them).
     *
     * @return array{chats:int, conversations:int, deleted_at:string}
     */
    public function prune(Carbon $before, int $limit = 0): array
    {
        $stamp = Carbon::now()->format('Y-m-d H:i:s');
        $chats = 0;
        $conversations = 0;

        // Each pass reads from the start: what the pass before cleared out is no longer in the query.
        while (true) {
            $take = $limit > 0 ? min(self::CHUNK, $limit - $chats) : self::CHUNK;
            if ($take <= 0) {
                break;
            }

            $ids = $this->query($before)->orderBy('ch.id')->limit($take)->pluck('ch.id')->all();
            if ($ids === []) {
                break;
            }

            [$doneChats, $doneConversations] = DB::transaction(fn () => [
                DB::table('chats')->whereIn('id', $ids)->whereNull('deleted_at')->update(['deleted_at' => $stamp]),
                DB::table('conversations')->whereIn('chat_id', $ids)->whereNull('deleted_at')->update(['deleted_at' => $stamp]),
            ]);
            $chats += $doneChats;
            $conversations += $doneConversations;

            // Nothing written although something was read: another run got there first. Stop, never spin.
            if ($doneChats === 0) {
                break;
            }
        }

        return ['chats' => $chats, 'conversations' => $conversations, 'deleted_at' => $stamp];
    }
}
