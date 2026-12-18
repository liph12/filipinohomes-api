<?php

namespace App\Services\TeamSecretary;

use App\Mail\TeamSecretaryInviteMailer;
use App\Models\Agent;
use App\Models\LoginLog;
use App\Models\Team;
use App\Models\TeamSecretary;
use App\Models\User;
use App\Services\AuditAuthService;
use App\Services\LeuterioreRealty\LrApiService;
use App\Services\McpOAuth\McpConnections;
use App\Support\TeamSecretaries;
use App\Support\TokenIssuer;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Everything a team leader (or an admin) does with a team secretary seat: invite, resend, cancel, remove; and what the
 * invited person does with the link: look it up, accept it.
 *
 * The invitation link is `/invite/team-secretary#<secret>`. Only the SHA-256 of the secret is stored. Looking a link up
 * never uses it up (mail scanners open links); accepting does, once. A resend or a cancel kills the old link at once.
 */
final class TeamSecretaryService
{
    public const VALID_DAYS = 7;
    private const MAX_SENDS = 5;
    private const RESEND_WAIT_SECONDS = 60;
    private const CLIENT_ROLE = 3;
    private const SECRETARY_ROLE = 5;

    /** A seat held by the email, in any team, that has not ended. The wording never names the other team. */
    private const TAKEN = 'That email already has a team secretary invitation or seat.';

    // ── Leader / admin actions ──────────────────────────────────────────────

    /** @return array{seat: TeamSecretary, mailed: bool} */
    public function invite(User $by, int $teamId, string $name, string $email): array
    {
        $email = strtolower(trim($email));

        abort_unless(TeamSecretaries::enabled(), 404, 'Team secretaries are not available right now.');
        abort_unless(TeamSecretaries::leads($by, $teamId), 403, 'You can only add a secretary to a team you lead.');
        abort_if(strtolower((string) $by->email) === $email, 422, 'That is your own email address.');

        $this->releaseExpired($email);
        $this->assertEligible($email, null);
        $this->assertNotInLeuterioRealty($email);

        $token = $this->newToken();

        try {
            $seat = TeamSecretary::query()->create([
                'team_id' => $teamId,
                'name' => trim($name),
                'email' => $email,
                'status' => TeamSecretary::INVITED,
                'live_email' => $email,
                'token_hash' => hash('sha256', $token),
                'token_expires_at' => now()->addDays(self::VALID_DAYS),
                'invited_by' => $by->id,
                'last_sent_at' => now(),
                'send_count' => 1,
            ]);
        } catch (QueryException $e) {
            // The unique live_email: someone else just took the seat.
            abort(422, self::TAKEN);
        }

        $mailed = $this->sendInvite($seat, $token, $by);

        TeamSecretaryAudit::record($by, 'invited', $seat, "{$by->name} invited {$seat->name} ({$email}) to be a secretary of ".$this->teamName($teamId).'.', ['email' => $email, 'team_id' => $teamId]);

        return ['seat' => $seat, 'mailed' => $mailed];
    }

    /** @return array{seat: TeamSecretary, mailed: bool} */
    public function resend(User $by, TeamSecretary $seat): array
    {
        $this->authorizeSeat($by, $seat);
        abort_unless(TeamSecretaries::enabled(), 404, 'Team secretaries are not available right now.');

        $seat = DB::transaction(function () use ($seat) {
            $locked = TeamSecretary::query()->lockForUpdate()->findOrFail($seat->id);

            abort_unless(in_array($locked->status, [TeamSecretary::INVITED, TeamSecretary::EXPIRED], true), 422, 'Only an invitation that has not been accepted can be sent again.');
            abort_if($locked->send_count >= self::MAX_SENDS, 429, 'This invitation was sent too many times. Cancel it and invite them again.');
            abort_if($locked->last_sent_at !== null && $locked->last_sent_at->gt(now()->subSeconds(self::RESEND_WAIT_SECONDS)), 429, 'Please wait a minute before sending it again.');

            if ($locked->status === TeamSecretary::EXPIRED) {
                // The seat was released when it expired: take it again only if nobody else did.
                $this->releaseExpired($locked->email);
                $this->assertEligible($locked->email, $locked->id);
            }

            return $locked;
        });

        $token = $this->newToken();

        try {
            $seat->forceFill([
                'status' => TeamSecretary::INVITED,
                'live_email' => $seat->email,
                'token_hash' => hash('sha256', $token),
                'token_expires_at' => now()->addDays(self::VALID_DAYS),
                'last_sent_at' => now(),
                'send_count' => $seat->send_count + 1,
            ])->save();
        } catch (QueryException $e) {
            abort(422, self::TAKEN);
        }

        $mailed = $this->sendInvite($seat, $token, $by);

        TeamSecretaryAudit::record($by, 'invite_resent', $seat, "{$by->name} sent {$seat->name}'s invitation again.");

        return ['seat' => $seat, 'mailed' => $mailed];
    }

