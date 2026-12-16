<?php

namespace App\Services\Agent;

use App\Models\Agent;
use App\Models\User;
use App\Services\LeuterioreRealty\LrTeamReconciler;
use App\Services\McpOAuth\McpConnections;
use App\Support\LrTeamSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Two accounts of one person become one: everything on the second account ($from) moves to the first ($keep), the first takes
 * over the second's sign-in and Leuterio Realty email, and the second is retired (its real email is freed).
 *
 * The same walk runs twice: once as a preview that only counts (so the panel can say what will move before anyone holds the
 * button), once for real inside one transaction. Every table that holds an agent id or a user id is named here, in one place; a
 * table or column that is not in the database is skipped. Rows that would break a unique index (the person already has that
 * row) are left where they are and counted as "kept on the old account". History (audit rows, authorship columns, API call
 * logs) stays with the old account on purpose.
 */
class AgentMerger
{
    /** Rows that simply change owner: table => column holding agents.id. */
    private const AGENT_KEYED = [
        'listings' => 'agent_id', 'listing_drafts' => 'agent_id', 'buyer_forms' => 'agent_id', 'feature_tokens' => 'agent_id',
        'client_briefs' => 'agent_id', 'company_events' => 'agent_id', 'promotion_wishes' => 'agent_id', 'reactivation_requests' => 'agent_id',
    ];

    /** Rows that simply change owner: table => columns holding users.id. */
    private const USER_KEYED = [
        'conversations' => ['agent_user_id'], 'messages' => ['user_id'], 'listing_conversations' => ['sender_id'],
        'inquiry_reassignments' => ['from_agent_user_id', 'to_agent_user_id'], 'inquiry_sms' => ['agent_user_id'],
        'agent_review_responses' => ['agent_user_id'], 'device_tokens' => ['user_id'], 'app_notifications' => ['user_id'], 'login_logs' => ['user_id'],
    ];

    /** Rows with a unique key: table => [column holding users.id, the other columns that make a row unique, those of them that hold users.id]. */
    private const USER_UNIQUE = [
        'conversation_users' => ['user_id', ['conversation_id'], []],
        'agent_reviews' => ['agent_user_id', ['client_user_id'], ['client_user_id']],
        'blocked_users' => ['agent_user_id', ['blocked_user_id'], ['blocked_user_id']],
        'favorites' => ['user_id', ['listing_id'], []],
    ];

    /** Profile fields the kept account takes from the old one when it has none. */
    private const BLANK_FIELDS = ['middle_name', 'suffix', 'mobile_no', 'whats_app_no', 'address', 'bio', 'avatar', 'geo_location', 'birthdate', 'gender'];

    private bool $dry = true;

    /** @var array<string, array{moved: int, kept: int}> */
    private array $counts = [];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @return array<string, mixed>
     */
    public function preview(Agent $keep, Agent $from): array
    {
        $this->guard($keep, $from);

        return $this->walk($keep, $from, 'from', true, true);
    }

    /**
     * @param  'from'|'keep'  $signIn  whose sign-in email the person uses afterwards
     * @return array<string, mixed>
     */
    public function merge(User $actor, Agent $keep, Agent $from, string $signIn, bool $fillBlanks): array
    {
        $this->guard($keep, $from);
        $batch = AgentAdminAudit::newBatch();

        $result = DB::transaction(function () use ($actor, $keep, $from, $signIn, $fillBlanks, $batch): array {
            // Both rows locked in id order, so two merges touching the same people cannot wait on each other.
            foreach (collect([$keep->id, $from->id])->sort() as $id) {
                Agent::withTrashed()->whereKey($id)->lockForUpdate()->first();
            }

            $this->guard($keep->refresh(), $from->refresh());

            $result = $this->walk($keep, $from, $signIn, $fillBlanks, false);

            $names = ['keep' => AgentAdminAudit::nameOf($keep), 'from' => AgentAdminAudit::nameOf($from)];
            $old = ['kept' => ['agent_id' => (int) $keep->id, 'email' => $result['before']['keep_email'], 'lr_email' => $result['before']['keep_lr_email']],
                'retired' => ['agent_id' => (int) $from->id, 'email' => $result['before']['from_email'], 'lr_email' => $result['before']['from_lr_email']]];
            $new = ['email' => $result['after']['email'], 'lr_email' => $result['after']['lr_email'], 'moved' => array_map(fn ($c) => $c['moved'], $this->counts), 'kept_on_old_account' => array_filter(array_map(fn ($c) => $c['kept'], $this->counts))];

            AgentAdminAudit::record($actor, 'accounts_merged', $keep, "merged the account of {$names['from']} into this one", $old, $new, $batch);
            AgentAdminAudit::record($actor, 'accounts_merged', $from, "retired this account, merged into {$names['keep']}", $old, ['merged_into_agent_id' => (int) $keep->id], $batch);

            return $result;
        });

        $purger = app(AgentCachePurger::class);
        $purger->purgeAgent((int) $keep->id, true);
        $purger->purgeAgent((int) $from->id, true);

        return $result + ['batch' => AgentAdminAudit::batchCode($batch)];
    }

