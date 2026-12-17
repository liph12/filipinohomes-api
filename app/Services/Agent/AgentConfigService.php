<?php

namespace App\Services\Agent;

use App\Mail\LoginOtpMailer;
use App\Models\Agent;
use App\Models\User;
use App\Services\LeuterioreRealty\LrApiService;
use App\Services\McpOAuth\McpConnections;
use App\Support\LrEmailAvailability;
use App\Support\OfficeRegionMap;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What an admin may change on one agent from the Configure panel, one method per change. Each one re-checks its rules under
 * a lock, writes through the query builder (so the one System Logs row from AgentAdminAudit is the record), and tells the
 * panel what the change did. A refusal is a ValidationException (422) naming the field.
 */
class AgentConfigService
{
    /** Conversations an agent still holds: waiting for approval, or accepted and open. */
    public const OPEN_STATUSES = ['pending', 'accepted'];

    public function __construct(private readonly LrApiService $lr) {}

    /** @return array<string, mixed> */
    public function overview(Agent $agent): array
    {
        $agent->loadMissing('user.role');
        $user = $agent->user;
        $userId = (int) $agent->user_id;

        $team = Schema::hasTable('team_agents')
            ? DB::table('team_agents as ta')->leftJoin('teams as t', 't.id', '=', 'ta.team_id')
                ->where('ta.agent_id', $agent->id)->first(['ta.id as team_agent_id', 'ta.team_id', 't.name as team_name', 'ta.is_leader'])
            : null;

        return [
            'agent_id' => (int) $agent->id,
            'user_id' => $userId,
            'name' => AgentAdminAudit::nameOf($agent),
            'profile' => collect(array_keys(AgentProfileRules::rules(false)))
                ->reject(fn ($k) => str_contains($k, '.'))
                ->mapWithKeys(fn ($k) => [$k => $agent->{$k}])->all(),
            'sign_in_email' => $user?->email,
            'lr_email' => $agent->lr_email,
            'google_linked' => $user?->google_id !== null && $user?->google_id !== '',
            'role' => $user?->role?->name,
            'role_locked' => (bool) ($user?->role_locked ?? false),
            'status' => $agent->status,
            'deleted' => $agent->trashed(),
            'region' => $agent->region,
            'regions' => collect(OfficeRegionMap::REGIONS)->map(fn ($r) => ['value' => $r, 'label' => OfficeRegionMap::label($r)])->all(),
            'team' => $team === null ? null : ['id' => $team->team_id === null ? null : (int) $team->team_id, 'name' => $team->team_name, 'is_leader' => (bool) ($team->is_leader ?? false)],
            'last_online_at' => $user?->last_online_at,
            'counts' => [
                'listings' => (int) DB::table('listings')->where('agent_id', $agent->id)->whereNull('deleted_at')->count(),
                'open_inquiries' => $this->openInquiryCount($userId),
                'conversations' => (int) DB::table('conversations')->where('agent_user_id', $userId)->count(),
                'ai_connections' => Schema::hasTable('mcp_connections')
                    ? (int) DB::table('mcp_connections')->where('user_id', $userId)->whereNull('revoked_at')->count()
                    : 0,
            ],
        ];
    }

    public function openInquiryCount(int $userId): int
    {
        return (int) DB::table('conversations')->where('agent_user_id', $userId)->whereIn('status', self::OPEN_STATUSES)->whereNull('deleted_at')->count();
    }

    /**
     * @param  array<string, mixed>  $data  validated by AgentProfileRules::rules(false)
     * @return array{changed: array<string, array{from: mixed, to: mixed}>}
     */
    public function updateProfile(User $actor, Agent $agent, array $data): array
    {
        $changed = [];

        DB::transaction(function () use ($actor, $agent, $data, &$changed): void {
            $locked = Agent::withTrashed()->whereKey($agent->id)->lockForUpdate()->firstOrFail();

            foreach ($data as $key => $value) {
                $before = $locked->{$key};

                if ($this->same($before, $value)) {
                    continue;
                }

                $changed[$key] = ['from' => $before, 'to' => $value];
                $locked->{$key} = $value;
            }

            if ($changed === []) {
                return;
            }

            $locked->profile_updated_at = now();
            $locked->saveQuietly();

            if (array_key_exists('avatar', $changed) && $locked->user) {
                $avatar = is_array($locked->avatar) ? ($locked->avatar[0] ?? null) : $locked->avatar;
                DB::table('users')->where('id', $locked->user_id)->update(['avatar' => $avatar]);
            }

            if (array_key_exists('first_name', $changed) || array_key_exists('last_name', $changed)) {
                $name = trim($locked->first_name.' '.$locked->last_name);
                DB::table('users')->where('id', $locked->user_id)->update(['name' => $name]);
            }

            AgentAdminAudit::record(
                $actor, 'agent_profile_edited', $locked, 'edited the profile ('.implode(', ', array_map(fn ($k) => str_replace('_', ' ', $k), array_keys($changed))).')',
                array_map(fn ($c) => $this->shown($c['from']), $changed), array_map(fn ($c) => $this->shown($c['to']), $changed),
            );
        });

        if ($changed !== []) {
            app(AgentCachePurger::class)->purgeAgent((int) $agent->id, true);
        }

        return ['changed' => $changed];
    }