    public function cancel(User $by, TeamSecretary $seat): TeamSecretary
    {
        $this->authorizeSeat($by, $seat);

        DB::transaction(function () use ($by, &$seat) {
            $seat = TeamSecretary::query()->lockForUpdate()->findOrFail($seat->id);
            abort_unless(in_array($seat->status, [TeamSecretary::INVITED, TeamSecretary::EXPIRED], true), 422, 'Only an invitation that has not been accepted can be cancelled. Remove an active secretary instead.');

            $this->end($seat, TeamSecretary::CANCELLED, $by, 'cancelled');
        });

        TeamSecretaryAudit::record($by, 'invite_cancelled', $seat, "{$by->name} cancelled {$seat->name}'s invitation.");

        return $seat;
    }

    /**
     * End an active seat: they are signed out everywhere at once and cannot sign in again. An account that was a plain
     * client before the invitation goes back to being one (no team access, signed out); anyone else stays blocked.
     */
    public function remove(User $by, TeamSecretary $seat): TeamSecretary
    {
        $this->authorizeSeat($by, $seat);

        $handedBack = false;

        DB::transaction(function () use ($by, &$seat, &$handedBack) {
            $seat = TeamSecretary::query()->lockForUpdate()->findOrFail($seat->id);
            abort_unless($seat->status === TeamSecretary::ACTIVE, 422, 'Only an active secretary can be removed.');

            $this->end($seat, TeamSecretary::REMOVED, $by, $by->isAdmin() ? 'removed_by_admin' : 'removed_by_leader');

            $user = $seat->user_id ? User::query()->lockForUpdate()->find($seat->user_id) : null;
            if ($user !== null) {
                // Login codes never expire on their own: spend any that is still out.
                $user->verification = 'verified';

                if ((int) $seat->previous_role_id === self::CLIENT_ROLE) {
                    $user->role_id = self::CLIENT_ROLE;
                    $user->role_locked = false;
                    $handedBack = true;
                }
                $user->save();

                $user->deviceTokens()->delete();
                $user->tokens()->delete();
                McpConnections::endAll($user, McpConnections::NO_ACCESS);
            }
        });

        TeamSecretaryAudit::record($by, 'removed', $seat, "{$by->name} removed {$seat->name} as a secretary of ".$this->teamName((int) $seat->team_id).'.'.($handedBack ? ' Their account went back to a client account.' : ''), ['handed_back_to_client' => $handedBack]);

        return $seat;
    }

    // ── The invited person ──────────────────────────────────────────────────

    /** What the accept page shows. Never uses the link up. */
    public function lookup(string $token): array
    {
        $seat = $this->seatForToken($token);

        abort_unless(TeamSecretaries::enabled(), 403, 'Team secretary access is not available right now. Please try again later.');
        $this->abortIfExpired($seat);

        return [
            'name' => $seat->name,
            'team_name' => $this->teamName((int) $seat->team_id),
            'inviter_name' => (string) ($seat->inviter?->name ?? 'Your team leader'),
            'expires_at' => $seat->token_expires_at?->toISOString(),
        ];
    }

    /**
     * Accept the invitation: the account is made (or an existing client account is turned into the seat), the link is
     * spent, and the person is signed in. Returns the same shape as a login.
     *
     * @return array{user: User, token: string}
     */
    public function accept(string $token, Request $request): array
    {
        $user = null;
        $seat = null;

        DB::transaction(function () use ($token, &$user, &$seat) {
            $seat = TeamSecretary::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            abort_if($seat === null, 404, 'This invitation link is no longer valid.');

            abort_unless(TeamSecretaries::enabled(), 403, 'Team secretary access is not available right now. Please try again later.');
            $this->abortIfExpired($seat);
            abort_unless(DB::table('teams')->where('id', $seat->team_id)->where('status', 'active')->exists(), 422, 'This team is no longer active.');

            // The same checks as at invite: a lot can change in a week.
            $this->assertEligible($seat->email, $seat->id);

            $user = User::query()->where('email', $seat->email)->lockForUpdate()->first();
            $previous = null;

            if ($user === null) {
                $user = new User();
                $user->name = $seat->name;
                $user->email = $seat->email;
                $user->password = Hash::make(Str::random(32));
                $user->email_verified_at = now();
            } elseif ((int) $user->role_id === self::CLIENT_ROLE) {
                $previous = self::CLIENT_ROLE;
            } else {
                // A secretary seat ended earlier and is being given again: keep what they were before the first one.
                $previous = TeamSecretary::query()->where('user_id', $user->id)->whereNotNull('previous_role_id')->orderBy('id')->value('previous_role_id');
            }

            $user->role_id = self::SECRETARY_ROLE;
            $user->role_locked = true;
            $user->verification = 'verified';
            $user->save();

            $seat->forceFill([
                'user_id' => $user->id,
                'status' => TeamSecretary::ACTIVE,
                'accepted_at' => now(),
                'token_hash' => null,
                'token_expires_at' => null,
                'previous_role_id' => $previous,
            ])->save();
        });

        $user->load('role');
        $signedIn = TokenIssuer::fromRequest($user, $request);
        LoginLog::record($user->id, $request->ip(), $request->userAgent());
        $user->recordLoginActivity();

        TeamSecretaryAudit::record($user, 'invite_accepted', $seat, "{$user->name} accepted the invitation to be a secretary of ".$this->teamName((int) $seat->team_id).'.');
        app(AuditAuthService::class)->recordLogin($user, 'invite', $request);

        return ['user' => $user, 'token' => $signedIn];
    }

