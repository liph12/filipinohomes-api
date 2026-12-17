<?php

namespace App\Services\LeuterioreRealty;

use App\Support\LrAgentStatus;
use Illuminate\Support\Facades\Http;

class LrApiService
{
    public const LOOKUP_FOUND = 'found';
    public const LOOKUP_NOT_FOUND = 'not_found';
    public const LOOKUP_ERROR = 'error';

    private const BASE_URL = 'https://api.leuteriorealty.com/lr/v1/public/api/agent';
    // v2 endpoint exposes richer agent detail (birthday, gender).
    private const AGENT_DETAIL_URL = 'https://api.leuteriorealty.com/lr/v2/public/api/agents';

    // LR roleId → Filipino Homes role_id
    // LR 1 = admin → FH 1 (admin)
    // LR 3 = secretary → FH 5 (secretary) - bypass FIRE check (secretary is not a licensed agent, staff role)
    // LR 4 = agent → FH 2 (agent) — requires FIRE check
    // LR 6 = team leader → FH 2 (agent) — bypasses FIRE check
    // LR 7 = unit manager → FH 2 (agent) — bypasses FIRE check
    private const ALLOWED_LR_ROLES = [1, 3, 4, 6, 7];
    private const FIRE_CHECK_REQUIRED_ROLES = [4];

    private const LR_ROLE_TO_FH_ROLE = [
        1 => 1, // admin
        3 => 5, // secretary
        4 => 2, // agent
        6 => 2, // agent (team leader)
        7 => 2, // agent (unit manager)
    ];