    private function guard(Agent $keep, Agent $from): void
    {
        $keep->loadMissing('user.role');
        $from->loadMissing('user.role');

        if ($keep->id === $from->id) {
            throw ValidationException::withMessages(['from_agent_id' => 'Pick a different account.']);
        }

        foreach ([$keep, $from] as $agent) {
            if (! $agent->user || $agent->trashed()) {
                throw ValidationException::withMessages(['from_agent_id' => 'Both accounts must be current agents (not removed).']);
            }

            if ($agent->user->role?->name !== 'agent') {
                throw ValidationException::withMessages(['from_agent_id' => 'Only agent accounts can be merged. Admins and secretaries cannot.']);
            }
        }
    }

    /** @return array<string, mixed> */
    private function walk(Agent $keep, Agent $from, string $signIn, bool $fillBlanks, bool $dry): array
    {
        $this->dry = $dry;
        $this->counts = [];
        $this->warnings = [];
        $keepUser = (int) $keep->user_id;
        $fromUser = (int) $from->user_id;
        $fromAgent = (int) $from->id;
        $keepAgent = (int) $keep->id;

        $before = [
            'keep_email' => $keep->user->email, 'keep_lr_email' => $keep->lr_email,
            'from_email' => $from->user->email, 'from_lr_email' => $from->lr_email,
        ];

        // Free the old account's addresses first: both are unique, and the kept account may be taking them.
        if (! $dry) {
            DB::table('users')->where('id', $fromUser)->update(['email' => 'merged-'.$fromUser.'@invalid.filipinohomes.com', 'google_id' => null, 'updated_at' => now()]);
            DB::table('agents')->where('id', $fromAgent)->update(['lr_email' => null]);
        }

        // ── rows keyed by the agent ──
        foreach (self::AGENT_KEYED as $table => $column) {
            $this->simple($table, $column, $fromAgent, $keepAgent);
        }
        $this->listingInquiries($fromAgent, $keepAgent);
        $this->onePerAgent('brief_links', $fromAgent, $keepAgent);
        $this->onePerAgent('page_builder', $fromAgent, $keepAgent);
        $this->team($fromAgent, $keepAgent);
        $this->viewCounts('agent_view_days', ['date', 'surface'], $fromAgent, $keepAgent);
        $this->viewCounts('agent_view_sources', ['date', 'surface', 'channel'], $fromAgent, $keepAgent);

        // ── rows keyed by the user ──
        foreach (self::USER_KEYED as $table => $columns) {
            foreach ($columns as $column) {
                $this->simple($table, $column, $fromUser, $keepUser);
            }
        }
        foreach (self::USER_UNIQUE as $table => [$column, $others, $people]) {
            $this->unique($table, $column, $others, $fromUser, $keepUser, $people);
        }
        $this->chats($fromUser, $keepUser);
        $this->aiAccess($from, $dry);

        // ── sign-in ──
        $useFrom = $signIn === 'from';
        $email = $useFrom ? $before['from_email'] : $before['keep_email'];
        $lrEmail = $before['from_lr_email'] ?? $before['keep_lr_email'];
        $lrChanged = $lrEmail !== $before['keep_lr_email'];

        if ($before['from_lr_email'] !== null && ! $useFrom && $before['keep_lr_email'] === null) {
            $this->warnings[] = 'The Leuterio Realty email moves to the kept account, but the sign-in email stays '.$before['keep_email'].', so a one-time code sent to the Leuterio Realty email will not find it.';
        }

        if ($from->user->google_id && ! $keep->user->google_id) {
            $this->counts['google_link'] = ['moved' => 1, 'kept' => 0];
        }

        if (! $dry) {
            $userUpdate = ['updated_at' => now()];
            // Whichever account was seen last: the merged account is not "never online" because the other one was the one in use.
            $seen = collect([$keep->user->last_online_at, $from->user->last_online_at])->filter()->max();
            if ($seen !== null) {
                $userUpdate['last_online_at'] = $seen;
            }
            if ($useFrom) {
                $userUpdate['email'] = $email;
            }
            if ($from->user->google_id && ! $keep->user->google_id) {
                $userUpdate['google_id'] = $from->user->google_id;
            }
            DB::table('users')->where('id', $keepUser)->update($userUpdate);

            $agentUpdate = $lrChanged ? AgentConfigService::lrReset($lrEmail) : [];
            if ($agentUpdate !== []) {
                DB::table('agents')->where('id', $keepAgent)->update($agentUpdate);
            }

            if ($fillBlanks) {
                $this->fillBlanks($keep, $from);
            }

            $this->retire($from);
        }

        $this->warnings = [...$this->warnings, ...$this->heads($from)];

        return [
            'before' => $before,
            'after' => ['email' => $email, 'lr_email' => $lrEmail],
            'counts' => $this->counts,
            'warnings' => $this->warnings,
        ];
    }

