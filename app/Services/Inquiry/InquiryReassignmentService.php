<?php

namespace App\Services\Inquiry;

use App\Exceptions\InquiryReassignmentException;
use App\Jobs\SendInquiryReviewNotification;
use App\Mail\InquiriesAssignedMailer;
use App\Mail\InquiryReassignedMailer;
use App\Mail\MessageNotificationMailer;
use App\Models\Audit;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * A secretary (or an admin) hands a stale inquiry to another active agent.
 *
 * What changes, all in one transaction with the conversation row locked, after re-checking everything the screen showed:
 *   - conversations.agent_user_id is the new agent, and conversations.reassigned_at restarts the "no reply in 24 hours" clock
 *   - the new agent joins the chat (conversation_users), which is what lets them see and answer it
 *   - the original agent is taken out of the chat (every conversation of it): it leaves their inbox and they can no longer open it
 *   - one inquiry_reassignments row and one audit row say who moved it, from whom, to whom, and why. The audit row
 *     (event "reassigned", System Logs) carries both agents' names, the reasons, the listing, where the person did it
 *     from (IP, browser, page) and, for a bulk move, one batch id shared by every inquiry moved in that action
 * Nothing is written into the chat: the client is not told. The listing stays the original agent's.
 *
 * After the commit the new agent gets the same email and push an approved inquiry gives, and the original agent gets a short
 * notice (both best-effort: a failed email never undoes the hand-over).
 */
class InquiryReassignmentService
{
    public function __construct(private readonly StaleInquiryService $stale) {}

    /**
     * @param  int  $fromAgentUserId  who the screen said had it; refused (409) when someone else has it by now
     */
    public function reassign(User $actor, int $conversationId, int $fromAgentUserId, int $toAgentUserId): void
    {
        $moved = $this->move($actor, $conversationId, $fromAgentUserId, $toAgentUserId, null);

        // Everything below leaves the database (email, push): it waits for the commit, and never undoes the hand-over.
        $this->notify($actor, $conversationId, $fromAgentUserId, $toAgentUserId, $moved['reasons'], $moved['listing']);
    }

    /** The most inquiries one batch may move: a person confirms what they can see, and no agent is buried in one action. */
    public const MAX_BATCH = 25;

    /**
     * Hand several inquiries to one agent. Each is its own locked transaction through the same checks as a single hand-over, so
     * one that was answered meanwhile, or is outside the person's regions, is skipped and the rest still go: the answer says
     * which. People are told once, not once per inquiry: the new agent gets one email, and each agent something was taken from
     * gets one.
     *
     * @param  list<array{conversation_id: int, from_agent_user_id: int}>  $items
     * @return array{moved: list<int>, skipped: list<array{conversation_id: int, reason: string}>}
     */
    public function reassignMany(User $actor, array $items, int $toAgentUserId): array
    {
        if (count($items) > self::MAX_BATCH) {
            throw new InquiryReassignmentException('Move at most '.self::MAX_BATCH.' inquiries at a time.', 422);
        }

        $moved = [];
        $skipped = [];
        // One id for the whole action, on every audit row it writes, so System Logs can show them as one.
        $batch = (string) Str::uuid();
        $taken = [];   // from agent => [listing names] (by moved inquiry)
        $reasons = [];
        $seen = [];

        foreach ($items as $item) {
            $id = (int) $item['conversation_id'];

            if (isset($seen[$id])) {
                continue; // the same inquiry twice in one request
            }

            $seen[$id] = true;

            try {
                $done = $this->move($actor, $id, (int) $item['from_agent_user_id'], $toAgentUserId, $batch);
            } catch (InquiryReassignmentException $e) {
                $skipped[] = ['conversation_id' => $id, 'reason' => $e->getMessage()];

                continue;
            }

            $moved[] = $id;
            $taken[(int) $item['from_agent_user_id']][] = $done['listing'];
            $reasons[(int) $item['from_agent_user_id']] = array_values(array_unique([...($reasons[(int) $item['from_agent_user_id']] ?? []), ...$done['reasons']]));
        }

        if ($moved !== []) {
            $this->notifyBatch($toAgentUserId, $moved, $taken, $reasons);
        }

        return ['moved' => $moved, 'skipped' => $skipped];
    }

