<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\LoginLog;
use App\Models\User;
use App\Models\DeviceToken;
use App\Support\DeviceLabel;
use App\Support\TokenIssuer;
use App\Support\Impersonation;
use App\Http\Resources\UserResourceCollection;
use App\Http\Resources\UserResource;
use App\Services\User\LoginUserService;
use App\Services\AuditAuthService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use App\Mail\LoginOtpMailer;
use App\Mail\InquiryMailer;
use App\Mail\ContactUsMailer;
use App\Support\SharedInbox;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use App\Services\LeuterioreRealty\LrApiService;
use App\Models\Agent;
use Illuminate\Support\Facades\DB;
use App\Models\UserInfo;
use App\Models\Inquiry;
use App\Services\LeuterioreRealty\TeamSyncService;
use App\Services\Agent\AgentCachePurger;
use App\Services\McpOAuth\McpConnections;

class UserController extends Controller
{
    public function sendInquiry(Request $request)
    {
        $deviceId = $request->input('device_id');

        if (!$deviceId) {
            return response()->json([
                'message' => 'Device ID is required.'
            ], 400);
        }

        $cacheKey = "inquiry_attempts:{$deviceId}";
        $banKey   = "inquiry_ban:{$deviceId}";

        if (Cache::has($banKey)) {
            return response()->json([
                'message' => 'Too many requests. Try again after 5 minutes.'
            ], 429);
        }

        $attempts = Cache::get($cacheKey, 0);

        if ($attempts >= 5) {
            Cache::put($banKey, true, now()->addMinutes(5));

            return response()->json([
                'message' => 'You are temporarily blocked for 5 minutes.'
            ], 429);
        }

        Cache::put($cacheKey, $attempts + 1, now()->addMinute());

        $userInfo = $request->input('user_info');

        // Trim name/email before validation so leading/trailing whitespace
        // doesn't sneak past the validators or land in the database.
        $request->merge([
            'name'  => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
            'email' => is_string($request->input('email')) ? trim($request->input('email')) : $request->input('email'),
        ]);

        $validated = $request->validate([
            'name'    => 'required|string|max:255',
            // Strict email validation: rfc syntax + dns lookup (rejects
            // addresses like asd@d.c whose domain has no MX/A records) +
            // strict RFC 5321 mode. The `spoof` homoglyph check is
            // intentionally omitted — it requires PHP's Intl extension,
            // which isn't installed on the production server.
            'email'   => ['required', 'email:rfc,dns,strict', 'max:255'],
            'message' => 'required|string|max:5000',
            // Identifies which page submitted the form ('home_get_in_touch',
            // 'contact_page'). Optional — older clients still post without it,
            // and the blade falls back to a generic label.
            'source'  => 'nullable|string|max:64',
        ]);

        // Notify every admin — role_id=1, minus per-user mutes (System Users
        // mute button). Matches MessageNotificationMailer's admin lookup so
        // the inquiry inbox stays in sync with admin team membership instead
        // of pointing at a single hardcoded mailbox.
        $adminEmails = User::where('role_id', 1)
            ->where('admin_emails_muted', false)
            ->whereNotNull('email')
            ->pluck('email')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($adminEmails)) {
            // Defensive — a bad migration could leave the admin role empty,
            // or every admin muted their emails (System Users). Log and bail;
            // the Inquiry row below still lands in the admin Contact Inbox.
            Log::warning('sendInquiry: no unmuted admin recipients (role_id=1)');
        } else {
            // To: the shared public inbox (info@filipinohomes.com) so admins
            // don't see each other's emails exposed in the recipient header.
            // Actual delivery to every admin happens via BCC.
            // SMTP failures must not 500 the inquiry — Inquiry row below
            // is the real persistence; email is a notification.
            try {
                // BCC minus the shared mailbox itself — an admin whose email is
                // info@ (or the current SMTP account) would add a duplicate copy.
                $to = env('MAIL_FROM_ADDRESS', 'info@filipinohomes.com');
                Mail::to(SharedInbox::to($to))
                    ->bcc(SharedInbox::bccWithout($adminEmails, $to))
                    ->send(new InquiryMailer(
                        clientName:    $validated['name'],
                        clientEmail:   $validated['email'],
                        clientMessage: $validated['message'],
                        source:        $validated['source'] ?? null,
                    ));
            } catch (\Throwable $e) {
                Log::warning('Get In Touch inquiry email failed', [
                    'error' => $e->getMessage(),
                ]);
                app(\App\Services\AuditMailService::class)->recordFailure(
                    $e,
                    InquiryMailer::class,
                    $adminEmails,
                    'New inquiry from ' . ($validated['name'] ?? 'visitor'),
                );
            }
        }

