<?php

namespace App\Services\Inquiry;

use App\Models\Listing;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Filipinohomes as the agent the buyer sees. On an inquiry a Designated Agent took over from an inactive agent
 * (DesignatedAgent: an inquiry_reassignments row with its reason and no person behind it), on one still waiting
 * for approval that the rule will take over then, and on one that stays with a deactivated agent, the buyer who sent
 * it sees
 * "Filipinohomes" wherever the agent would be named: the chat's agent, the listing's owner, the sender of the agent's
 * messages, the assistant's replies, and the email and push about a reply. Everyone else (the agent, admins, team
 * leaders) sees the real people. The listing page says Filipinohomes too (DesignatedAgent::forwardsListing), so the
 * buyer meets one name from the page to the chat.
 *
 * Done here, on what the API sends (ChatResource, ConversationResource, MessageResource), so the website and the app
 * both get it. The account's id stays (the chat screens match messages and read receipts by it); the name, picture and
 * contact details are Filipinohomes', and `is_filipinohomes` tells the screens to leave out the agent's profile and
 * reviews. One instance per request (scoped in AppServiceProvider): what it reads about a conversation is kept.
 */
class FilipinohomesContact
{
    public const NAME = 'Filipinohomes';

    public const PHONE = '(+63) 977-815-0888';

    public const EMAIL = 'info@filipinohomes.com';

    /** @var array<int, array{client_id: int, agent_ids: list<int>}|null> conversation id => what was read (null: not a Designated Agent inquiry) */
    private array $read = [];

    /** @var array<int, object|null> conversation id => its row with the chat's buyer and listing */
    private array $rows = [];

    /** Whether this conversation is a Designated Agent inquiry and the viewer is the buyer who sent it. */
    public function hidesAgentFrom(int $conversationId, ?int $viewerId): bool
    {
        // The buyer's own chats only: for everyone else (an admin's list of inquiries to review) this is one small read.
        $row = $viewerId ? $this->row($conversationId) : null;
        if ($row === null || (int) $row->user_id !== (int) $viewerId) {
            return false;
        }

        return $this->conversation($conversationId) !== null;
    }

    /** Whether this conversation is a Designated Agent inquiry (whoever looks). */
    public function designated(int $conversationId): bool
    {
        return $this->conversation($conversationId) !== null;
    }

    /** Whether, on a Designated Agent inquiry, this account is on the agent's side: its agent now, or one it passed through. */
    public function agentSide(int $conversationId, ?int $userId): bool
    {
        $c = $this->conversation($conversationId);

        return $c !== null && $userId && in_array((int) $userId, $c['agent_ids'], true);
    }

    /** The agent as the buyer gets them: the same id, Filipinohomes' name, picture and contact details. */
    public function persona(User $user): array
    {
        $data = [
            'id' => $user->id,
            'name' => self::NAME,
            'full_name' => self::NAME,
            'email' => self::EMAIL,
            'mobile_no' => self::PHONE,
            'whats_app_no' => null,
            'avatar' => self::avatar(),
            'role' => 'agent',
            'is_filipinohomes' => true,
        ];
        if ($user->pivot) {
            $data['last_read_at'] = $user->pivot->last_read_at;
        }

        return $data;
    }

    /** The same, as an unsaved account for the email to the buyer (its sender block). */
    public function personaUser(User $user): User
    {
        $persona = (new User)->forceFill([
            'name' => self::NAME,
            'email' => self::EMAIL,
            'mobile_no' => self::PHONE,
            'avatar' => self::avatar(),
        ]);
        $persona->id = $user->id;
        $persona->setRelation('agent', null);

        return $persona;
    }

    /** The email's listing card without the listing agent's own name, numbers and picture. */
    public static function withoutOwner(?array $listing): ?array
    {
        return $listing === null ? null : [
            ...$listing,
            'owner_name' => null,
            'owner_mobile' => null,
            'owner_whatsapp' => null,
            'owner_email' => null,
            'owner_avatar' => null,
        ];
    }