    /**
     * Change the sign-in email. The old Google link goes (Google signs in again by the new address), and the agent can
     * be signed out of every device so nothing stays open under the old address.
     */
    public function changeEmail(User $actor, Agent $agent, string $email, bool $signOut): string
    {
        $email = strtolower(trim($email));

        return DB::transaction(function () use ($actor, $agent, $email, $signOut): string {
            $user = User::query()->whereKey($agent->user_id)->lockForUpdate()->firstOrFail();
            $old = (string) $user->email;

            if (strtolower($old) === $email) {
                throw ValidationException::withMessages(['email' => 'That is already the sign-in email.']);
            }

            if (User::query()->where('email', $email)->where('id', '!=', $user->id)->exists()) {
                throw $this->heldBy($email, $agent, 'This address is already used by another account');
            }

            if (Agent::query()->where('lr_email', $email)->where('id', '!=', $agent->id)->exists()) {
                throw $this->heldBy($email, $agent, 'This address is the Leuterio Realty email of another agent');
            }

            DB::table('users')->where('id', $user->id)->update(['email' => $email, 'google_id' => null, 'updated_at' => now()]);

            if ($signOut) {
                $this->endSessions($user);
            }

            AgentAdminAudit::record($actor, 'email_changed', $agent, 'changed the sign-in email', ['email' => $old], ['email' => $email, 'signed_out' => $signOut]);

            return $old;
        });
    }

    /**
     * The refusal for an address another account holds. When that account is another current agent it is very likely the same
     * person with a second account, so the answer names it and carries its id (`merge_with`) for the panel's "Merge these
     * accounts" shortcut. The id is the agent's, which an admin can already see in the list.
     */
    private function heldBy(string $email, Agent $agent, string $what): ValidationException
    {
        $holder = Agent::query()->with('user')
            ->where(fn ($q) => $q->where('lr_email', $email)->orWhereHas('user', fn ($u) => $u->where('email', $email)))
            ->where('id', '!=', $agent->id)->first();

        if ($holder === null || $holder->user?->role?->name !== 'agent') {
            return ValidationException::withMessages(['email' => $what.'.']);
        }

        return ValidationException::withMessages([
            'email' => sprintf('%s: %s. If this is the same person, merge the two accounts instead.', $what, AgentAdminAudit::nameOf($holder)),
            'merge_with' => (string) $holder->id,
        ]);
    }

    /**
     * Link ($email set), or unlink ($email null) the Leuterio Realty email. Linking asks LR about that exact address first
     * (it is a sign-in identifier, never linked on a guess); `confirm` false only reports what LR knows.
     *
     * @return array<string, mixed>
     */
    public function setLrEmail(User $actor, Agent $agent, ?string $email, bool $confirm): array
    {
        $old = $agent->lr_email;

        if ($email === null || trim($email) === '') {
            if ($old === null) {
                throw ValidationException::withMessages(['lr_email' => 'There is no Leuterio Realty email to unlink.']);
            }

            if ($confirm) {
                DB::table('agents')->where('id', $agent->id)->update($this->lrReset(null));
                AgentAdminAudit::record($actor, 'lr_email_changed', $agent, 'unlinked the Leuterio Realty email', ['lr_email' => $old], ['lr_email' => null]);
            }

            return ['linked' => false, 'lr_email' => $confirm ? null : $old];
        }

        $email = strtolower(trim($email));

        if (($problem = LrEmailAvailability::problem($email, $agent)) !== null) {
            throw ValidationException::withMessages(['lr_email' => $problem]);
        }

        $lookup = $this->lr->lookupAgentStatus($email);

        if ($lookup['result'] === LrApiService::LOOKUP_ERROR) {
            throw ValidationException::withMessages(['lr_email' => 'Leuterio Realty did not answer. Try again in a minute.']);
        }

        $found = $lookup['result'] === LrApiService::LOOKUP_FOUND;

        if (! $confirm) {
            return ['found' => $found, 'lr_name' => $found ? $lookup['name'] : null, 'team' => $found ? $lookup['team'] : null, 'status' => $found ? $lookup['status'] : null];
        }

        if (! $found) {
            throw ValidationException::withMessages(['lr_email' => 'Leuterio Realty does not know that address, so it was not linked.']);
        }

        try {
            DB::table('agents')->where('id', $agent->id)->update($this->lrReset($email));
        } catch (QueryException) {
            throw ValidationException::withMessages(['lr_email' => 'This address was just linked to someone else.']);
        }

        AgentAdminAudit::record($actor, 'lr_email_changed', $agent, 'linked a Leuterio Realty email', ['lr_email' => $old], ['lr_email' => $email]);

        return ['linked' => true, 'lr_email' => $email];
    }

