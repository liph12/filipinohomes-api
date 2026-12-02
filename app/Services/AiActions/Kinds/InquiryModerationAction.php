<?php

namespace App\Services\AiActions\Kinds;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Models\Conversation;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\ActionRefused;
use App\Services\AiActions\InquiryModerationFacts;
use App\Services\AiActions\InquiryModerationReader;
use App\Services\AiActions\Preview;
use App\Services\Inquiry\InquiryModerationService;

/**
 * Accepting or rejecting inquiries that wait for approval: the decision an admin confirms on the website after Claude
 * prepared it (fh_inquiry_moderation_prepare). What is done is the Listing Inquiries page's own Accept and Reject, through
 * InquiryModerationService (the same service the endpoints and the scheduled approver run: the same status write, the
 * same agent attach, the same email and push, the same audit); the confirm page shows what follows, from the service's
 * own rules.
 *
 * The payload is the `decision` (accept or reject) and the `chat_ids` (one to ten, no repeats), the ids fh_inquiries gives.
 * It has no record of its own, so a newer proposal never replaces an older one. Who may confirm it: an admin.
 *
 * It is all or nothing. Every conversation is read again under a lock and the decision is refused, with nothing done, if
 * any of them is not waiting any more; they are then decided inside one transaction that is undone as a whole if anything
 * fails, and nothing is emailed or pushed until it has committed (InquiryModerationService).
 */
final class InquiryModerationAction implements ActionKind
{
    public const KEY = 'inquiry_moderation';

    public const DECISIONS = ['accept', 'reject'];

    public function __construct(
        private readonly InquiryModerationReader $reader,
        private readonly InquiryModerationService $moderation,
    ) {}

    public static function key(): string
    {
        return self::KEY;
    }

    public function confirmable(): bool
    {
        return true;
    }

    public function title(McpPendingAction $action): string
    {
        return self::summary($this->decision($action), count($this->chatIds($action)));
    }

    public function openPath(McpPendingAction $action): string
    {
        return '/connect/action?id='.$action->public_id;
    }

    public function preview(McpPendingAction $action, User $person): Preview
    {
        $decision = $this->decision($action);
        $ids = $this->chatIds($action);
        $facts = $this->reader->facts($ids);
        $blocked = $this->blocked($decision, $ids, InquiryModerationReader::statuses($facts));
        $summary = self::summary($decision, count($ids));
        $after = $decision === 'reject' ? 'Rejected' : 'Accepted';

        $rows = [];

        foreach ($ids as $chatId) {
            $one = $facts[$chatId] ?? null;
            $rows[] = $one === null
                ? ['label' => "Inquiry #{$chatId}", 'before' => 'Not found', 'after' => 'Not changed']
                : ['label' => $this->rowLabel($one), 'before' => InquiryModerationReader::label($one->status), 'after' => $one->waiting() ? $after : 'Not changed'];
        }

        $single = count($ids) === 1 ? ($facts[$ids[0]] ?? null) : null;

        return new Preview(
            $summary,
            count($ids) === 1
                ? ['type' => 'inquiry', 'label' => 'Inquiry #'.$ids[0], 'link' => $single === null ? null : McpLinks::adminInquiryThread($single->listingSlug, $single->chatId)]
                : ['type' => 'inquiries', 'label' => count($ids).' inquiries waiting for approval', 'link' => McpLinks::adminInquiries()],
            $rows,
            $blocked === null ? $this->reader->consequences($decision, $facts) : [],
            $summary,
            $blocked,
        );
    }

    /**
     * What decides the outcome: for each inquiry its latest conversation and the state it is in. Not the client's messages
     * or the agent's activity, which move all day and do not change what accepting or rejecting does.
     */
    public function fingerprint(McpPendingAction $action): string
    {
        $ids = $this->chatIds($action);
        sort($ids);
        $facts = $this->reader->facts($ids);

        return hash('sha256', implode('|', [
            self::KEY,
            ...array_map(fn (int $chatId): string => isset($facts[$chatId]) ? $chatId.':'.$facts[$chatId]->conversationId.':'.$facts[$chatId]->status : $chatId.':none', $ids),
        ]));
    }