    private function exists(string $table, string $column): bool
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column);
    }

    private function note(string $table, int $moved, int $kept = 0): void
    {
        $this->counts[$table] ??= ['moved' => 0, 'kept' => 0];
        $this->counts[$table]['moved'] += $moved;
        $this->counts[$table]['kept'] += $kept;
    }

    private function simple(string $table, string $column, int $from, int $to): void
    {
        if (! $this->exists($table, $column)) {
            return;
        }

        $query = DB::table($table)->where($column, $from);
        $count = $this->dry ? (int) $query->count() : (int) $query->update([$column => $to]);

        if ($count > 0) {
            $this->note($table, $count);
        }
    }

    /** One inquiry per (listing, client): the kept account's own row wins. */
    private function listingInquiries(int $from, int $to): void
    {
        $this->unique('listing_inquiries', 'agent_id', ['listing_id', 'client_id'], $from, $to);
    }

    /** Tables where an agent has at most one row (their brief link, their page): it moves only if the kept account has none. */
    private function onePerAgent(string $table, int $from, int $to): void
    {
        if (! $this->exists($table, 'agent_id')) {
            return;
        }

        $has = DB::table($table)->where('agent_id', $to)->exists();
        $count = (int) DB::table($table)->where('agent_id', $from)->count();

        if ($count === 0) {
            return;
        }

        if ($has) {
            $this->note($table, 0, $count);

            return;
        }

        if (! $this->dry) {
            DB::table($table)->where('agent_id', $from)->update(['agent_id' => $to]);
        }
        $this->note($table, $count);
    }

    /** The old account's team place moves when the kept one has none; otherwise it is dropped. Either way the team choice is held against the LR sync. */
    private function team(int $from, int $to): void
    {
        if (! $this->exists('team_agents', 'agent_id')) {
            return;
        }

        $rows = DB::table('team_agents')->where('agent_id', $from)->pluck('id');

        if ($rows->isEmpty()) {
            return;
        }

        $has = DB::table('team_agents')->where('agent_id', $to)->exists();

        if ($has) {
            $this->warnings[] = 'Both accounts are on a team. The kept account stays on its own team; the old account\'s place is dropped.';
            $this->note('team_agents', 0, $rows->count());

            if (! $this->dry) {
                DB::table('team_agents')->whereIn('id', $rows)->delete();
            }
        } else {
            $this->note('team_agents', $rows->count());

            if (! $this->dry) {
                DB::table('team_agents')->whereIn('id', $rows)->update(['agent_id' => $to]);
            }
        }

        if (! $this->dry && LrTeamSchema::ready()) {
            try {
                app(LrTeamReconciler::class)->markAdminSet($to);
            } catch (Throwable $e) {
                Log::warning('Merge: could not hold the team choice', ['agent_id' => $to, 'error' => $e->getMessage()]);
            }
        }
    }

    /** Day counts: the old account's views are added onto the kept account's row for the same day. */
    private function viewCounts(string $table, array $keys, int $from, int $to): void
    {
        if (! $this->exists($table, 'agent_id')) {
            return;
        }

        $rows = DB::table($table)->where('agent_id', $from)->get();

        foreach ($rows as $row) {
            if (! $this->dry) {
                $where = ['agent_id' => $to] + array_combine($keys, array_map(fn ($k) => $row->{$k}, $keys));
                $exists = DB::table($table)->where($where)->exists();
                $exists ? DB::table($table)->where($where)->increment('views', (int) $row->views) : DB::table($table)->insert($where + ['views' => (int) $row->views]);
            }
        }

        $this->dry || DB::table($table)->where('agent_id', $from)->delete();

        if ($rows->isNotEmpty()) {
            $this->note($table, $rows->count());
        }
    }

    /**
     * Rows whose owner column is part of a unique key: moved one at a time, and a row the kept account already has stays on the old account.
     *
     * @param  list<string>  $others  the other columns of the unique key
     * @param  list<string>  $people  those of them that hold a users.id (a row between the two accounts would become one with itself)
     */
    private function unique(string $table, string $column, array $others, int $from, int $to, array $people = []): void
    {
        if (! $this->exists($table, $column)) {
            return;
        }

        $moved = $kept = 0;

        foreach (DB::table($table)->where($column, $from)->get() as $row) {
            $where = [$column => $to];
            foreach ($others as $other) {
                $where[$other] = $row->{$other};
            }

            // A thread or review between the two accounts themselves would become one with itself: it stays.
            $withSelf = array_filter($people, fn ($o) => (int) $row->{$o} === $to) !== [];

            if ($withSelf || DB::table($table)->where($where)->exists()) {
                $kept++;

                continue;
            }

            $this->dry || DB::table($table)->where('id', $row->id)->update([$column => $to]);
            $moved++;
        }

        if ($moved + $kept > 0) {
            $this->note($table, $moved, $kept);
        }
    }

    /** Chats the person started (user_id) and direct-message chats sent to them (type_id of an agent chat). */
    private function chats(int $from, int $to): void
    {
        if (! Schema::hasTable('chats')) {
            return;
        }

        $moved = $kept = 0;

        foreach (DB::table('chats')->where('user_id', $from)->orWhere(fn ($q) => $q->where('type', 'agent')->where('type_id', $from))->get() as $row) {
            $isStarter = (int) $row->user_id === $from;
            $new = ['type' => $row->type, 'type_id' => $isStarter ? $row->type_id : $to, 'user_id' => $isStarter ? $to : $row->user_id];
            $withSelf = $row->type === 'agent' && (int) $new['type_id'] === (int) $new['user_id'];

            if ($withSelf || DB::table('chats')->where($new)->exists()) {
                $kept++;

                continue;
            }

            $this->dry || DB::table('chats')->where('id', $row->id)->update($new);
            $moved++;
        }

        if ($moved + $kept > 0) {
            $this->note('chats', $moved, $kept);
        }
    }

    /** The old account's Claude connections and keys end: the person connects again from the kept account. */
    private function aiAccess(Agent $from, bool $dry): void
    {
        $user = $from->user;
        $count = Schema::hasTable('mcp_connections') ? (int) DB::table('mcp_connections')->where('user_id', $user->id)->whereNull('revoked_at')->count() : 0;

        if ($count > 0) {
            $this->warnings[] = "The old account has {$count} Claude connection".($count === 1 ? '' : 's').' that will be ended. The person connects again.';
        }

        if ($dry) {
            return;
        }

        McpConnections::endAll($user, McpConnections::ADMIN);

        if (Schema::hasTable('mcp_keys')) {
            DB::table('mcp_keys')->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
    }

    private function fillBlanks(Agent $keep, Agent $from): void
    {
        $keep = Agent::withTrashed()->findOrFail($keep->id);
        $from = Agent::withTrashed()->findOrFail($from->id);

        foreach (self::BLANK_FIELDS as $field) {
            if (blank($keep->{$field}) && filled($from->{$field})) {
                $keep->{$field} = $from->{$field};
            }
        }

        $socials = (array) ($keep->socials ?? []);
        foreach ((array) ($from->socials ?? []) as $network => $link) {
            if (blank($socials[$network] ?? null) && filled($link)) {
                $socials[$network] = $link;
            }
        }
        $keep->socials = $socials === [] ? null : $socials;
        $keep->saveQuietly();

        $avatar = is_array($keep->avatar) ? ($keep->avatar[0] ?? null) : $keep->avatar;
        DB::table('users')->where('id', $keep->user_id)->whereNull('avatar')->update(['avatar' => $avatar]);
    }

    /** The old account can no longer be signed into: its email is free (renamed above), its password random, every session gone, its agent row removed. */
    private function retire(Agent $from): void
    {
        $userId = (int) $from->user_id;

        DB::table('users')->where('id', $userId)->update(['password' => Hash::make(Str::random(40)), 'verification' => null, 'updated_at' => now()]);
        if (Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')->where('tokenable_id', $userId)->where('tokenable_type', User::class)->delete();
        }

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $userId)->delete();
        }

        DB::table('agents')->where('id', $from->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<string> */
    private function heads(Agent $from): array
    {
        $warnings = [];
        $last = $from->user->last_online_at;

        if ($last !== null && now()->diffInDays($last) < 30) {
            $warnings[] = 'The old account signed in within the last 30 days. Check this is the same person.';
        }

        return $warnings;
    }
}