    public static function avatar(): string
    {
        return rtrim((string) config('services.frontend.url'), '/').'/favicon/web-app-manifest-192x192.png';
    }

    /**
     * For an inquiry not approved yet: the listing agent's account when the Designated Agent rule will take it at
     * approval (the same rule, DesignatedAgent::forwardsListing, and the same senders it leaves alone), else null.
     */
    private function ownerWhoseInquiriesAreForwarded(object $row): ?int
    {
        if ($row->type !== 'listing') {
            return null;
        }
        // Agent to agent is never forwarded.
        if (User::with('role')->find($row->user_id)?->role?->name === 'agent') {
            return null;
        }
        $listing = Listing::with('agent')->find($row->type_id);
        $owner = (int) ($listing?->agent?->user_id ?? 0);
        if (! $listing || $owner === 0 || $owner !== (int) $row->agent_user_id) {
            return null;
        }
        $designated = app(DesignatedAgent::class);

        // Not the Designated Agent's own inquiry: that one stays with the listing's agent.
        return $designated->forwardsListing($listing) && ! $designated->isDesignated((int) $row->user_id) ? $owner : null;
    }

    /** Whether this account's agent profile is deactivated (away too long: locked out, their listings still up). */
    private function deactivated(mixed $userId): bool
    {
        return $userId !== null
            && DB::table('agents')->where('user_id', (int) $userId)->whereNull('deleted_at')->value('status') === 'deactivated';
    }

    /** The conversation with its chat's buyer and listing, read once. */
    private function row(int $id): ?object
    {
        if (! array_key_exists($id, $this->rows)) {
            try {
                $this->rows[$id] = DB::table('conversations as c')->join('chats as ch', 'ch.id', '=', 'c.chat_id')
                    ->where('c.id', $id)->first(['ch.user_id', 'ch.type', 'ch.type_id', 'c.agent_user_id', 'c.status']);
            } catch (Throwable) {
                $this->rows[$id] = null;
            }
        }

        return $this->rows[$id];
    }

    /** @return array{client_id: int, agent_ids: list<int>}|null */
    private function conversation(int $id): ?array
    {
        if (array_key_exists($id, $this->read)) {
            return $this->read[$id];
        }

        try {
            $row = $this->row($id);
            if (! $row) {
                return $this->read[$id] = null;
            }
            $moves = DB::table('inquiry_reassignments')->where('conversation_id', $id)
                ->get(['from_agent_user_id', 'to_agent_user_id', 'reason', 'reassigned_by']);
            $agents = $moves->flatMap(fn ($m) => [$m->from_agent_user_id, $m->to_agent_user_id])->push($row->agent_user_id);

            if (! $moves->contains(fn ($m) => $m->reason === DesignatedAgent::REASON && $m->reassigned_by === null)) {
                // Not forwarded (yet). Still waiting for approval, on a listing whose inquiries go to a Designated Agent:
                // the buyer already sees Filipinohomes, as on the listing page they sent it from. And an inquiry that
                // stays with a deactivated agent (nobody is designated for its city): their listings are up under
                // Filipinohomes' name (DesignatedAgent::contactIsFilipinohomes), so the chat says the same.
                $owner = $row->status === 'pending' ? $this->ownerWhoseInquiriesAreForwarded($row) : null;
                if ($owner === null && ! $this->deactivated($row->agent_user_id)) {
                    return $this->read[$id] = null;
                }
                $agents->push($owner);
            }

            return $this->read[$id] = [
                'client_id' => (int) $row->user_id,
                // Never the buyer themself, whatever the rows say.
                'agent_ids' => $agents->filter()->map(fn ($v) => (int) $v)->unique()->reject(fn ($v) => $v === (int) $row->user_id)->values()->all(),
            ];
        } catch (Throwable) {
            // A database without the table (its migration not run): nothing is a Designated Agent inquiry there.
            return $this->read[$id] = null;
        }
    }
}
