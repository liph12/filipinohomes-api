<?php

namespace App\Services\Inquiry;

use App\Exceptions\InquiryReassignmentException;
use App\Jobs\SendInquiryReviewNotification;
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
 *   - one inquiry_reassignments row and one audit row say who moved it, from whom, to whom, and why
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
        $regions = $this->stale->regionsFor($actor);

        $moved = DB::transaction(function () use ($actor, $regions, $conversationId, $fromAgentUserId, $toAgentUserId): array {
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
                ->first(['u.id', 'u.name', 'a.region']);

            if ($target === null) {
                throw new InquiryReassignmentException('That agent cannot take this inquiry: they must be active, seen in the last '.$this->stale->thresholds()['inactive_days'].' days and in your regions.', 422);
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

            $this->audit($actor, $conversationId, $row, $target, $reasons);

            return ['reasons' => $reasons, 'listing' => $row->listing_name, 'chat_id' => (int) $row->chat_id];
        });

        // Everything below leaves the database (email, push): it waits for the commit, and never undoes the hand-over.
        $this->notify($actor, $conversationId, $fromAgentUserId, $toAgentUserId, $moved['reasons'], $moved['listing']);
    }

    /**
     * @param  list<string>  $reasons
     */
    private function audit(User $actor, int $conversationId, object $row, object $target, array $reasons): void
    {
        try {
            Audit::create([
                'user_id' => $actor->id,
                'user_type' => User::class,
                'user_role' => $actor->role?->name,
                'user_name' => $actor->name,
                'event' => 'updated',
                'category' => 'inquiries',
                'source' => 'secretary_reassign',
                'auditable_type' => Conversation::class,
                'auditable_id' => $conversationId,
                'subject_label' => $row->listing_name,
                'description' => sprintf(
                    '%s passed the inquiry%s from %s to %s (%s)',
                    $actor->name,
                    $row->listing_name ? " on {$row->listing_name}" : '',
                    $row->agent_name ?? 'the agent',
                    $target->name,
                    $reasons === [] ? 'stale' : implode(', ', array_map(fn ($r) => str_replace('_', ' ', $r), $reasons)),
                ),
                'old_values' => ['agent_user_id' => (int) $row->agent_user_id],
                'new_values' => ['agent_user_id' => (int) $target->id],
            ]);
        } catch (Throwable $e) {
            // The hand-over is saved; a failed log line must not undo it (it is also in inquiry_reassignments).
            Log::warning('Inquiry reassignment audit write failed', ['conversation_id' => $conversationId, 'error' => $e->getMessage()]);
        }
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

        try {
            SendInquiryReviewNotification::dispatchSync($conversation->id, (int) ($first->id ?? 0), $actor->id, $agent->id, true);
        } catch (Throwable $e) {
            Log::warning('New-agent push after a reassignment failed', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
        }
    }
}