    // ── Rules ───────────────────────────────────────────────────────────────

    /**
     * Whether this email may hold a team secretary seat. Used at invite and again at accept. Nothing here names another
     * team or says what kind of account the email belongs to beyond "not a person who can be added".
     */
    private function assertEligible(string $email, ?int $exceptSeatId): void
    {
        $taken = TeamSecretary::query()
            ->where('live_email', $email)
            ->when($exceptSeatId !== null, fn ($q) => $q->where('id', '!=', $exceptSeatId))
            ->exists();
        abort_if($taken, 422, self::TAKEN);

        $user = User::query()->where('email', $email)->first();

        if ($user !== null) {
            $role = (int) $user->role_id;
            // A plain client may be added. So may someone whose own earlier team secretary seat ended (their role is still
            // secretary): never a regional secretary, an agent, an editor or an admin.
            $returning = $role === self::SECRETARY_ROLE
                && TeamSecretary::query()->where('user_id', $user->id)->where('status', TeamSecretary::REMOVED)->exists()
                && ! TeamSecretary::query()->where('user_id', $user->id)->where('status', TeamSecretary::ACTIVE)->exists();

            abort_unless($role === self::CLIENT_ROLE || $returning, 422, 'That email cannot be added as a team secretary.');
            abort_if(Agent::withTrashed()->where('user_id', $user->id)->exists(), 422, 'That email cannot be added as a team secretary.');
        }

        abort_if(Agent::withTrashed()->where('lr_email', $email)->exists(), 422, 'That email cannot be added as a team secretary.');
    }

    /** Someone Leuterio Realty knows is an agent, not an outside secretary. A failed lookup does not block an invitation. */
    private function assertNotInLeuterioRealty(string $email): void
    {
        $lookup = app(LrApiService::class)->lookupAgentStatus($email);

        abort_if(($lookup['result'] ?? null) === LrApiService::LOOKUP_FOUND, 422, 'That email belongs to someone in Leuterio Realty, so it cannot be added as a team secretary.');
    }

    /** Release the seat of every invitation for this email whose link has run out. */
    private function releaseExpired(string $email): void
    {
        TeamSecretary::query()
            ->where('live_email', $email)
            ->where('status', TeamSecretary::INVITED)
            ->where('token_expires_at', '<', now())
            ->update(['status' => TeamSecretary::EXPIRED, 'live_email' => null]);
    }

    private function seatForToken(string $token): TeamSecretary
    {
        $token = trim($token);
        $seat = $token === '' || strlen($token) > 128
            ? null
            : TeamSecretary::query()->with('inviter')->where('token_hash', hash('sha256', $token))->first();

        abort_if($seat === null, 404, 'This invitation link is no longer valid.');

        return $seat;
    }

    private function abortIfExpired(TeamSecretary $seat): void
    {
        if ($seat->token_expires_at !== null && $seat->token_expires_at->lt(now())) {
            // The hash stays, so the same link keeps answering "expired" (not "invalid"); it can no longer be accepted.
            $seat->forceFill(['status' => TeamSecretary::EXPIRED, 'live_email' => null])->save();

            abort(410, 'This invitation has expired. Please ask your team leader to send it again.');
        }
    }

    /** A leader of the seat's team, or an admin. Answers 404 for anyone else, so a seat's existence is not revealed. */
    private function authorizeSeat(User $by, TeamSecretary $seat): void
    {
        abort_unless(
            $by->isAdmin() || TeamSecretaries::leads($by, (int) $seat->team_id),
            404,
            'Not found.',
        );
    }

    private function end(TeamSecretary $seat, string $status, User $by, string $reason): void
    {
        $seat->forceFill([
            'status' => $status,
            'live_email' => null,
            'token_hash' => null,
            'token_expires_at' => null,
            'ended_at' => now(),
            'ended_by' => $by->id,
            'end_reason' => $reason,
        ])->save();
    }

    private function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function link(string $token): string
    {
        return rtrim((string) config('services.frontend.url', 'https://filipinohomes.com'), '/').'/invite/team-secretary#'.$token;
    }

    private function teamName(int $teamId): string
    {
        return (string) (Team::query()->whereKey($teamId)->value('name') ?? 'the team');
    }

    /** True when the email was handed to the mail system. A failure is reported and does not undo the invitation. */
    private function sendInvite(TeamSecretary $seat, string $token, User $by): bool
    {
        try {
            Mail::to($seat->email)->send(new TeamSecretaryInviteMailer(
                $seat->email,
                $seat->name,
                $this->teamName((int) $seat->team_id),
                (string) $by->name,
                $this->link($token),
                self::VALID_DAYS,
            ));

            return true;
        } catch (\Throwable $e) {
            Log::warning('Team secretary invitation email failed', ['seat' => $seat->id, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