    /**
     * One inquiry: re-check everything under a lock, then change it. Throws InquiryReassignmentException (404/409/422) when it
     * cannot be moved.
     *
     * @param  ?string  $batch  the bulk action this move is part of (null for a single hand-over)
     * @return array{reasons: list<string>, listing: ?string, chat_id: int}
     */
    private function move(User $actor, int $conversationId, int $fromAgentUserId, int $toAgentUserId, ?string $batch): array
    {
        $regions = $this->stale->regionsFor($actor);

        return DB::transaction(function () use ($actor, $regions, $conversationId, $fromAgentUserId, $toAgentUserId, $batch): array {
            // Two people moving the same inquiry at once: the second waits here, then finds it already moved.
            $locked = DB::table('conversations')->where('id', $conversationId)->lockForUpdate()->first();

            $row = $locked === null ? null : $this->stale->find($regions, $conversationId);

            if ($row === null) {
                throw new InquiryReassignmentException('That inquiry is not in your list.', 404);
            }

            if ((int) $locked->agent_user_id !== $fromAgentUserId) {
                throw new InquiryReassignmentException('Someone has already moved this inquiry. Reload the list.', 409);
            }

            if (! $this->stale->stillOpen($regions, $conversationId)) {
                throw new InquiryReassignmentException('This inquiry has been answered, or is no longer stale.', 409);
            }

            $reasons = $this->stale->reasonsOf($row, $this->stale->thresholds());

            $target = $this->stale->candidateQuery($regions, $fromAgentUserId, (int) $row->chat_id)
                ->where('u.id', $toAgentUserId)
                ->first(['u.id', 'u.name', 'a.region', 'a.first_name', 'a.last_name']);

            if ($target === null) {
                throw new InquiryReassignmentException('That agent cannot take this inquiry: they must be active, seen in the last '.$this->stale->thresholds()['inactive_days'].' days and '.($regions instanceof \App\Support\TeamSecretaryScope ? 'on your team.' : 'in your regions.'), 422);
            }

            $now = now();

            DB::table('conversations')->where('id', $conversationId)->update([
                'agent_user_id' => $toAgentUserId,
                'reassigned_at' => $now,
                'updated_at' => $now,
            ]);

            // The original agent leaves the whole chat (a re-inquiry after a rejection has more than one conversation).
            $conversationIds = DB::table('conversations')->where('chat_id', $row->chat_id)->pluck('id')->all();
            DB::table('conversation_users')->whereIn('conversation_id', $conversationIds)->where('user_id', $fromAgentUserId)->delete();

            DB::table('conversation_users')->updateOrInsert(
                ['conversation_id' => $conversationId, 'user_id' => $toAgentUserId],
                ['last_read_at' => null, 'last_notified_at' => $now, 'removed_at' => null, 'archived_at' => null, 'purged_at' => null, 'updated_at' => $now, 'created_at' => $now],
            );

            DB::table('inquiry_reassignments')->insert([
                'conversation_id' => $conversationId,
                'from_agent_user_id' => $fromAgentUserId,
                'to_agent_user_id' => $toAgentUserId,
                'reassigned_by' => $actor->id,
                'reason' => implode(',', $reasons),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit($actor, $conversationId, $row, $target, $reasons, $batch);

            return ['reasons' => $reasons, 'listing' => $row->listing_name, 'chat_id' => (int) $row->chat_id];
        });
    }

    /**
     * One email to the new agent (how many, which listings) and one to each agent something was taken from. No push, no
     * per-inquiry email: twenty inquiries are not twenty messages.
     *
     * @param  list<int>  $moved
     * @param  array<int, list<?string>>  $taken
     * @param  array<int, list<string>>  $reasons
     */
    private function notifyBatch(int $toUserId, array $moved, array $taken, array $reasons): void
    {
        DB::afterCommit(function () use ($toUserId, $moved, $taken, $reasons): void {
            $names = fn (array $listings) => array_values(array_filter(array_map(fn ($n) => $n ? trim((string) $n) : null, $listings)));

            try {
                $new = User::with('agent')->find($toUserId);

                if ($new && $new->email) {
                    $all = $names(array_merge(...array_values($taken)));
                    Mail::to($new->email)->send(new InquiriesAssignedMailer($new->agent?->first_name ?: $new->name, count($moved), array_slice($all, 0, 10)));
                }
            } catch (Throwable $e) {
                Log::warning('Telling the new agent about a batch of reassignments failed', ['error' => $e->getMessage()]);
            }

            foreach ($taken as $fromId => $listings) {
                try {
                    $old = User::with('agent')->find($fromId);

                    if ($old && $old->email) {
                        $list = $names($listings);
                        Mail::to($old->email)->send(new InquiryReassignedMailer($old->agent?->first_name ?: $old->name, $list[0] ?? null, $reasons[$fromId] ?? [], array_slice($list, 0, 10), count($listings)));
                    }
                } catch (Throwable $e) {
                    Log::warning('Reassignment notice to an original agent failed', ['agent_user_id' => $fromId, 'error' => $e->getMessage()]);
                }
            }
        });
    }

    /** The event a hand-over is logged under in System Logs (category "inquiries", source "secretary_reassign"). */
    public const AUDIT_EVENT = 'reassigned';

    /**
     * One System Logs row for one hand-over: who did it (and from where), from which agent to which, why, on which
     * listing, and the bulk action it belongs to. Names are kept as they were then, so the row still reads right after
     * someone is renamed or removed.
     *
     * @param  list<string>  $reasons
     */
    private function audit(User $actor, int $conversationId, object $row, object $target, array $reasons, ?string $batch): void
    {
        try {
            $request = request();
            $why = $reasons === [] ? 'stale' : implode(', ', array_map(fn ($r) => str_replace('_', ' ', $r), $reasons));
            // Each agent as the screen named them (their profile name; the account's name when there is none).
            $from = self::personName($row->agent_first_name ?? null, $row->agent_last_name ?? null, $row->agent_name ?? null) ?? 'the agent';
            $to = self::personName($target->first_name ?? null, $target->last_name ?? null, $target->name ?? null) ?? 'the agent';

            Audit::create([
                'user_id' => $actor->id,
                'user_type' => User::class,
                'user_role' => $actor->role?->name,
                'user_name' => $actor->name,
                'event' => self::AUDIT_EVENT,
                'category' => 'inquiries',
                // A team secretary's hand-overs read as their own kind in System Logs.
                'source' => $actor->isTeamSecretary() ? 'team_secretary_reassign' : 'secretary_reassign',
                'auditable_type' => Conversation::class,
                'auditable_id' => $conversationId,
                'subject_label' => $row->listing_name,
                'description' => sprintf(
                    '%s passed the inquiry%s from %s to %s (%s)%s',
                    $actor->name,
                    $row->listing_name ? " on {$row->listing_name}" : '',
                    $from,
                    $to,
                    $why,
                    // The short code is what an admin types in System Logs' search to see the whole action.
                    $batch === null ? '' : ' · bulk action '.self::batchCode($batch),
                ),
                'old_values' => ['agent' => $from, 'agent_user_id' => (int) $row->agent_user_id],
                'new_values' => array_filter([
                    'agent' => $to,
                    'agent_user_id' => (int) $target->id,
                    'reasons' => $why,
                    'listing' => $row->listing_name,
                    'chat_id' => isset($row->chat_id) ? (int) $row->chat_id : null,
                    'batch' => $batch,
                ], fn ($value) => $value !== null && $value !== ''),
                'url' => $request?->fullUrl(),
                'ip_address' => $request?->ip(),
                'user_agent' => $request === null ? null : substr((string) $request->userAgent(), 0, 1000),
            ]);
        } catch (Throwable $e) {
            // The hand-over is saved; a failed log line must not undo it (it is also in inquiry_reassignments).
            Log::warning('Inquiry reassignment audit write failed', ['conversation_id' => $conversationId, 'error' => $e->getMessage()]);
        }
    }

    private static function personName(mixed $first, mixed $last, mixed $account): ?string
    {
        $profile = trim(trim((string) $first).' '.trim((string) $last));

        return $profile !== '' ? $profile : (trim((string) $account) !== '' ? trim((string) $account) : null);
    }

    /** The first six characters of a bulk action's id: short enough to read and to search for. */
    public static function batchCode(string $batch): string
    {
        return substr(str_replace('-', '', $batch), 0, 6);
    }

    /**
     * @param  list<string>  $reasons
     */
    private function notify(User $actor, int $conversationId, int $fromUserId, int $toUserId, array $reasons, ?string $listingName): void
    {
        $effect = function () use ($actor, $conversationId, $fromUserId, $toUserId, $reasons, $listingName): void {
            $conversation = Conversation::with(['chat.user', 'chat.listing'])->find($conversationId);
            $newAgent = User::find($toUserId);

            // Each message is its own try: the notice to the original agent goes out even when the new agent's cannot be built.
            if ($conversation && $newAgent) {
                try {
                    $this->tell($newAgent, $conversation, $actor);
                } catch (Throwable $e) {
                    Log::warning('Telling the new agent about a reassignment failed', ['conversation_id' => $conversationId, 'error' => $e->getMessage()]);
                }
            }

            $old = User::with('agent')->find($fromUserId);

            if ($old && $old->email) {
                try {
                    Mail::to($old->email)->send(new InquiryReassignedMailer($old->agent?->first_name ?: $old->name, $listingName, $reasons));
                } catch (Throwable $e) {
                    Log::warning('Reassignment notice to the original agent failed', ['conversation_id' => $conversationId, 'error' => $e->getMessage()]);
                }
            }
        };

        DB::afterCommit(function () use ($effect, $conversationId): void {
            try {
                $effect();
            } catch (Throwable $e) {
                Log::warning('Reassignment side effect failed', ['conversation_id' => $conversationId, 'error' => $e->getMessage()]);
            }
        });
    }

    /** The new agent gets what an approved inquiry gives them: the email, and the push when they prefer it. */
    private function tell(User $agent, Conversation $conversation, User $actor): void
    {
        $sender = $conversation->chat?->user;
        $sender?->loadMissing('agent');
        $type = $conversation->chat?->listing;

        if ($type) {
            $type->load(['agent', 'category', 'property.barangay.city.province', 'property.propertyAttribute.subtype.type']);
        }

        $first = DB::table('messages')->where('conversation_id', $conversation->id)->where('user_id', $conversation->chat?->user_id)
            ->where('automated', false)->orderBy('id')->first(['id', 'body']);

        $slug = ($type ? Str::slug($type->name) : 'chat').'-'.$conversation->chat_id;

        if ($sender) {
            try {
                MessageNotificationMailer::dispatchForAcceptance(
                    sender: $sender,
                    agent: $agent,
                    message: (string) ($first->body ?? ''),
                    slug: $slug,
                    listing: MessageNotificationMailer::buildListingPayload($type),
                    agentUserId: $agent->id,
                );
            } catch (Throwable $e) {
                Log::warning('New-agent email after a reassignment failed', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
            }
        }

        // And a text to the new agent's phone (off unless INQUIRY_SMS_SEND_MODE says otherwise; it never throws).
        app(InquirySmsNotifier::class)->notifySoon($agent->id, $type?->id, (int) $conversation->chat_id, $conversation->id);

        try {
            SendInquiryReviewNotification::dispatchSync($conversation->id, (int) ($first->id ?? 0), $actor->id, $agent->id, true);
        } catch (Throwable $e) {
            Log::warning('New-agent push after a reassignment failed', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
        }
    }
}
