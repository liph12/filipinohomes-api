<?php

namespace App\Services\AiActions;

use App\Services\Inquiry\InquiryAiReplyService;
use App\Services\McpInquiries\InquiryFacts;
use App\Services\Reports\Executive\ReportQueries;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a prepared decision on inquiries (accept or reject) is read from: which of the chats are waiting for approval,
 * each inquiry as it is now, the one list of reasons a decision cannot be made (told on the confirm page and by the tool
 * alike), and what follows from it by the website's own rules (InquiryModerationService).
 *
 * Reads only, with named columns: a client's phone number and email address are never selected, a client's text is not
 * read at all (only the name they gave), and no listing model is loaded (their loading writes).
 */
final class InquiryModerationReader
{
    /** The most inquiries one decision names. */
    public const MAX = 10;

    public function __construct(
        private readonly ReportQueries $reports,
        private readonly InquiryAiReplyService $assistant,
    ) {}

    /** A conversation's state as the Listing Inquiries page words it. */
    public static function label(string $status): string
    {
        return match ($status) {
            'pending' => 'Waiting for approval',
            'accepted' => 'Accepted',
            'rejected' => 'Rejected',
            'closed' => 'Closed',
            default => ucfirst($status),
        };
    }

    /**
     * Which of these chats are inquiries waiting for approval as fh_inquiries lists them (queue pending_approval, the AI
     * Report's "Pending approval now"): the ids the tool may prepare a decision for.
     *
     * @param  list<int>  $chatIds
     * @return list<int>
     */
    public function inQueue(array $chatIds): array
    {
        if ($chatIds === []) {
            return [];
        }

        return $this->reports->pendingInquiries()->whereIn('chats.id', $chatIds)->pluck('chats.id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * Each inquiry as it is now, by chat id: its latest conversation (the one the moderation endpoints act on), whatever
     * state that is in. A chat that is gone, or has no conversation, is not in the result.
     *
     * @param  list<int>  $chatIds
     * @return array<int, InquiryModerationFacts>
     */
    public function facts(array $chatIds): array
    {
        if ($chatIds === []) {
            return [];
        }

        $rows = DB::table('chats')
            ->joinSub($this->latest($chatIds), 'lc', 'lc.chat_id', '=', 'chats.id')
            ->join('conversations as cv', 'cv.id', '=', 'lc.cid')
            ->leftJoin('listings as l', fn ($join) => $join->on('l.id', '=', 'chats.type_id')->where('chats.type', 'listing'))
            ->leftJoin('users as client', 'client.id', '=', 'chats.user_id')
            ->leftJoin('users as agent_user', 'agent_user.id', '=', 'cv.agent_user_id')
            ->leftJoin('agents as agent_profile', fn ($join) => $join->on('agent_profile.user_id', '=', 'cv.agent_user_id')->whereNull('agent_profile.deleted_at'))
            ->whereIn('chats.id', $chatIds)
            ->whereNull('chats.deleted_at')
            ->get([
                'chats.id as chat_id', 'cv.id as conversation_id', 'cv.status as status', 'cv.agent_user_id as agent_user_id',
                'l.name as listing_name', 'l.slug as listing_slug', 'client.name as client_name',
                'agent_profile.first_name as agent_first', 'agent_profile.last_name as agent_last', 'agent_user.name as agent_account_name',
            ]);

        $facts = [];

        foreach ($rows as $row) {
            $facts[(int) $row->chat_id] = new InquiryModerationFacts(
                (int) $row->chat_id,
                (int) $row->conversation_id,
                (string) $row->status,
                $this->line($row->listing_name, 160),
                $this->line($row->listing_slug, 200),
                $this->line($row->client_name, 80),
                InquiryFacts::name($row->agent_first, $row->agent_last, $row->agent_account_name),
                $row->agent_user_id !== null,
            );
        }

        return $facts;
    }

    /**
     * The latest conversation of each chat (as the AI Report's "Pending approval now" takes it), by chat id: a plain read of
     * the conversations table, so the rows behind it can be locked on their own.
     *
     * @param  list<int>  $chatIds
     * @return array<int, int> chat id => conversation id
     */
    public function latestConversations(array $chatIds): array
    {
        if ($chatIds === []) {
            return [];
        }

        $ids = [];

        foreach ($this->latest($chatIds)->get() as $row) {
            $ids[(int) $row->chat_id] = (int) $row->cid;
        }

        return $ids;
    }

    /**
     * Why this decision cannot be made now, in words fit to tell the admin, or null when it can: nothing is named, an
     * inquiry is gone, or one is not waiting for approval any more (someone decided it, or it was never one).
     *
     * @param  list<int>  $chatIds
     * @param  array<int, string|null>  $statuses  each chat's latest conversation's status, by chat id; null or absent for an inquiry that is gone
     */
    public function refusal(array $chatIds, array $statuses): ?string
    {
        if ($chatIds === []) {
            return 'There is no inquiry left to decide.';
        }

        $lines = [];

        foreach ($chatIds as $chatId) {
            $status = $statuses[$chatId] ?? null;

            if ($status === null) {
                $lines[] = "Inquiry #{$chatId} could not be found.";
            } elseif ($status !== 'pending') {
                $lines[] = "Inquiry #{$chatId} is not waiting for approval any more (it is ".strtolower(self::label($status)).').';
            }
        }

        return $lines === [] ? null : implode(' ', $lines);
    }

    /**
     * Each inquiry's state by chat id, as the page and the fingerprint read it.
     *
     * @param  array<int, InquiryModerationFacts>  $facts
     * @return array<int, string>
     */
    public static function statuses(array $facts): array
    {
        return array_map(fn (InquiryModerationFacts $one): string => $one->status, $facts);
    }

    /**
     * What follows from the decision, from what InquiryModerationService does: an accepted inquiry's agent is added to the
     * conversation and told (an email, or a push for an agent who prefers it), the client's message reaches them, and the
     * assistant may give the client its first reply; a rejected inquiry never reaches the agent and nobody is told.
     *
     * @param  array<int, InquiryModerationFacts>  $facts
     * @return list<string>
     */
    public function consequences(string $decision, array $facts): array
    {
        $count = count($facts);

        if ($decision === 'reject') {
            return [
                $count === 1 ? 'The inquiry is marked as rejected and never reaches the agent.' : 'The inquiries are marked as rejected and never reach their agents.',
                $count === 1 ? 'The client is not told.' : 'The clients are not told.',
            ];
        }

        $lines = [];
        $without = count(array_filter($facts, fn (InquiryModerationFacts $one): bool => ! $one->hasAgent));

        if ($without < $count) {
            $lines[] = $count === 1
                ? 'The listing\'s agent is added to the conversation and told about it, by email or by a push notification if they prefer that.'
                : 'Each listing\'s agent is added to its conversation and told about it, by email or by a push notification if they prefer that.';
            $lines[] = $count === 1 ? 'The client\'s message reaches the agent in their inbox.' : 'The clients\' messages reach their agents in their inboxes.';
        }

        if ($without > 0) {
            $lines[] = $without === 1 ? 'One of them has no agent, so nobody is told about it.' : "{$without} of them have no agent, so nobody is told about those.";
        }

        $assistant = $this->assistant->settings();

        if ($assistant['enabled'] && $assistant['ack_enabled']) {
            $lines[] = $count === 1 ? 'The inquiry assistant, which is switched on, gives the client its first reply.' : 'The inquiry assistant, which is switched on, gives each client its first reply.';
        }

        return $lines;
    }

    /**
     * The latest conversation of each of these chats, as a query: the chat id and the conversation's (cid).
     *
     * @param  list<int>  $chatIds
     */
    private function latest(array $chatIds): Builder
    {
        return DB::table('conversations')->whereNull('deleted_at')->whereIn('chat_id', $chatIds)->groupBy('chat_id')->select('chat_id', DB::raw('MAX(id) as cid'));
    }

    /** Text somebody chose, on one line and cut short. */
    private function line(?string $text, int $max): ?string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', (string) $text));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
