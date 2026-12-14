<?php

namespace App\Services\AiActions;

use App\Mcp\Support\AvatarHosts;
use App\Mcp\Support\ClientText;
use App\Mcp\Support\Refusal;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\Kinds\InquiryReplyAction;
use App\Services\AiActions\Kinds\MessageReplyAction;
use App\Services\McpInquiries\InquiriesService;
use App\Services\McpInquiries\InquiryFacts;
use App\Support\LeftCompany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a press on a prepared reply answers, from either of the two places it is pressed in the Claude chat: the reply box's own Send
 * (inquiry_reply_from_app) and Claude's Allow dialog (my_reply_confirm, called after the person said yes). One code for both, so the
 * two cannot answer differently: the send itself is PendingActions::finishInChat() (the person, their role and the switches checked
 * again, the thread held to the version they saw, one press doing it once), and this only turns its outcome into what the chat is told.
 * It never repeats the words.
 */
final class ReplyPress
{
    /** What is said for a reply that is not the person's, or not there. */
    public const NOT_THERE = 'This reply is not there any more.';

    public function __construct(
        private readonly PendingActions $actions,
        private readonly ReplyDrafts $drafts,
        private readonly MessageReplies $messages,
    ) {}

    /**
     * The person's own prepared reply (to an inquiry or to a direct message), whatever its state.
     *
     * @throws Refusal when it is not theirs, not there, or not a reply
     */
    public function draftOf(User $person, string $publicId): McpPendingAction
    {
        $action = $this->actions->find($person, $publicId);

        if ($action === null || ! in_array($action->kind, [InquiryReplyAction::key(), MessageReplyAction::key()], true)) {
            throw new Refusal(self::NOT_THERE);
        }

        return $action;
    }

    /** "Don't send": the reply is dropped, and nothing is sent. @return array<string, mixed> */
    public function drop(User $person, McpPendingAction $action): array
    {
        return $this->actions->decline($person, $action) ? ['state' => 'dropped'] : $this->over($action->fresh() ?? $action);
    }

    /**
     * Sends it: the words as the person left them in the box, or (null) the ones that were prepared.
     *
     * @param  string  $again  what the person is asked to do when the thread moved since they saw it
     * @return array<string, mixed>
     *
     * @throws Refusal when it cannot be sent (told as it is)
     */
    public function send(User $person, McpPendingAction $action, string $version, ?string $text, string $again): array
    {
        $out = $this->actions->finishInChat($person, $action->public_id, $version, ['text' => $text]);

        return match ($out['state']) {
            PendingActions::DONE => ['state' => 'sent', 'sent_at' => Carbon::now('Asia/Manila')->format('g:i A')],
            PendingActions::CHANGED => $this->changed($person, $action, $again),
            PendingActions::OVER => $this->over($out['action'] ?? $action),
            PendingActions::BUSY => $this->busy(),
            default => throw new Refusal($out['message'] ?? 'This reply could not be sent.'),
        };
    }

    /**
     * Who is in the picture the reply box draws: the person the reply is to (the header) and everyone who wrote one of the messages it
     * shows, each with their name and profile picture, because a thread can hold more than two people (an admin or a team leader who joined
     * it writes as themselves). Asked for by the box itself (the answer to this call goes to the box and not to the AI), so a picture's
     * address never reaches the model. A picture is one the box may show (AvatarHosts::url: ours, or one a Google or Facebook sign-in
     * brought; anything else is null and the box shows initials), and someone who has left Filipino Homes is "Former member" with none. It is
     * the person's own thread only, like everything else here, and the person themselves is not in the list (their own side has no picture).
     *
     * @return array{state: string, header: int, people: list<array{id: int, name: string|null, avatar: string|null}>}
     *
     * @throws Refusal when it is not the person's, or not there
     */
    public function people(User $person, McpPendingAction $action): array
    {
        $chat = (int) ($action->payload['chat_id'] ?? 0);

        if ($action->kind === MessageReplyAction::key()) {
            $found = $this->messages->chatOf($person, $chat);
            [$conversation, $header] = [$found?->conversation_id, $found?->other_user_id];
        } else {
            $found = $this->drafts->inquiryOf($person, $chat);
            [$conversation, $header] = [$found?->conversation_id, $found?->client_user_id];
        }

        if ($conversation === null || $header === null) {
            throw new Refusal(self::NOT_THERE);
        }

        $ids = [(int) $header];

        foreach ($this->drafts->lastMessageRows((int) $conversation) as $message) {
            if (! (bool) ($message->automated ?? false)) {
                $ids[] = (int) $message->user_id;
            }
        }

        $ids = array_values(array_filter(array_unique($ids), fn (int $id): bool => $id !== (int) $person->id));
        $left = $ids === [] ? [] : array_flip(LeftCompany::userIds()->whereIn('lu_a.user_id', $ids)->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
        $people = [];

        foreach ($ids === [] ? [] : DB::table('users as u')
            ->leftJoin('agents as a', fn ($join) => $join->on('a.user_id', '=', 'u.id')->whereNull('a.deleted_at'))
            ->whereIn('u.id', $ids)
            ->get(['u.id', 'u.name as account_name', 'u.avatar', 'a.first_name', 'a.last_name', 'a.avatar as agent_avatar']) as $row) {
            $gone = isset($left[(int) $row->id]);
            $name = InquiryFacts::name($row->first_name, $row->last_name, $row->account_name);

            $people[] = [
                'id' => (int) $row->id,
                'name' => $gone ? InquiriesService::FORMER_MEMBER : ($name === null ? null : (ClientText::fence($name, 80)['text'] ?? null)),
                'avatar' => $gone ? null : (AvatarHosts::url($row->avatar) ?? AvatarHosts::url($row->agent_avatar)),
            ];
        }

        return ['state' => 'people', 'header' => (int) $header, 'people' => $people];
    }

    /** It is being sent by another press right now. @return array<string, mixed> */
    public function busy(): array
    {
        return ['state' => 'busy', 'message' => 'It is being sent. Wait a moment.'];
    }

    /** It is not waiting any more: said as what happened to it. @return array<string, mixed> */
    public function over(McpPendingAction $action): array
    {
        return ['state' => 'over', 'message' => match ($action->status) {
            McpPendingAction::DONE => 'This reply was already sent.',
            McpPendingAction::SUPERSEDED => 'A newer reply was prepared for this conversation, so this one was dropped.',
            McpPendingAction::DECLINED => 'This reply was dropped.',
            McpPendingAction::EXPIRED => 'This reply expired. Ask Claude to prepare it again.',
            default => 'This reply cannot be sent any more.',
        }];
    }

    /** The thread moved since the person saw it: it is shown as it is now, with the version a new press has to carry. @return array<string, mixed> */
    private function changed(User $person, McpPendingAction $action, string $again): array
    {
        $chat = (int) ($action->payload['chat_id'] ?? 0);
        $words = (string) ($action->payload['text'] ?? '');
        $box = $action->kind === MessageReplyAction::key() ? $this->messages->box($person, $chat, $words) : $this->drafts->box($person, $chat, $words);

        return [
            'state' => 'changed',
            'message' => 'The conversation has changed since the reply was written. '.$again,
            'messages' => $box['messages'],
            'version' => $box['version'],
        ];
    }
}