    public function fetchAgentByEmail(string $email): ?array
    {
        try {
            $response = Http::timeout(10)->get(self::BASE_URL . '/' . urlencode($email));

            if ($response->successful()) {
                return $response->json();
            }

            return null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Richer agent detail from the v2 endpoint — includes `birthday` and
     * `gender` (0 = male, 1 = female). Returns the `data` payload or null.
     */
    public function agentDetail(string $email): ?array
    {
        try {
            // The v2 detail payload is large and routinely takes ~11s, so the
            // usual 10s timeout silently fails. Give it generous headroom.
            $res = Http::timeout(30)->acceptJson()
                ->get(self::AGENT_DETAIL_URL . '/' . urlencode(strtolower(trim($email))));
            return $res->successful() ? $res->json('data') : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * What LR says about one agent's status, as a discriminated result.
     *
     * fetchAgentByEmail() collapses a miss, a 429 and an outage into null, which
     * is fine for a login path and wrong here: this feeds a sync that demotes
     * people, and reading "LR is rate-limiting us" as "this agent left" would
     * hide a working agent's listings. So only a clean answer counts:
     *
     *   found     — HTTP 200 with a top-level `status` (its value may be null)
     *               in a payload that names the address asked about.
     *               `status` comes back normalised; '' when LR has none.
     *   not_found — {"success":false,"message":"User not found."} (HTTP 403 today).
     *               About 58% of FH's agents get this, so it never means "left".
     *   error     — 429, 5xx, any other 403, a timeout, a payload without
     *               `status`, or one about a different address. Retry later;
     *               never act on it.
     *
     * `remaining` is LR's X-RateLimit-Remaining (60 requests a minute per IP,
     * shared with real sign-ins), so the caller can back off before it starves
     * them. Raw payloads are never returned: they carry personal data.
     *
     * A found hit also says which sales team LR has the agent on (`team`): the
     * same payload carries it, and the team sync reads it from here so nobody
     * has to ask LR twice. It is null for anything but a found hit.
     *
     * A found hit also carries the name LR has for the person (`name`, one line, cut to a column's width): the admin LR Match
     * page shows it before an admin links an address, so a wrong one is seen as somebody else's name. It is null for
     * anything but a found hit, and nothing else of the payload leaves this class.
     *
     * @return array{result: string, status: ?string, http_status: ?int, remaining: ?int, error: ?string, team: ?array{id: ?int, name: string, is_leader: bool}, name: ?string, fire_certificates: ?int, role_id: ?int}
     */
    public function lookupAgentStatus(string $email): array
    {
        $email = strtolower(trim($email));

        try {
            // A hit routinely takes 2–12 s; a miss answers in about 0.3 s.
            $res = Http::timeout(30)->acceptJson()->get(self::BASE_URL . '/' . urlencode($email));
        } catch (\Throwable $e) {
            return $this->statusLookup(self::LOOKUP_ERROR, error: 'transport: ' . $e->getMessage());
        }

        $code = $res->status();
        $remaining = is_numeric($header = $res->header('X-RateLimit-Remaining')) ? (int) $header : null;
        $body = $res->json();

        if (is_array($body) && ($body['success'] ?? null) === false && ($body['message'] ?? null) === 'User not found.') {
            return $this->statusLookup(self::LOOKUP_NOT_FOUND, http: $code, remaining: $remaining);
        }

        if (! $res->successful()) {
            return $this->statusLookup(self::LOOKUP_ERROR, http: $code, remaining: $remaining, error: "http {$code}");
        }

        if (! is_array($body) || ! array_key_exists('status', $body)) {
            return $this->statusLookup(self::LOOKUP_ERROR, http: $code, remaining: $remaining, error: 'malformed payload');
        }

        // The answer must be about the agent we asked about. A payload for a
        // different address — or one that doesn't say whose it is — is never
        // trusted: demoting someone on another person's record is the one
        // mistake a retry can't undo. (LR echoes the address back; 22 of 22
        // sampled hits matched.)
        $about = is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
        if ($about !== $email) {
            return $this->statusLookup(self::LOOKUP_ERROR, http: $code, remaining: $remaining, error: 'identity mismatch');
        }

        // array_merge, not `+`: the union keeps the LEFT value, and statusLookup() already has team => null.
        return array_merge($this->statusLookup(
            self::LOOKUP_FOUND,
            status: LrAgentStatus::normalize($body['status']),
            http: $code,
            remaining: $remaining,
        ), [
            'team' => self::teamOf($body),
            'name' => self::nameOf($body),
            'fire_certificates' => self::fireOf($body),
            'role_id' => is_numeric($body['roleId'] ?? null) ? (int) $body['roleId'] : null,
        ]);
    }

    /** @return array{result: string, status: ?string, http_status: ?int, remaining: ?int, error: ?string, team: ?array{id: ?int, name: string, is_leader: bool}, name: ?string, fire_certificates: ?int, role_id: ?int} */
    private function statusLookup(string $result, ?string $status = null, ?int $http = null, ?int $remaining = null, ?string $error = null): array
    {
        return [
            'result' => $result,
            'status' => $status,
            'http_status' => $http,
            'remaining' => $remaining,
            'error' => $error !== null ? substr($error, 0, 500) : null,
            'team' => null,
            'name' => null,
            'fire_certificates' => null,
            'role_id' => null,
        ];
    }

    /** FIRE certificates LR counts for the agent, as a plain number (capped to the column's width); null when LR sends none. */
    private static function fireOf(array $body): ?int
    {
        $n = $body['fire_certificates'] ?? null;

        return is_numeric($n) && (int) $n >= 0 ? min((int) $n, 65535) : null;
    }

    /** The person's name in an agent payload, on one line; null when LR sends none. */
    private static function nameOf(array $body): ?string
    {
        $name = is_scalar($body['name'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', (string) $body['name'])) : '';

        return $name === '' ? null : mb_substr($name, 0, 191);
    }

    /** The width of agents.lr_team_name; LR's name is cut to it for the same reason its status is (LrAgentStatus::MAX_LENGTH). */
    public const TEAM_NAME_MAX_LENGTH = 191;

    /**
     * The sales team in an agent payload: `team.sales_team.teamname` (and `.id`
     * when LR sends one) and `team.isleader`.
     *
     * Read defensively, because nobody has seen what LR sends for an agent with
     * no team: a missing block, a null, an empty name or a shape we do not know
     * all mean "LR has no team for this agent" — an answer, never an error. An
     * agent with no team cannot be its leader, whatever the flag says.
     *
     * @return array{id: ?int, name: string, is_leader: bool}
     */
    private static function teamOf(array $body): array
    {
        $team = is_array($body['team'] ?? null) ? $body['team'] : [];
        $sales = is_array($team['sales_team'] ?? null) ? $team['sales_team'] : [];

        $name = is_scalar($sales['teamname'] ?? null) ? (string) $sales['teamname'] : '';
        // One line, single spaces: LR names arrive with stray spaces and line breaks.
        $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, self::TEAM_NAME_MAX_LENGTH);

        if ($name === '') {
            return ['id' => null, 'name' => '', 'is_leader' => false];
        }

        $id = $sales['id'] ?? null;

        return [
            'id' => is_numeric($id) && (int) $id > 0 ? (int) $id : null,
            'name' => $name,
            'is_leader' => in_array($team['isleader'] ?? null, [1, '1', true], true),
        ];
    }

    public function isAllowedRole(array $lrData): bool
    {
        return in_array($lrData['roleId'] ?? null, self::ALLOWED_LR_ROLES, true);
    }

    /**
     * Would an LR agent with this role and FIRE count pass today's sign-in rule? The one definition the sign-in path
     * and the Duplicate Names page share: an allowed role, and for the roles that need it, at least 3 FIRE certificates.
     */
    public static function qualifies(?int $roleId, ?int $fireCertificates): bool
    {
        if (! in_array($roleId, self::ALLOWED_LR_ROLES, true)) {
            return false;
        }

        return ! in_array($roleId, self::FIRE_CHECK_REQUIRED_ROLES, true) || ($fireCertificates ?? 0) >= 3;
    }

    public function requiresFireCheck(array $lrData): bool
    {
        return in_array($lrData['roleId'] ?? null, self::FIRE_CHECK_REQUIRED_ROLES, true);
    }

    public function hasRequiredFireCertificates(array $lrData): bool
    {
        return ($lrData['fire_certificates'] ?? 0) >= 3;
    }

    public function mapToFhRoleId(array $lrData): int
    {
        return self::LR_ROLE_TO_FH_ROLE[$lrData['roleId']] ?? 2;
    }

    public function parseName(string $fullName): array
    {
        $parts = preg_split('/\s+/', trim($fullName));

        if (count($parts) === 1) {
            return [
                'first_name' => $parts[0],
                'middle_name' => null,
                'last_name' => null,
            ];
        }

        if (count($parts) === 2) {
            return [
                'first_name' => $parts[0],
                'middle_name' => null,
                'last_name' => $parts[1],
            ];
        }

        return [
            'first_name' => $parts[0],
            'middle_name' => implode(' ', array_slice($parts, 1, -1)),
            'last_name' => end($parts),
        ];
    }
}