    /** An admin only: the moderation endpoints let an admin decide any inquiry, and an agent or a team leader only their own. */
    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        return McpRole::of($person) === McpRole::Admin;
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        if (! $this->mayConfirm($action, $person)) {
            throw new ActionRefused('Only an admin can accept or reject inquiries.');
        }

        $decision = $this->decision($action);
        $ids = $this->chatIds($action);

        if ($decision === '' || count($ids) > InquiryModerationReader::MAX) {
            throw new ActionRefused('That is not a decision on up to '.InquiryModerationReader::MAX.' inquiries.');
        }

        // Every conversation of these inquiries is read again under a lock, in one order, in one read: what is decided is what
        // is true now, and two admins pressing at once cannot both decide the same inquiry. The latest of each chat is the one
        // the endpoints act on.
        $latest = Conversation::query()->whereIn('chat_id', $ids)->orderBy('id')->lockForUpdate()->get()
            ->groupBy('chat_id')->map(fn ($conversations): Conversation => $conversations->sortByDesc('id')->first());
        $facts = $this->reader->facts($ids);

        $statuses = [];

        foreach ($ids as $chatId) {
            $statuses[$chatId] = isset($facts[$chatId]) && $latest->has($chatId) ? (string) $latest[$chatId]->status : null;
        }

        $refusal = $this->blocked($decision, $ids, $statuses);

        if ($refusal !== null) {
            throw new ActionRefused($refusal);
        }

        // The same call the Accept and Reject buttons make, as the person: the service's own audit source and effects.
        foreach ($ids as $chatId) {
            $decision === 'accept' ? $this->moderation->accept($latest[$chatId], $person) : $this->moderation->reject($latest[$chatId], $person);
        }

        $count = count($ids);
        $one = $count === 1 ? $facts[$ids[0]] : null;

        return [
            'message' => $count.' '.($count === 1 ? 'inquiry' : 'inquiries').' '.($decision === 'accept' ? 'accepted' : 'rejected').'.',
            'link' => $one === null ? McpLinks::adminInquiries() : McpLinks::adminInquiryThread($one->listingSlug, $one->chatId),
            'link_label' => $one === null ? 'Open the inquiries' : 'Open the conversation',
        ];
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, string|null>  $statuses
     */
    private function blocked(string $decision, array $ids, array $statuses): ?string
    {
        return $decision === '' ? 'That is not a decision on an inquiry.' : $this->reader->refusal($ids, $statuses);
    }

    /** "Accept 3 inquiries" / "Reject 1 inquiry": the page's summary, its button and the list's title. */
    private static function summary(string $decision, int $count): string
    {
        return ($decision === 'reject' ? 'Reject' : 'Accept').' '.$count.' '.($count === 1 ? 'inquiry' : 'inquiries');
    }

    /** "Inquiry #12 · Condo in Cebu IT Park · from Juan Dela Cruz to Maria Santos": who sent it and who it is for, never how to reach them. */
    private function rowLabel(InquiryModerationFacts $one): string
    {
        $who = array_filter([$one->client === null ? null : 'from '.$one->client, $one->agent === null ? null : 'to '.$one->agent]);

        return implode(' · ', array_filter(['Inquiry #'.$one->chatId, $one->listingName, $who === [] ? null : implode(' ', $who)]));
    }

    private function decision(McpPendingAction $action): string
    {
        $decision = (string) (($action->payload ?? [])['decision'] ?? '');

        return in_array($decision, self::DECISIONS, true) ? $decision : '';
    }

    /** @return list<int> the chats named, each once, in the order they were given */
    private function chatIds(McpPendingAction $action): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) (($action->payload ?? [])['chat_ids'] ?? [])), fn (int $id): bool => $id > 0)));
    }
}