    /**
     * What LR's last answer about an agent forgets when the address it was asked about changes: the next sync asks again.
     *
     * @return array<string, mixed>
     */
    public static function lrReset(?string $lrEmail): array
    {
        $reset = ['lr_email' => $lrEmail, 'lr_employment_lookup' => null, 'lr_employment_status' => null, 'lr_employment_checked_at' => null, 'updated_at' => now()];

        if (Schema::hasColumn('agents', 'lr_team_name')) {
            $reset += ['lr_team_id' => null, 'lr_team_name' => null, 'lr_is_leader' => null];
        }

        if (\App\Support\LrFireSchema::columnsReady()) {
            $reset += ['lr_fire_certificates' => null, 'lr_role_id' => null];
        }

        return $reset;
    }

    public function setRegion(User $actor, Agent $agent, ?string $region): void
    {
        if ($region !== null && ! OfficeRegionMap::isValid($region)) {
            throw ValidationException::withMessages(['region' => 'Pick one of the office regions.']);
        }

        $old = $agent->region;

        if ($old === $region) {
            return;
        }

        DB::table('agents')->where('id', $agent->id)->update(['region' => $region, 'updated_at' => now()]);
        AgentAdminAudit::record($actor, 'region_changed', $agent, 'changed the office region', ['region' => $old], ['region' => $region]);
    }

    /** @return array{listings: int, drafts: int, listing_inquiries: int} */
    public function listingsPreview(Agent $agent): array
    {
        $ids = DB::table('listings')->where('agent_id', $agent->id)->pluck('id');

        return [
            'listings' => $ids->count(),
            'drafts' => Schema::hasTable('listing_drafts') ? (int) DB::table('listing_drafts')->where('agent_id', $agent->id)->count() : 0,
            'listing_inquiries' => Schema::hasTable('listing_inquiries') ? (int) DB::table('listing_inquiries')->where('agent_id', $agent->id)->count() : 0,
        ];
    }

    /** Every listing (and its draft and legacy inquiry rows) to another active agent. Slugs and listing ids do not change. */
    public function transferListings(User $actor, Agent $from, Agent $to): array
    {
        $this->assertCanReceive($from, $to);
        $batch = AgentAdminAudit::newBatch();

        $moved = DB::transaction(function () use ($actor, $from, $to, $batch): array {
            $now = now();
            $moved = [
                'listings' => DB::table('listings')->where('agent_id', $from->id)->update(['agent_id' => $to->id, 'updated_at' => $now]),
                'drafts' => Schema::hasTable('listing_drafts') ? DB::table('listing_drafts')->where('agent_id', $from->id)->update(['agent_id' => $to->id]) : 0,
                'listing_inquiries' => Schema::hasTable('listing_inquiries') ? $this->moveListingInquiries($from, $to) : 0,
            ];

            if ($moved['listings'] > 0) {
                AgentAdminAudit::record(
                    $actor, 'listings_transferred', $from, sprintf('moved %d listing%s to %s', $moved['listings'], $moved['listings'] === 1 ? '' : 's', AgentAdminAudit::nameOf($to)),
                    ['agent_id' => (int) $from->id, 'agent' => AgentAdminAudit::nameOf($from)], ['agent_id' => (int) $to->id, 'agent' => AgentAdminAudit::nameOf($to), 'moved' => $moved], $batch,
                );
            }

            return $moved;
        });

        $purger = app(AgentCachePurger::class);
        $purger->purgeAgent((int) $from->id, true);
        $purger->purgeAgent((int) $to->id, true);

        return $moved + ['batch' => AgentAdminAudit::batchCode($batch)];
    }

    /** One inquiry per (listing, client): a row the receiving agent already has for that pair stays with them. */
    private function moveListingInquiries(Agent $from, Agent $to): int
    {
        $moved = 0;

        foreach (DB::table('listing_inquiries')->where('agent_id', $from->id)->get(['id', 'listing_id', 'client_id']) as $row) {
            $clash = DB::table('listing_inquiries')->where('listing_id', $row->listing_id)->where('client_id', $row->client_id)->where('agent_id', $to->id)->exists();

            if (! $clash) {
                $moved += DB::table('listing_inquiries')->where('id', $row->id)->update(['agent_id' => $to->id]);
            }
        }

        return $moved;
    }