        Inquiry::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'message' => $validated['message'],
            // Persist the source label so /admin/inquiries can filter by
            // which public form the submission came from
            // (home_get_in_touch / maintenance_page). Null for older
            // clients that don't post a source.
            'source' => $validated['source'] ?? null,
            'device' => $userInfo['device'],
            'country' => $userInfo['country'],
            'state' => $userInfo['state'],
            'city' => $userInfo['city']
        ]);

        return response()->json([
            'message' => 'Inquiry sent successfully!'
        ]);
    }

    /**
     * Handle the dedicated Contact Us form. Unlike sendInquiry (the generic
     * /inquiry endpoint), this accepts the richer fields the public Contact
     * Us page collects — phone, inquiry type, subject — and routes to the
     * dedicated emails.contact-us blade so admins see them rendered nicely.
     *
     * Shares the same per-device rate limit as sendInquiry to stop someone
     * spamming both endpoints from one machine.
     */
    public function sendContactUs(Request $request)
    {
        $deviceId = $request->input('device_id');

        if (!$deviceId) {
            return response()->json([
                'message' => 'Device ID is required.'
            ], 400);
        }

        $cacheKey = "inquiry_attempts:{$deviceId}";
        $banKey   = "inquiry_ban:{$deviceId}";

        if (Cache::has($banKey)) {
            return response()->json([
                'message' => 'Too many requests. Try again after 5 minutes.'
            ], 429);
        }

        $attempts = Cache::get($cacheKey, 0);

        if ($attempts >= 5) {
            Cache::put($banKey, true, now()->addMinutes(5));
            return response()->json([
                'message' => 'You are temporarily blocked for 5 minutes.'
            ], 429);
        }

        Cache::put($cacheKey, $attempts + 1, now()->addMinute());

        $userInfo = $request->input('user_info');

        $request->merge([
            'name'  => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
            'email' => is_string($request->input('email')) ? trim($request->input('email')) : $request->input('email'),
        ]);

        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            // See sendInquiry: rfc+dns+strict rejects junk like asd@d.c.
            // `spoof` is omitted because it needs the Intl extension.
            'email'       => ['required', 'email:rfc,dns,strict', 'max:255'],
            'message'     => 'required|string|max:5000',
            'phone'       => 'nullable|string|max:64',
            'inquiryType' => 'nullable|string|max:128',
            'subject'     => 'nullable|string|max:255',
        ]);

        // Same admin fan-out as sendInquiry — every non-muted admin
        // (role_id=1) gets the message so contact-form submissions don't sit
        // in a single mailbox.
        $adminEmails = User::where('role_id', 1)
            ->where('admin_emails_muted', false)
            ->whereNotNull('email')
            ->pluck('email')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($adminEmails)) {
            Log::warning('sendContactUs: no unmuted admin recipients (role_id=1)');
        } else {
            // BCC pattern (mirrors sendInquiry above) — admin emails stay
            // hidden behind info@filipinohomes.com. Same SMTP-resilience
            // wrap so the persistence call below still runs even if the
            // mail send fails.
            try {
                // BCC minus the shared mailbox itself — an admin whose email is
                // info@ (or the current SMTP account) would add a duplicate copy.
                $to = env('MAIL_FROM_ADDRESS', 'info@filipinohomes.com');
                Mail::to(SharedInbox::to($to))
                    ->bcc(SharedInbox::bccWithout($adminEmails, $to))
                    ->send(new ContactUsMailer(
                        clientName:    $validated['name'],
                        clientEmail:   $validated['email'],
                        clientMessage: $validated['message'],
                        clientPhone:   $validated['phone']       ?? null,
                        inquiryType:   $validated['inquiryType'] ?? null,
                        clientSubject: $validated['subject']     ?? null,
                    ));
            } catch (\Throwable $e) {
                Log::warning('Contact Us email failed', [
                    'error' => $e->getMessage(),
                ]);
                app(\App\Services\AuditMailService::class)->recordFailure(
                    $e,
                    ContactUsMailer::class,
                    $adminEmails,
                    'Contact Us submission from ' . ($validated['name'] ?? 'visitor'),
                );
            }
        }

        // Persist via the same Inquiry table so submissions stay in one place.
        // Subject + type + phone are appended to message body for the model.
        $composedMessage = $validated['message'];
        $metaLines = array_filter([
            !empty($validated['inquiryType']) ? "Inquiry Type: {$validated['inquiryType']}" : null,
            !empty($validated['subject'])     ? "Subject: {$validated['subject']}"         : null,
            !empty($validated['phone'])       ? "Phone: {$validated['phone']}"             : null,
        ]);
        if (!empty($metaLines)) {
            $composedMessage = implode("\n", $metaLines) . "\n\n" . $composedMessage;
        }

        Inquiry::create([
            'name'    => $validated['name'],
            'email'   => $validated['email'],
            'message' => $composedMessage,
            // Hardcoded — this endpoint is exclusively the Contact Us
            // page; sendInquiry handles the home Get-In-Touch and
            // maintenance forms via their own `source` values.
            'source'  => 'contact_page',
            'device'  => $userInfo['device']  ?? null,
            'country' => $userInfo['country'] ?? null,
            'state'   => $userInfo['state']   ?? null,
            'city'    => $userInfo['city']    ?? null,
        ]);

        return response()->json([
            'message' => 'Message sent successfully!'
        ]);
    }

    public function registerWithOtp(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email'
        ]);

        $email = $validated['email'];
        $user = User::where('email', $email)->first();

        if ($user && $user->verification === 'verified') {
            return response()->json([
                'message' => 'Email is already registered.'
            ], 409);
        }

        if (!$user) {
            $user = User::create([
                'name' => Str::before($email, '@'),
                'email' => $email,
                'password' => Str::random(32),
                'role_id' => 3,
                'verification' => 'pending',
            ]);
        }

        $otp = Str::upper(Str::random(6));
        $user->verification = $otp;
        $user->save();

        try {
            Mail::to($email)->send(new LoginOtpMailer($email, $otp, $user->name));
        } catch (\Throwable $e) {
            Log::warning('OTP email failed', ['email' => $email, 'error' => $e->getMessage()]);
            app(\App\Services\AuditMailService::class)->recordFailure(
                $e,
                LoginOtpMailer::class,
                [$email],
                'OTP login code',
            );
        }

        return response()->json([
            'message' => 'Register OTP successfully sent!'
        ]);
    }

    public function registerRequestVerifyOtp(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'otp' => 'required|string'
        ]);

        $verified = $this->findUserByLoginCode($validated['email'], $validated['otp']);

        if (!$verified) {
            return response()->json([
                'message' => 'Invalid one time pin.'
            ], 403);
        }

        // One token per login → each device can be logged out independently.
        // The token name labels the session in the user's "active devices" list.
        $token = TokenIssuer::fromRequest($verified, $request);

        $verified->verification = 'verified';
        $verified->email_verified_at = now();
        $verified->save();

        return response()->json([
            'user' => $verified,
            'token' => $token
        ]);
    }

    public function dashboardUsersByDate(Request $request): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'date_start'  => 'nullable|date',
            'date_end'    => 'nullable|date|after_or_equal:date_start',
            'granularity' => 'nullable|in:day,month,year',
            'role'        => 'nullable|in:all,agent,client',
        ]);

        // role_id per RoleSeeder: admin=1, agent=2, client=3, editor=4.
        if ($request->user()->role_id !== 1) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $start = $validated['date_start'] ?? now()->startOfYear()->toDateString();
        $end   = $validated['date_end']   ?? now()->toDateString();
        $gran  = $validated['granularity'] ?? 'day';
        $role  = $validated['role'] ?? 'all';

        $roleIds = $role === 'agent' ? [2] : ($role === 'client' ? [3] : [2, 3]);

        $bucketExpr = match ($gran) {
            'year'  => "DATE_FORMAT(created_at, '%Y-01-01')",
            'month' => "DATE_FORMAT(created_at, '%Y-%m-01')",
            default => "DATE(created_at)",
        };

        $rows = User::query()
            ->selectRaw("$bucketExpr as bucket_start, SUM(role_id = 2) as agents, SUM(role_id = 3) as clients")
            ->whereIn('role_id', $roleIds)
            ->whereBetween('created_at', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->groupBy('bucket_start')
            ->orderBy('bucket_start')
            ->get();

        $totals = ['agent' => 0, 'client' => 0, 'total' => 0];
        $data = $rows->map(function ($row) use ($gran, &$totals) {
            $agent  = (int) $row->agents;
            $client = (int) $row->clients;
            $totals['agent']  += $agent;
            $totals['client'] += $client;
            $totals['total']  += $agent + $client;

            return [
                'bucket_start' => $row->bucket_start,
                'bucket_label' => match ($gran) {
                    'year'  => substr($row->bucket_start, 0, 4),
                    'month' => date('M Y', strtotime($row->bucket_start)),
                    default => date('M j, Y', strtotime($row->bucket_start)),
                },
                'counts' => ['agent' => $agent, 'client' => $client, 'total' => $agent + $client],
            ];
        });

        return response()->json([
            'data'   => $data,
            'totals' => $totals,
            'meta'   => ['granularity' => $gran, 'from' => $start, 'to' => $end, 'role' => $role],
        ]);
    }

    public function index(Request $request)
    {
        // Signup window for Client Insights' "Newly Signed Up Clients" panel.
        // days=N is a calendar-day window (1 = today, 2 = since yesterday, …;
        // default 10 preserves the original behavior). An explicit
        // date_from/date_to custom range wins over days when provided.
        $query = User::query()->latest();

        if ($request->filled('date_from') || $request->filled('date_to')) {
            if ($from = $request->query('date_from')) {
                $query->where('created_at', '>=', $from . ' 00:00:00');
            }
            if ($to = $request->query('date_to')) {
                $query->where('created_at', '<=', $to . ' 23:59:59');
            }
        } else {
            $days = max(1, min((int) $request->query('days', 10), 365));
            $query->where('created_at', '>=', now()->subDays($days - 1)->startOfDay());
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        // Client Insights asks for role=client only; without it every role is listed.
        if ($role = $request->query('role')) {
            $query->whereHas('role', fn ($q) => $q->where('name', $role));
        }

        $perPage = (int) $request->query('per_page', 10);

        return new UserResourceCollection(
            $query->paginate($perPage)
        );
    }

    public function userSettings(Request $request)
    {
        // System Users is an admin page, and this lists every account's email
        // and mobile number.
        if ($request->user()?->role?->name !== 'admin') {
            abort(403);
        }

        // agentRecord (removed rows too) feeds the Status column's agent status;
        // the agent's listings count feeds the "Also an agent · N listings"
        // chip on admins who list properties.
        $query = User::query()
            ->with(['role', 'agent' => fn ($q) => $q->withCount('listings'), 'agentRecord'])
            ->latest();

        // Every typed word must be in the account name or email, or in the
        // agent profile's name or mobile — in any order, so "anthony leuterio"
        // also finds "Anthony Gerard Leuterio".
        \App\Support\WordSearch::apply(
            $query,
            $request->query('search'),
            ['users.name', 'users.email'],
            ['agent' => ['agents.first_name', 'agents.middle_name', 'agents.last_name', 'agents.mobile_no']],
        );

        if ($request->query('role') === 'team_leader') {
            // Not a role of its own: an agent who leads an active team (team_agents.is_leader), as the sidebar's
            // team pages and TeamLeadershipService count them.
            $query->whereExists(function ($q) {
                $q->selectRaw('1')->from('team_agents as tl_ta')
                    ->join('agents as tl_a', 'tl_a.id', '=', 'tl_ta.agent_id')
                    ->join('teams as tl_t', 'tl_t.id', '=', 'tl_ta.team_id')
                    ->whereColumn('tl_a.user_id', 'users.id')
                    ->whereNull('tl_a.deleted_at')
                    ->where('tl_ta.is_leader', 1)
                    ->where('tl_ta.status', 'active')
                    ->where('tl_t.status', 'active');
            });
        } elseif ($role = $request->query('role')) {
            $query->whereHas('role', fn ($q) => $q->where('name', $role));
        }

        // Status filter: an agent status, or `removed` (agent profile removed by
        // an admin). Admins are never given an agent status, so they drop out.
        $status = (string) $request->query('status', '');
        if ($status === \App\Support\LeftCompany::REMOVED) {
            $query->whereHas('role', fn ($q) => $q->where('name', '!=', 'admin'))
                ->whereDoesntHave('agent')
                ->whereHas('agentRecord', fn ($q) => $q->onlyTrashed());
        } elseif (in_array($status, \App\Models\Agent::STATUSES, true)) {
            $query->whereHas('role', fn ($q) => $q->where('name', '!=', 'admin'))
                ->whereHas('agent', fn ($q) => $q->where('status', $status));
        }

        $perPage = max(1, min((int) $request->query('per_page', 10), 50));

        return new UserResourceCollection(
            $query->paginate($perPage)
        );
    }

    public function show($id)
    {
        return new UserResource(
            User::find($id)
        );
    }

    public function profile()
    {
        return new UserResource(
            User::find(Auth::user()->id)
        );
    }

    public function update($id, Request $request)
    {
        $user = User::findOrFail($id);
        $actor = $request->user();
        $actorIsAdmin = $actor?->role?->name === 'admin';

        // Authorization. Role fields are privilege changes → admin only
        // (previously ANY authenticated user could PATCH role_id — a
        // privilege-escalation hole). The per-admin email mute is likewise
        // admin only — it silences another admin's lead emails. Profile
        // fields: self or admin.
        if ($request->has('role_id') || $request->has('role_locked') || $request->has('admin_emails_muted')) {
            if (! $actorIsAdmin) {
                abort(403, 'Only admins can change user roles.');
            }
        } elseif (! $actorIsAdmin && $actor?->id !== $user->id) {
            abort(403, 'You can only update your own profile.');
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            // 'email' => 'sometimes|string|email|max:255|unique:users,email,' . $user->id,
            // 'password' => 'sometimes|string|min:6',
            'avatar'            => 'nullable|string|url',
            'mobile_no'         => 'nullable|string|max:20',
            // Client demographics — same enum as agents (in:male,female).
            'birthdate'         => 'nullable|date',
            'gender'            => 'nullable|string|in:male,female',
            'role_id' => 'sometimes|exists:roles,id',
            // Admin-pinned role (System Users "force" checkbox): while true,
            // LR-driven login syncs must not adjust role_id. Sent alongside a
            // role change; may also be toggled on its own to re-enable sync.
            'role_locked' => 'sometimes|boolean',
            // Per-admin mute of the admin notification email fan-outs
            // (System Users mute button).
            'admin_emails_muted' => 'sometimes|boolean',
        ]);

        // Readable audit line for role changes — the owen-it diff already
        // records old/new role_id; this makes the System Logs row legible
        // and separable from ordinary profile edits.
        $roleChanged = array_key_exists('role_id', $validated)
            && (int) $validated['role_id'] !== (int) $user->role_id;
        $lockChanged = array_key_exists('role_locked', $validated)
            && (bool) $validated['role_locked'] !== (bool) $user->role_locked;
        // A team secretary's role is their seat: it ends by removing them as a team secretary, which also signs them
        // out and puts back the account they had before. A role edit here would leave the seat and the role disagreeing.
        if ($roleChanged
            && \App\Support\TeamSecretaries::seatOf($user)?->status === \App\Models\TeamSecretary::ACTIVE) {
            abort(422, 'Remove them as a team secretary first.');
        }
        if ($roleChanged || $lockChanged) {
            $oldRole = $user->role?->name ?? "role#{$user->role_id}";
            $newRole = $roleChanged
                ? (\App\Models\Role::find((int) $validated['role_id'])?->name ?? "role#{$validated['role_id']}")
                : $oldRole;
            $lockNote = array_key_exists('role_locked', $validated)
                ? ($validated['role_locked'] ? ' (forced — LR login sync disabled)' : ' (unforced — LR login sync re-enabled)')
                : '';
            $user->auditDescription = $roleChanged
                ? "Role: {$oldRole} → {$newRole}{$lockNote}"
                : "Role lock changed for {$user->name}{$lockNote}";
            $user->auditSource = 'system_users';
        }

        // Same legibility treatment for the per-admin email mute — the System
        // Logs row should say what stopped, not just show a 0→1 diff.
        $muteChanged = array_key_exists('admin_emails_muted', $validated)
            && (bool) $validated['admin_emails_muted'] !== (bool) $user->admin_emails_muted;
        if ($muteChanged && ! $roleChanged && ! $lockChanged) {
            $user->auditDescription = $validated['admin_emails_muted']
                ? "Admin notification emails muted for {$user->name}"
                : "Admin notification emails resumed for {$user->name}";
            $user->auditSource = 'system_users';
        }

        $user->update($validated);

        // The agent profile/directory cards render this user's name and
        // avatar — purge just those two fields, never on every field this
        // endpoint can touch (in particular sessionPing()/authenticate()
        // write last_online_at/active_at via a query builder update, not
        // through here, so they were never at risk — this guard is belt
        // and braces against a future field being added to $validated
        // above that shouldn't trigger a purge either).
        if ($user->wasChanged(['name', 'avatar'])) {
            $agentId = (int) $user->agent()->value('id');
            if ($agentId > 0) {
                app(AgentCachePurger::class)->purgeAgent($agentId, true);
            }
        }

        // A manual switch to agent must also guarantee an agents profile —
        // the LR create-branches do this on signup, but a user who was
        // created as admin/client has no row, and without one every
        // agent-scoped surface (chat, listings, team sync, dormancy)
        // breaks. Minimal row; LR backfill fills the rest on her next login.
        if ($roleChanged && (int) $validated['role_id'] === 2 && ! $user->agent()->exists()) {
            $nameParts = app(LrApiService::class)->parseName($user->name ?? $user->email);
            Agent::create([
                'user_id'     => $user->id,
                'first_name'  => $nameParts['first_name'],
                'middle_name' => $nameParts['middle_name'],
                'last_name'   => $nameParts['last_name'],
                'mobile_no'   => $user->mobile_no,
            ]);
        }

        return new UserResource($user->refresh());
    }

    public function destroy(Request $request, $id)
    {
        // Admins only, and never their own account. This route sits in the
        // plain auth:sanctum group, so without the check any signed-in
        // account could delete any user. Checked before the lookup so a
        // non-admin gets the same 403 whether or not the id exists.
        $actor = $request->user();
        if (! $actor->isAdmin()) {
            abort(403, 'Only admins can delete accounts.');
        }
        if ((int) $actor->id === (int) $id) {
            abort(403, "You can't delete your own account.");
        }

        User::findOrFail($id)->delete();
    }

    public function login(Request $request, LoginUserService $loginUserService)
    {
        $credentials = $request->validate([
            'email'     => 'required|email',
            'password'  => 'required|string'
        ]);

        try {
            $result = $loginUserService->execute(
                $credentials,
                $request->ip(),
                $request->userAgent(),
                $request->input('device_name'),
            );
            // Surface in /admin/activity-logs alongside the
            // existing LoginLog write. New 'auth' category.
            if (isset($result['user']) && $result['user'] instanceof User) {
                app(AuditAuthService::class)->recordLogin(
                    $result['user'],
                    'password',
                    $request,
                );
            }
            return response()->json($result, 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], $e->getCode() ?: 401);
        }
    }

    public function authWithOtp(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            // First-touch acquisition id from the web's localStorage (fh_vid).
            'visitor_id' => 'nullable|string|max:64',
        ]);

        $email = $validated['email'];
        $user = User::where('email', $email)->first();

        // A team secretary whose seat ended (or while the feature is off) is told so, and no code is made or sent.
        if ($user && ($refusal = \App\Support\TeamSecretaries::refusalResponse($user))) {
            return $refusal;
        }

        if (!$user) {
            $lrService = new LrApiService();
            $lrData = $lrService->fetchAgentByEmail($email);

            if (!$lrData) {
                $user = User::create([
                    'name' => Str::before($email, '@'),
                    'email' => $email,
                    'password' => Str::random(32),
                    'role_id' => 3,
                    'verification' => 'pending',
                    'visitor_id' => $request->input('visitor_id'),
                ]);
            } else {
                if (!$lrService->isAllowedRole($lrData)) {
                    return response()->json([
                        'message' => 'Your role is not authorized to access this platform.',
                    ], 403);
                }

                if ($lrService->requiresFireCheck($lrData) && !$lrService->hasRequiredFireCertificates($lrData)) {
                    // `code` lets the frontend render a rich, explained alert
                    // (LR detection + training link + homebuyer hint) instead of
                    // a raw string; older frontends just show `message`.
                    return response()->json([
                        'code'    => 'fire_training_required',
                        'message' => "We've detected that this email is registered as a Leuterio Realty agent account. "
                            . 'Agent accounts must complete at least 3 FIRE training certificates before they can sign in. '
                            . 'Please finish your FIRE training at leuteriorealty.com, then try again. '
                            . 'If you are a homebuyer, use another personal email instead — you can inquire with any regular account.',
                    ], 403);
                }

                $fhRoleId = $lrService->mapToFhRoleId($lrData);
                $nameParts = $lrService->parseName($lrData['name'] ?? $email);

                $user = DB::transaction(function () use ($email, $nameParts, $lrData, $fhRoleId) {
                    $user = User::create([
                        'name' => $lrData['name'] ?? Str::before($email, '@'),
                        'email' => $email,
                        'password' => Str::random(32),
                        'role_id' => $fhRoleId,
                        'verification' => 'pending',
                    ]);

                    // They signed in with their LR email, so link it on the new
                    // agent — unless it's already linked to another agent
                    // (lr_email is unique), in which case leave it null.
                    $lrEmailAvailable = !Agent::where('lr_email', $email)->exists();

                    Agent::create([
                        'user_id' => $user->id,
                        'first_name' => $nameParts['first_name'],
                        'middle_name' => $nameParts['middle_name'],
                        'last_name' => $nameParts['last_name'],
                        'mobile_no' => $lrData['mobile_no'] ?? null,
                        'lr_email' => $lrEmailAvailable ? $email : null,
                        // LR `state` → FH office region (drives Secretary scoping).
                        'lr_state' => $lrData['state'] ?? null,
                        'region' => \App\Support\OfficeRegionMap::regionOf($lrData['state'] ?? null),
                    ]);

                    return $user;
                });
            }
        }

        $otp = Str::upper(Str::random(6));
        $user->verification = $otp;
        $user->save();

        try {
            Mail::to($email)->send(new LoginOtpMailer($email, $otp, $user->name));
        } catch (\Throwable $e) {
            Log::warning('OTP email failed', ['email' => $email, 'error' => $e->getMessage()]);
            app(\App\Services\AuditMailService::class)->recordFailure(
                $e,
                LoginOtpMailer::class,
                [$email],
                'OTP login code',
            );
        }

        return response()->json([
            'message' => 'Login OTP successfully sent!',
        ]);
    }

    public function authRequestVerifyOtp(Request $request)
    {
        $validated = $request->validate([
            'email'     => 'required|email',
            'otp'       => 'required|string|max:64',
            'user_info' => 'nullable|array',
        ]);

        $userInfo = $request->input('user_info');
        $verified = $this->findUserByLoginCode($validated['email'], $validated['otp']);

        if (!$verified) {
            return response()->json([
                'message' => 'Invalid one time pin.'
            ], 403);
        }

        // A code issued before the seat ended must not sign them in.
        if ($refusal = \App\Support\TeamSecretaries::refusalResponse($verified)) {
            return $refusal;
        }

        $userInfo['user_id'] = $verified->id;

        UserInfo::updateOrCreate(
            ['user_id' => $verified->id], // condition
            $userInfo
        );

        // One token per login → each device can be logged out independently.
        // The token name labels the session in the user's "active devices" list.
        $token = TokenIssuer::fromRequest($verified, $request);

        $verified->verification = "verified";
        $verified->save();

        // Sync team assignment from LR API if not yet in team_agents
        (new TeamSyncService())->syncForUser($verified);

        // Backfill blank LR fields (lr_email, birthdate, gender) from LR.
        // The v2 detail call is slow (~11s), so defer it to run AFTER the
        // login response is sent — login stays instant; the fields fill a
        // moment later. Only does anything when a field is still blank.
        defer(fn () => app(\App\Services\LeuterioreRealty\LrAgentBackfillService::class)
            ->backfill($verified->loadMissing('agent')));

        // Signing in counts as activity, so it refreshes the heartbeat. The
        // 45-day dormancy rule is applied by agents:deactivate-dormant, NOT
        // here — evaluating it at login only ever caught agents on their way
        // back, and silently undid admin reactivations.
        $verified->recordLoginActivity();

        LoginLog::record($verified->id, $request->ip(), $request->userAgent());

        app(AuditAuthService::class)->recordLogin($verified, 'otp', $request);

        return response()->json([
            'user' => $verified,
            'token' => $token
        ]);
    }

    /**
     * The user this login code was issued to, or null.
     *
     * `users.verification` holds the live code only while a sign-in is
     * pending; the rest of the time it's a status word ('pending' /
     * 'verified') or NULL. Matching the raw column let "otp":"verified" sign
     * in as anyone who had ever finished a login, so only a value shaped like
     * an issued code (Str::upper(Str::random(6)) — see authWithOtp) can match.
     * Case-insensitive like the old MySQL comparison: codes are stored upper.
     */
    private function findUserByLoginCode(string $email, string $code): ?User
    {
        $user = User::where('email', $email)->first();
        $stored = (string) $user?->verification;

        if (! $user || preg_match('/^[A-Z0-9]{6}$/', $stored) !== 1) {
            return null;
        }

        return hash_equals($stored, strtoupper(trim($code))) ? $user : null;
    }

    public function devLogin(Request $request)
    {
        $userInfo = $request->input('user_info');
        if (app()->environment() !== 'local') {
            abort(404);
        }

        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $email = $validated['email'];

        // Mirror the real login: pull the agent's LR profile so dev sessions get
        // the correct FH role + office region (skipping only OTP/FIRE gates). For
        // an email with no LR record, fall back to a plain agent (dev convenience).
        $lrService = new LrApiService();
        $lrData = $lrService->fetchAgentByEmail($email);
        $region = \App\Support\OfficeRegionMap::regionOf($lrData['state'] ?? null);

        $user = User::where('email', $email)->first();

        if (!$user) {
            if ($lrData) {
                $fhRoleId = $lrService->mapToFhRoleId($lrData);
                $nameParts = $lrService->parseName($lrData['name'] ?? $email);
                $user = DB::transaction(function () use ($email, $lrData, $nameParts, $fhRoleId, $region) {
                    $user = User::create([
                        'name' => $lrData['name'] ?? Str::before($email, '@'),
                        'email' => $email,
                        'password' => Str::random(32),
                        'role_id' => $fhRoleId,
                        'verification' => 'verified',
                    ]);
                    $lrEmailAvailable = !Agent::where('lr_email', $email)->exists();
                    Agent::create([
                        'user_id' => $user->id,
                        'first_name' => $nameParts['first_name'],
                        'middle_name' => $nameParts['middle_name'],
                        'last_name' => $nameParts['last_name'],
                        'mobile_no' => $lrData['mobile_no'] ?? null,
                        'lr_email' => $lrEmailAvailable ? $email : null,
                        'lr_state' => $lrData['state'] ?? null,
                        'region' => $region,
                    ]);
                    return $user;
                });
            } else {
                $user = User::create([
                    'name' => Str::before($email, '@'),
                    'email' => $email,
                    'password' => Str::random(32),
                    'role_id' => 2,
                    'verification' => 'verified',
                ]);
            }
        } elseif ($lrData) {
            // Existing dev user: keep role + region in sync with LR so testing
            // reflects the live profile (e.g. a pre-existing agent now mapped to
            // secretary). role_locked = admin pinned the role in System Users —
            // every LR-driven sync (this is currently the only existing-user
            // one; keep the guard on any future path) must leave it alone.
            $fhRoleId = $lrService->mapToFhRoleId($lrData);
            if (! $user->role_locked && (int) $user->role_id !== $fhRoleId) {
                $user->role_id = $fhRoleId;
                $user->save();
            }
            if ($agent = $user->agent) {
                $agent->fill([
                    'lr_state' => $lrData['state'] ?? $agent->lr_state,
                    'region' => $region ?? $agent->region,
                ])->saveQuietly();
            } else {
                $nameParts = $lrService->parseName($lrData['name'] ?? $email);
                $lrEmailAvailable = !Agent::where('lr_email', $email)->exists();
                Agent::create([
                    'user_id' => $user->id,
                    'first_name' => $nameParts['first_name'],
                    'middle_name' => $nameParts['middle_name'],
                    'last_name' => $nameParts['last_name'],
                    'mobile_no' => $lrData['mobile_no'] ?? null,
                    'lr_email' => $lrEmailAvailable ? $email : null,
                    'lr_state' => $lrData['state'] ?? null,
                    'region' => $region,
                ]);
            }
        }

        if ($refusal = \App\Support\TeamSecretaries::refusalResponse($user)) {
            return $refusal;
        }

        $userInfo['user_id'] = $user->id;
        
        UserInfo::updateOrCreate(
            ['user_id' => $user->id],
            $userInfo
        );

        // One token per login → each device can be logged out independently.
        $token = TokenIssuer::fromRequest($user, $request);

        // Sync team assignment from LR API if not yet in team_agents
        (new TeamSyncService())->syncForUser($user);

        // Backfill blank LR fields (lr_email, birthdate, gender) after response.
        defer(fn () => app(\App\Services\LeuterioreRealty\LrAgentBackfillService::class)
            ->backfill($user->loadMissing('agent')));

        // Signing in counts as activity — see recordLoginActivity(). The
        // dormancy rule lives in agents:deactivate-dormant, not here.
        $user->recordLoginActivity();

        LoginLog::record($user->id, $request->ip(), $request->userAgent());

        app(AuditAuthService::class)->recordLogin($user, 'dev', $request);

        return response()->json([
            'message' => 'Dev login successful.',
            // Load the role relation so the frontend's goToRoleDashboard reads
            // user.role.name and routes a secretary to /secretary/*.
            'user' => $user->load('role'),
            'token' => $token,
        ]);
    }

    public function logout(Request $request)
    {
        $user = $request->user();

        // Stop pushing to this device once it signs out. The client sends the
        // Expo token it registered; remove only that row so the user's other
        // devices keep receiving notifications.
        if ($expoToken = $request->input('expo_token')) {
            DeviceToken::where('user_id', $user->id)
                ->where('expo_token', $expoToken)
                ->delete();
        }

        // Revoke only this device's token (per-device logout).
        $user->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully',
        ], 200);
    }

    public function logoutAll(Request $request)
    {
        $user = $request->user();

        // Revoke every session and stop pushing to every device. A Claude connected to this account is
        // a session too: it does not outlive the sign-out.
        $user->deviceTokens()->delete();
        $user->tokens()->delete();
        McpConnections::endAll($user, McpConnections::LOGGED_OUT);

        return response()->json([
            'message' => 'Logged out of all devices',
        ], 200);
    }

    public function authenticate(Request $request)
    {
        $user = $request->user() ?? Auth::user();

        // Admin-impersonation sessions must NOT bump presence — otherwise the
        // agent would look "Online" to the public just because an admin is
        // using their account. /authenticate fires on every app load, so this
        // is the primary place the timestamp would leak; the heartbeat is gated
        // the same way below.
        if (!Impersonation::isImpersonated($user)) {
            $_user = User::find($user->id);
            $_user->active_at = now();
            $_user->last_online_at = now();
            $_user->save();
        }

        return response()->json(new UserResource($user));
    }

    public function sessionPing(Request $request)
    {
        // Bump `last_online_at` only. The frontend calls this every
        // 60s while the tab is visible, so any side effect here
        // multiplies by every logged-in user. LoginLog rows belong
        // to actual `authenticate()` calls — not heartbeats.
        //
        // Skip the bump for admin-impersonation sessions so the agent stays
        // offline to the public while the admin operates the account.
        if (!Impersonation::isImpersonated($request->user())) {
            User::where('id', $request->user()->id)
                ->update(['last_online_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Admin-only "appear offline" switch. Flips the caller's own
     * hide_online_presence so they drop out of the Online now staff list (and
     * the chat presence endpoint). Self-scoped — never touches another user —
     * and gated to admins so only staff who appear in the list can opt out.
     */
    public function updatePresenceVisibility(Request $request)
    {
        $actor = $request->user();
        if ($actor?->role?->name !== 'admin') {
            abort(403, 'Only admins can change their online visibility.');
        }

        $validated = $request->validate([
            'hide_online_presence' => 'required|boolean',
        ]);

        $actor->update(['hide_online_presence' => $validated['hide_online_presence']]);

        return response()->json([
            'hide_online_presence' => (bool) $actor->hide_online_presence,
        ]);
    }

    /**
     * Everyone currently online (last_online_at within the 5-min presence
     * window), across ALL roles — powers the chat/messaging "Online Users"
     * strip. `total` is the true unbounded count; `users` is a capped slice
     * for the avatar row (the strip scrolls, and payload stays small). The
     * viewer is excluded — you don't message yourself.
     */
    public function onlineUsers(Request $request)
    {
        $threshold = now()->subMinutes(5);
        $viewerId = optional($request->user())->id;

        // A team secretary sees only their own team's agents; no one else's list shows the outside secretaries.
        $teamScope = $request->user()?->teamSecretaryScope();
        $teamSecretaryIds = \App\Support\TeamSecretaries::ready()
            ? \App\Models\TeamSecretary::query()->whereNotNull('user_id')->pluck('user_id')->all()
            : [];

        $base = User::where('last_online_at', '>=', $threshold)
            // Admins who switched "appear offline" on never show in the list.
            ->where('hide_online_presence', false)
            ->when($viewerId, fn ($q) => $q->where('id', '!=', $viewerId))
            ->when($teamScope !== null, fn ($q) => $q->whereIn('id', $teamScope->agentUserIds))
            ->when($teamScope === null && $teamSecretaryIds !== [], fn ($q) => $q->whereNotIn('id', $teamSecretaryIds))
            // ?staff=1 → the dashboard "Online now" panel (staff only, no
            // clients). Omitted by the top-bar popover, which still lists all.
            ->when($request->boolean('staff'), fn ($q) => $q->whereHas(
                'role',
                fn ($r) => $r->whereIn('name', ['admin', 'agent', 'secretary', 'editor'])
            ));

        $total = (clone $base)->count();

        $users = $base
            ->with('role:id,name')
            ->orderByDesc('last_online_at')
            ->limit(100)
            ->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'avatar' => $u->avatar,
                'role' => $u->role->name ?? null,
                'last_online_at' => $u->last_online_at,
            ]);

        return response()->json(['total' => $total, 'users' => $users]);
    }

    public function getClients()
    {
        $users = User::whereHas('userInfo')->with('userInfo')->client()->get();

        return response()->json($users);
    }

    public function searchUsers(Request $request)
    {
        $search = $request->query('q', '');
        if (strlen($search) < 2) {
            return response()->json([]);
        }

        $currentUserId = Auth::id();
        // A team secretary can look up only the agents of their own team.
        $teamScope = Auth::user()?->teamSecretaryScope();

        $users = User::where('id', '!=', $currentUserId)
            ->when(Auth::user()?->isTeamSecretary(), fn ($q) => $q->whereIn('id', $teamScope?->agentUserIds ?? []))
            ->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            })
            ->select('id', 'name', 'email', 'avatar', 'role_id', 'active_at')
            ->with('role:id,name')
            ->limit(10)
            ->get();

        return response()->json($users);
    }
}
