<?php

namespace App\Services\AiActions;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\Refusal;
use App\Models\McpConnection;
use App\Models\McpKey;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpOAuth\OAuthClients;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Changes Claude prepared for a person to confirm on the website (docs/mcp.md, "Changes"): the only code that writes
 * mcp_pending_actions, and the one place the rules of it are kept.
 *
 *  - Claude PROPOSES (propose()): a row is saved, nothing else happens. A person has at most `waiting_max` changes
 *    waiting at once (a draft the website finishes does not count), and a newer proposal for the same record replaces
 *    the one before it. It lasts `expires_hours`.
 *  - The person CONFIRMS (confirm()) on the website, in their own session: the person, their role and the switch are
 *    checked again, a record that has moved since is shown again (state "changed") instead of being changed, one
 *    request claims the action (a double press runs it once), the kind's service does it as the person, and it is marked
 *    done in the same transaction.
 *  - Or DECLINES it, or lets it expire. A reply draft (a kind the website's own form finishes) is only kept and marked
 *    used.
 *
 * Limits and exactly-once are rows and a claim token in the database, never the cache (it is per instance in production).
 */
final class PendingActions
{
    /** The states confirm() answers with, which the controller maps to the website's statuses. */
    public const DONE = 'done';

    public const CHANGED = 'changed';

    public const BUSY = 'busy';

    public const OVER = 'over';

    public const NOT_ALLOWED = 'not_allowed';

    public const NOT_CONFIRMABLE = 'not_confirmable';

    public const FAILED = 'failed';

    public const ERROR = 'error';

    public const NOT_FOUND = 'not_found';

    public static function waitingMax(): int
    {
        return (int) config('fhmcp.actions.waiting_max', 10);
    }

    public static function expiresHours(): int
    {
        return (int) config('fhmcp.actions.expires_hours', 24);
    }

    /** The AI behind a call: the one a sign-in was made for, and Claude for a key (a key is Claude Code's). */
    private static function providerOf(?McpConnection $connection): string
    {
        return $connection === null ? OAuthClients::PROVIDER_CLAUDE : (OAuthClients::providerOf($connection->client_id) ?? OAuthClients::PROVIDER_CLAUDE);
    }

    /** The name of the AI behind an action, as a person reads it. */
    public static function aiName(McpPendingAction $action): string
    {
        return OAuthClients::providerName((string) $action->ai) ?: 'Claude';
    }

    /**
     * Saves what Claude asks for. Nothing changes until the person confirms.
     *
     * @param  array<string, mixed>  $payload  what was asked for, validated, as FH's own values
     *
     * @throws Refusal when the person already has as many waiting as are allowed
     * @throws InvalidArgumentException for a kind that does not exist
     */
    public function propose(User $person, McpRole $role, string $kind, array $payload, ?string $recordType = null, ?int $recordId = null, ?McpKey $key = null, ?McpConnection $connection = null, ?int $expiresHours = null): McpPendingAction
    {
        $handler = ActionKinds::for($kind) ?? throw new InvalidArgumentException("There is no kind of change called {$kind}.");

        return DB::transaction(function () use ($person, $role, $kind, $payload, $recordType, $recordId, $key, $connection, $handler, $expiresHours): McpPendingAction {
            // One person's proposals are taken one at a time, so two at once cannot both slip under the limit. The person's row is
            // what is locked (their pending rows may be none, and two transactions can both hold a lock on nothing).
            User::query()->whereKey($person->id)->lockForUpdate()->first(['id']);
            $this->sweep($person->id);

            // A newer proposal for the same record replaces an older one of the same kind.
            if ($recordType !== null && $recordId !== null) {
                McpPendingAction::query()->where('user_id', $person->id)->where('kind', $kind)->where('record_type', $recordType)->where('record_id', $recordId)
                    ->where('status', McpPendingAction::PENDING)->update(['status' => McpPendingAction::SUPERSEDED, 'decided_at' => now()]);
            }

            // Only changes the person confirms are held to the limit, and only they count towards it. A draft the website's
            // own form finishes (a reply the agent sends) has a limit of its own in its tool: it is not refused for want of
            // room, and it does not use up the room a change needs.
            if ($handler->confirmable()) {
                $waiting = McpPendingAction::query()->where('user_id', $person->id)->whereIn('kind', $this->confirmableKinds())->waiting()->count();

                if ($waiting >= self::waitingMax()) {
                    throw new Refusal("There are already {$waiting} changes waiting for this person to confirm on the Filipino Homes website. They have to confirm or decline some before another can be prepared.");
                }
            }

            $action = new McpPendingAction([
                'public_id' => Str::random(32),
                'user_id' => $person->id,
                'role' => $role->value,
                'kind' => $kind,
                'record_type' => $recordType,
                'record_id' => $recordId,
                'payload' => $payload,
                'ai' => self::providerOf($connection),
                'mcp_key_id' => $key?->id,
                'mcp_connection_id' => $connection?->id,
                'status' => McpPendingAction::PENDING,
                'expires_at' => now()->addHours($expiresHours ?? self::expiresHours()),
            ]);
            $action->fingerprint = $handler->fingerprint($action);
            $action->save();

            return $action;
        });
    }

    /**
     * Makes a change at once, because the public cannot see it yet (a new event), and keeps a row of it as
     * done, so it is on the list of what Claude did and its audit rows say so. `$do` runs as the person, inside the same
     * transaction as the row, and gives back what was made: `message`, `link`, and `record_id` when it has one. If it throws,
     * nothing is kept.
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(McpPendingAction): array{message: string, link: string|null, link_label?: string, record_id?: int}  $do
     */
    public function runNow(User $person, McpRole $role, string $kind, array $payload, ?string $recordType, ?int $recordId, Closure $do, ?McpKey $key = null, ?McpConnection $connection = null): McpPendingAction
    {
        ActionKinds::for($kind) ?? throw new InvalidArgumentException("There is no kind of change called {$kind}.");

        return DB::transaction(function () use ($person, $role, $kind, $payload, $recordType, $recordId, $do, $key, $connection): McpPendingAction {
            $action = new McpPendingAction([
                'public_id' => Str::random(32),
                'user_id' => $person->id,
                'role' => $role->value,
                'kind' => $kind,
                'record_type' => $recordType,
                'record_id' => $recordId,
                'payload' => $payload,
                'ai' => self::providerOf($connection),
                'mcp_key_id' => $key?->id,
                'mcp_connection_id' => $connection?->id,
                'status' => McpPendingAction::DONE,
                'expires_at' => now(),
                'decided_at' => now(),
                'executed_at' => now(),
            ]);
            $action->save();

            $result = AiAction::run($action, fn (): array => $do($action));

            $action->forceFill(['result' => $result, 'record_id' => $result['record_id'] ?? $recordId])->save();

            return $action;
        });
    }

    /**
     * The ones waiting for this person, the newest first.
     *
     * @return Collection<int, McpPendingAction>
     */
    public function waiting(User $person): Collection
    {
        $this->sweep($person->id);

        // What a person whose role or the switch no longer lets them have it is not shown either: a title is a name and a count.
        return McpPendingAction::query()->where('user_id', $person->id)->waiting()->orderByDesc('id')->get()
            ->filter(fn (McpPendingAction $action): bool => $this->mayStillSee($action, $person))->values();
    }

    /** Whether the person's role (as it is now) still covers the change and the "Changes" switch still lets them have it. */
    public function mayStillSee(McpPendingAction $action, User $person): bool
    {
        $role = McpRole::of($person);
        $made = McpRole::tryFrom($action->role);

        return $role !== null && $made !== null && $role->covers($made) && CapabilitySwitch::allows(Capability::Actions, $role);
    }

    /** One of this person's own, whatever its state; someone else's, or one that is not there, is null. */
    public function find(User $person, string $publicId): ?McpPendingAction
    {
        if (preg_match('/^[A-Za-z0-9]{32}$/', $publicId) !== 1) {
            return null;
        }

        $this->sweep($person->id);

        return McpPendingAction::query()->where('user_id', $person->id)->where('public_id', $publicId)->first();
    }

    /**
     * What the confirm page shows for one action of the person's, and whether the button works: the preview from the record
     * as it is now, the `version` of it (what confirm() is told the person saw), whether the person may press the button, and
     * whether the record moved since Claude prepared it.
     *
     * @return array{preview: Preview|null, version: string|null, can_confirm: bool, changed: bool}
     */
    public function detail(McpPendingAction $action, User $person): array
    {
        $kind = ActionKinds::for($action->kind);

        if ($kind === null || ! $kind->confirmable() || ! $action->isWaiting()) {
            return ['preview' => null, 'version' => null, 'can_confirm' => false, 'changed' => false];
        }

        $preview = $kind->preview($action, $person);
        $version = $kind->fingerprint($action);

        return [
            'preview' => $preview,
            'version' => $version,
            'can_confirm' => $preview->blocked === null && $this->mayConfirm($action, $kind, $person),
            'changed' => $version !== $action->fingerprint,
        ];
    }

    /**
     * Confirms it: the person pressed the button on the confirm page. `$seen` is the version of the record the page showed
     * them (detail()): what is done is only ever what they saw, so a record that moved after they looked is shown again
     * (state "changed") instead of being changed. Without it, it is held to the record as it was when Claude prepared it.
     *
     * @return array{state: string, action: McpPendingAction|null, preview: Preview|null, version: string|null, result: array<string, mixed>|null, message: string|null}
     */
    public function confirm(User $person, string $publicId, ?string $seen = null): array
    {
        $action = $this->find($person, $publicId);

        if ($action === null) {
            return $this->outcome(self::NOT_FOUND);
        }

        if ($action->status === McpPendingAction::EXECUTING) {
            return $this->outcome(self::BUSY, $action);
        }

        if (! $action->isWaiting()) {
            return $this->outcome(self::OVER, $action);
        }

        $kind = ActionKinds::for($action->kind);

        if ($kind === null || ! $kind->confirmable()) {
            return $this->outcome(self::NOT_CONFIRMABLE, $action);
        }

        // The person, their role and the switch, as they are now (not as they were when Claude prepared it).
        if (! $this->mayConfirm($action, $kind, $person)) {
            return $this->outcome(self::NOT_ALLOWED, $action, message: 'You cannot confirm this change now: it may be switched off, or it is no longer yours to make.');
        }

        // A record that moved since they looked is shown again as it is now.
        $now = $kind->fingerprint($action);

        if (! hash_equals($seen ?? (string) $action->fingerprint, $now)) {
            return $this->outcome(self::CHANGED, $action, preview: $kind->preview($action, $person), version: $now);
        }

        return $this->claimAndRun($action, fn (): array => $kind->execute($action, $person));
    }

    /**
     * Claims the action (a double press runs it once), runs `$execute` as the person inside one transaction together with marking
     * the action done, and answers with the outcome. Shared by the confirm page's button (confirm()) and the box in the chat
     * (finishInChat()), so the two cannot differ in how exactly-once, undo and failure work.
     *
     * @param  Closure(): array<string, mixed>  $execute  what the kind does; throws ActionRefused / InvalidArgumentException / ValidationException for a refusal
     * @return array{state: string, action: McpPendingAction|null, preview: Preview|null, version: string|null, result: array<string, mixed>|null, message: string|null}
     */
    private function claimAndRun(McpPendingAction $action, Closure $execute): array
    {
        $token = bin2hex(random_bytes(16));
        $claimed = McpPendingAction::query()->whereKey($action->id)->waiting()->update(['status' => McpPendingAction::EXECUTING, 'claimed_at' => now(), 'claim_token' => $token]);

        if ($claimed !== 1) {
            return $this->outcome(self::BUSY, $action->fresh() ?? $action);
        }

        $action = $action->fresh() ?? $action;

        try {
            $result = DB::transaction(function () use ($execute, $action, $token): array {
                $result = AiAction::run($action, $execute);

                $done = McpPendingAction::query()->whereKey($action->id)->where('status', McpPendingAction::EXECUTING)->where('claim_token', $token)
                    ->update(['status' => McpPendingAction::DONE, 'result' => json_encode($result), 'executed_at' => now(), 'decided_at' => now(), 'claimed_at' => null, 'claim_token' => null]);

                if ($done !== 1) {
                    throw new ClaimLost('The claim on the action is not this request\'s any more.');
                }

                return $result;
            });
        } catch (ClaimLost) {
            return $this->outcome(self::BUSY, $action->fresh() ?? $action);
        } catch (ActionRefused|InvalidArgumentException $e) {
            $this->fail($action, $token, $e->getMessage());

            return $this->outcome(self::FAILED, $action->fresh() ?? $action, message: $e->getMessage());
        } catch (ValidationException $e) {
            $message = (string) (collect($e->errors())->flatten()->first() ?? 'That change is not valid any more.');
            $this->fail($action, $token, $message);

            return $this->outcome(self::FAILED, $action->fresh() ?? $action, message: $message);
        } catch (Throwable $e) {
            // Nothing was kept (the transaction is undone), so it is not over: the claim goes back and the person can press again.
            report($e);
            $this->release($action, $token);

            return $this->outcome(self::ERROR, $action->fresh() ?? $action, message: 'Something went wrong on our side, and nothing was changed. Try again; if it keeps happening, tell the FH team.');
        }

        return $this->outcome(self::DONE, $action->fresh() ?? $action, result: $result);
    }

    /**
     * Finishes a kind from the box in the chat (a reply the agent sends): the person pressed Send there. `$seen` is the version of
     * what the box showed (FinishedInChat::chatVersion): a record that moved since (the client wrote again) is not acted on,
     * it is answered as "changed" with the version it has now, so the box shows it and the person presses again. The person,
     * their role and the switches are checked as they are now, and one press does it once (claimAndRun).
     *
     * @param  array<string, mixed>  $with  what the box sent besides the version
     * @return array{state: string, action: McpPendingAction|null, preview: Preview|null, version: string|null, result: array<string, mixed>|null, message: string|null}
     */
    public function finishInChat(User $person, string $publicId, string $seen, array $with = []): array
    {
        $action = $this->find($person, $publicId);

        if ($action === null) {
            return $this->outcome(self::NOT_FOUND);
        }

        if ($action->status === McpPendingAction::EXECUTING) {
            return $this->outcome(self::BUSY, $action);
        }

        if (! $action->isWaiting()) {
            return $this->outcome(self::OVER, $action);
        }

        $kind = ActionKinds::for($action->kind);

        if (! $kind instanceof FinishedInChat) {
            return $this->outcome(self::NOT_CONFIRMABLE, $action);
        }

        if (! $this->mayStillSee($action, $person) || ! $kind->mayFinishInChat($action, $person)) {
            return $this->outcome(self::NOT_ALLOWED, $action, message: 'This reply cannot be sent from here now: it may be switched off, or the inquiry is no longer open or no longer yours.');
        }

        $now = $kind->chatVersion($action, $person);

        if ($now === null) {
            return $this->outcome(self::NOT_ALLOWED, $action, message: 'This reply cannot be sent from here now: the inquiry is no longer open or no longer yours.');
        }

        if (! hash_equals($seen, $now)) {
            return $this->outcome(self::CHANGED, $action, version: $now);
        }

        return $this->claimAndRun($action, fn (): array => $kind->finishInChat($action, $person, $with));
    }

    /** The person declines it. False when it is not waiting any more. */
    public function decline(User $person, McpPendingAction $action): bool
    {
        return McpPendingAction::query()->whereKey($action->id)->where('user_id', $person->id)->waiting()
            ->update(['status' => McpPendingAction::DECLINED, 'decided_at' => now()]) === 1;
    }

    /** A kind the website finishes itself (a reply draft) was used: the agent sent it. False when it is not waiting, or not that kind of action. */
    public function used(User $person, McpPendingAction $action): bool
    {
        $kind = ActionKinds::for($action->kind);

        if ($kind === null || $kind->confirmable()) {
            return false;
        }

        return McpPendingAction::query()->whereKey($action->id)->where('user_id', $person->id)->waiting()
            ->update(['status' => McpPendingAction::DONE, 'decided_at' => now(), 'executed_at' => now()]) === 1;
    }

    /**
     * Marks what ran out as expired (for one person, or for everyone), and returns how many; and gives back claims that were never
     * finished. Safe to run twice and from two servers: it only ever touches rows already past their end or their claim.
     */
    public function sweep(?int $userId = null): int
    {
        // An action whose confirm died (the claim ran past CLAIM_SECONDS) is the person's again, so that it can be pressed,
        // expire or be pruned like any other: nothing else would ever move it out of "executing". A request that is only slow
        // and finishes later finds its claim gone and undoes what it did (ClaimLost).
        McpPendingAction::query()->where('status', McpPendingAction::EXECUTING)->where('claimed_at', '<', now()->subSeconds(McpPendingAction::CLAIM_SECONDS))
            ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
            ->update(['status' => McpPendingAction::PENDING, 'claimed_at' => null, 'claim_token' => null]);

        return McpPendingAction::query()->where('status', McpPendingAction::PENDING)->where('expires_at', '<=', now())
            ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
            ->update(['status' => McpPendingAction::EXPIRED, 'decided_at' => now()]);
    }

    /**
     * Closes what was prepared through a connection or a key that has just been ended: a change an AI asked for with access
     * the person (or an admin) took away is not left waiting for a button. A person's own cancel, in short. Never fails the
     * ending itself (turning access off has to work even when this cannot), and does nothing where the table is not there yet.
     */
    public static function cancelPreparedThrough(?int $connectionId = null, ?int $keyId = null): int
    {
        try {
            if (($connectionId === null && $keyId === null) || ! Schema::hasTable('mcp_pending_actions')) {
                return 0;
            }

            return McpPendingAction::query()->where('status', McpPendingAction::PENDING)
                ->where(fn ($through) => $through->when($connectionId !== null, fn ($query) => $query->where('mcp_connection_id', $connectionId))
                    ->when($keyId !== null, fn ($query) => $query->orWhere('mcp_key_id', $keyId)))
                ->update(['status' => McpPendingAction::DECLINED, 'decided_at' => now()]);
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** Deletes what has been over for long: done, declined, expired, superseded or failed longer ago than `$days`. Returns how many. */
    public function prune(int $days = 90): int
    {
        $total = 0;

        do {
            $ids = McpPendingAction::query()->whereIn('status', [McpPendingAction::DONE, McpPendingAction::DECLINED, McpPendingAction::EXPIRED, McpPendingAction::SUPERSEDED, McpPendingAction::FAILED])
                ->where('updated_at', '<', now()->subDays($days))->limit(1000)->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : McpPendingAction::query()->whereIn('id', $ids)->delete();
            $total += $deleted;
        } while ($deleted === 1000);

        return $total;
    }

    /** @return list<string> the kinds a person confirms on the confirm page (not the ones the website's own form finishes) */
    private function confirmableKinds(): array
    {
        return array_values(array_filter(ActionKinds::keys(), fn (string $key): bool => ActionKinds::for($key)?->confirmable() === true));
    }

    /** The person, their role (as it is now) and the switch all let them confirm this. */
    private function mayConfirm(McpPendingAction $action, ActionKind $kind, User $person): bool
    {
        return $this->mayStillSee($action, $person) && $kind->mayConfirm($action, $person);
    }

    /** Gives a claim back: the change was not made, and the action waits for the person as it did. */
    private function release(McpPendingAction $action, string $token): void
    {
        McpPendingAction::query()->whereKey($action->id)->where('status', McpPendingAction::EXECUTING)->where('claim_token', $token)
            ->update(['status' => McpPendingAction::PENDING, 'claimed_at' => null, 'claim_token' => null]);
    }

    private function fail(McpPendingAction $action, string $token, string $message): void
    {
        McpPendingAction::query()->whereKey($action->id)->where('claim_token', $token)
            ->update(['status' => McpPendingAction::FAILED, 'error' => Str::limit($message, 250, ''), 'decided_at' => now(), 'claimed_at' => null, 'claim_token' => null]);
    }

    /**
     * @param  array<string, mixed>|null  $result
     * @return array{state: string, action: McpPendingAction|null, preview: Preview|null, version: string|null, result: array<string, mixed>|null, message: string|null}
     */
    private function outcome(string $state, ?McpPendingAction $action = null, ?Preview $preview = null, ?array $result = null, ?string $message = null, ?string $version = null): array
    {
        return ['state' => $state, 'action' => $action, 'preview' => $preview, 'version' => $version, 'result' => $result, 'message' => $message];
    }
}