    /** Hand every open inquiry to another active agent: the conversation, the thread membership, and a record per move. */
    public function transferInquiries(User $actor, Agent $from, Agent $to): array
    {
        $this->assertCanReceive($from, $to);
        $batch = AgentAdminAudit::newBatch();
        $fromUser = (int) $from->user_id;
        $toUser = (int) $to->user_id;

        $moved = DB::transaction(function () use ($actor, $from, $to, $batch, $fromUser, $toUser): int {
            $now = now();
            $ids = DB::table('conversations')->where('agent_user_id', $fromUser)->whereIn('status', self::OPEN_STATUSES)->whereNull('deleted_at')->lockForUpdate()->pluck('id', 'chat_id');

            foreach ($ids as $chatId => $conversationId) {
                DB::table('conversations')->where('id', $conversationId)->update(['agent_user_id' => $toUser, 'reassigned_at' => $now, 'updated_at' => $now]);

                $chatConversations = DB::table('conversations')->where('chat_id', $chatId)->pluck('id')->all();
                DB::table('conversation_users')->whereIn('conversation_id', $chatConversations)->where('user_id', $fromUser)->delete();
                DB::table('conversation_users')->updateOrInsert(
                    ['conversation_id' => $conversationId, 'user_id' => $toUser],
                    ['last_read_at' => null, 'last_notified_at' => $now, 'removed_at' => null, 'archived_at' => null, 'purged_at' => null, 'updated_at' => $now, 'created_at' => $now],
                );

                if (Schema::hasTable('inquiry_reassignments')) {
                    DB::table('inquiry_reassignments')->insert([
                        'conversation_id' => $conversationId, 'from_agent_user_id' => $fromUser, 'to_agent_user_id' => $toUser,
                        'reassigned_by' => $actor->id, 'reason' => 'admin_transfer', 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            if ($ids->isNotEmpty()) {
                AgentAdminAudit::record(
                    $actor, 'inquiries_transferred', $from, sprintf('moved %d open inquir%s to %s', $ids->count(), $ids->count() === 1 ? 'y' : 'ies', AgentAdminAudit::nameOf($to)),
                    ['agent_user_id' => $fromUser, 'agent' => AgentAdminAudit::nameOf($from)], ['agent_user_id' => $toUser, 'agent' => AgentAdminAudit::nameOf($to), 'moved' => $ids->count()], $batch,
                );
            }

            return $ids->count();
        });

        return ['moved' => $moved, 'batch' => AgentAdminAudit::batchCode($batch)];
    }

    private function assertCanReceive(Agent $from, Agent $to): void
    {
        if ($from->id === $to->id) {
            throw ValidationException::withMessages(['to_agent_id' => 'Pick a different agent.']);
        }

        if ($to->trashed() || $to->status !== 'active' || ! $to->user) {
            throw ValidationException::withMessages(['to_agent_id' => 'The agent receiving them must be active.']);
        }
    }

    /** Every device, push token and Claude connection of the person ends: they sign in again. */
    public function endSessions(User $user): void
    {
        $user->deviceTokens()->delete();
        $user->tokens()->delete();
        McpConnections::endAll($user, McpConnections::ADMIN);

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
    }

    public function signOutEverywhere(User $actor, Agent $agent): void
    {
        $this->endSessions(User::query()->findOrFail($agent->user_id));
        AgentAdminAudit::record($actor, 'signed_out_everywhere', $agent, 'signed the agent out of every device');
    }

    /** Email the agent a one-time sign-in code at their sign-in email. The code is never shown to the admin. */
    public function sendSignInCode(User $actor, Agent $agent): void
    {
        $user = User::query()->findOrFail($agent->user_id);
        $code = Str::upper(Str::random(6));
        DB::table('users')->where('id', $user->id)->update(['verification' => $code]);

        try {
            Mail::to($user->email)->send(new LoginOtpMailer($user->email, $code, $user->name));
        } catch (Throwable $e) {
            Log::warning('Admin-sent sign-in code failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            throw ValidationException::withMessages(['email' => 'The email could not be sent. Try again in a minute.']);
        }

        AgentAdminAudit::record($actor, 'sign_in_code_sent', $agent, 'emailed a sign-in code', [], ['to' => $user->email]);
    }

    private function same(mixed $a, mixed $b): bool
    {
        $norm = fn ($v) => is_array($v) ? json_encode($v) : ($v === '' ? null : (is_numeric($v) && ! is_string($v) ? (string) $v : $v));

        return $norm($a) === $norm($b) || ($a instanceof \DateTimeInterface && $b !== null && $a->format('Y-m-d') === substr((string) $b, 0, 10));
    }

    private function shown(mixed $v): mixed
    {
        return $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v;
    }
}
