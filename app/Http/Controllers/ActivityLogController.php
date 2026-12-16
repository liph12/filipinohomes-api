<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Audit;
use App\Models\User;
use App\Services\Inquiry\InquiryReassignmentService;
use App\Services\TeamLeadershipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ActivityLogController extends Controller
{
    /**
     * Canonical categories exposed in the UI filter. Adding a new category?
     * Add it here AND on the relevant model's $auditCategory.
     */
    public const CATEGORIES = [
        'listings',
        'listings_audit',
        'users',
        'agents',
        'projects',
        'ads',
        'content',
        'inquiries',
        'system',
        // Login / authentication events. Direct Audit::create writes
        // from AuditAuthService (login isn't a model mutation, so no
        // LogsActivity trait involved).
        'auth',
        // Outbound mail outcomes. Success writes are fired from the
        // global MessageSent listener; failure writes are fired from
        // try/catch blocks around every Mail::send call site via
        // AuditMailService::recordFailure().
        'mailer',
        // Security-relevant events that aren't model mutations:
        // rate_limit_hit (daily cap exceeded), user_blocked /
        // user_unblocked (block lifecycle). Written by
        // AuditSecurityService.
        'security',
        // Reel Maker usage (open / preview / generate / share). The reel video
        // is built client-side, so these are direct Audit::create writes from
        // AuditReelService via the /reels/events endpoint.
        'reels',
        // Admin SEO Manage actions: facility CRUD/rebrand/deactivate (via the
        // Facility model's LogsActivity trait, $auditCategory='seo') and
        // manual pipeline triggers (AuditSeoService::recordCommandTrigger).
        'seo',
        // NATCON convention campaign: event config, awardee recipients, photo
        // submissions and form fields (LogsActivity, $auditCategory='natcon').
        // The outbox and send batches are deliberately NOT audited — they exist
        // to churn status flips, and the sends themselves land under 'mailer'.
        'natcon',
        // Convention + public photo galleries: albums, photos (uploads,
        // captions, hide/remove/restore/permanent delete) and the photographer
        // upload links (LogsActivity, $auditCategory='gallery'). Photographer
        // rows carry no user — the actor is the link, named by `source`.
        'gallery',
        // "What's new" entries: written, edited, published, unpublished, archived and imported
        // (SiteUpdate, LogsActivity, $auditCategory='updates'; updates:import writes its own rows).
        // Readers' receipts (seen / Got it / thumbs up) are deliberately NOT audited.
        'updates',
    ];

    /**
     * Keys we never want surfaced in the activity feed even if old rows
     * captured them. Mirrors Listing::$auditExclude — kept in sync so the
     * write-side exclude and the read-side scrub stay aligned.
     */
    public const SCRUB_KEYS = [
        'clicks',
        'impressions',
        'views',
        'updated_at',
        'seo_tags',
    ];

    /**
     * Rendered mail bodies captured on mailer_sent rows. Kept OUT of the
     * paginated feed (they'd bloat every page) — the list only flags their
     * presence via `has_email_body`; the full body is served by show().
     */
    public const BODY_KEYS = ['body_html', 'body_text'];

    /**
     * Strip SCRUB_KEYS from old_values / new_values on each row. If both
     * diff sides become empty after stripping, the row carried no real
     * change and is dropped from the feed entirely.
     */
    public static function scrubRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $old = is_array($row['old_values'] ?? null) ? $row['old_values'] : [];
            $new = is_array($row['new_values'] ?? null) ? $row['new_values'] : [];
            foreach (self::SCRUB_KEYS as $k) {
                unset($old[$k], $new[$k]);
            }
            // Flag (but don't ship) captured email bodies — the detail modal
            // fetches them on demand via show().
            $row['has_email_body'] = false;
            foreach (self::BODY_KEYS as $k) {
                if (isset($new[$k]) && $new[$k] !== '') {
                    $row['has_email_body'] = true;
                }
                unset($new[$k]);
            }
            $row['old_values'] = $old;
            $row['new_values'] = $new;

            // Keep custom events (audited, resubmitted, deleted, etc.) even
            // if their diff is empty — the event itself is meaningful.
            $event = $row['event'] ?? '';
            $isMeaningfulEvent = in_array(
                $event,
                ['created', 'deleted', 'audited', 'resubmitted', 'restored'],
                true
            );
            // Keep rows that carry a human description even when the
            // diff is empty. New event families (logged_in, mailer_sent,
            // mailer_failed, inquiry_*) are description-only — they
            // don't mutate any model field, so old/new are always empty,
            // but the row IS meaningful.
            $hasDescription = !empty(trim((string) ($row['description'] ?? '')));
            if (!$isMeaningfulEvent && !$hasDescription && empty($old) && empty($new)) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    /**
     * Paginated activity log feed. Admin-only.
     *
     * Query params:
     *   - category:   string|csv  (e.g. "listings" or "listings,listings_audit")
     *   - event:      string      (created/updated/deleted/audited/resubmitted/restored)
     *   - source:     string
     *   - user_id:    int
     *   - subject_id: int
     *   - subject_type: string    (full class or short, e.g. "Listing")
     *   - search:     string      (matches user_name / subject_label / description)
     *   - from / to:  date (YYYY-MM-DD)
     *   - per_page:   int (1..100, default 25)
     */
    public function index(Request $request): JsonResponse
    {
        if (($request->user()->role->name ?? null) !== 'admin') {
            abort(403);
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 25)));

        $query = Audit::query()->latest('id');
        $this->applyFilters($query, $request);

        $paginated = $query->paginate($perPage);
        $rows = self::scrubRows($paginated->items() ? array_map(
            fn($m) => $m->toArray(),
            $paginated->items()
        ) : []);

        // Enrich each row with `user_is_team_leader` so the frontend
        // can render the TEAM LEADER badge variant on TL agents
        // (otherwise they'd display as plain AGENT, since user_role
        // only captures the base role name). Computed at read time —
        // the audit row stores no TL flag, and historical accuracy
        // (was-TL-at-the-time) isn't critical for the admin UI's
        // current-state badge.
        $userIds = array_values(array_unique(array_filter(array_map(
            fn ($row) => isset($row['user_id']) ? (int) $row['user_id'] : null,
            $rows
        ))));
        if (!empty($userIds)) {
            $tlMap = app(TeamLeadershipService::class)->isTeamLeaderBulk($userIds);
            foreach ($rows as &$row) {
                $uid = isset($row['user_id']) ? (int) $row['user_id'] : 0;
                $row['user_is_team_leader'] = $uid ? ($tlMap[$uid] ?? false) : false;
            }
            unset($row);
        }

        return response()->json([
            'data'         => $rows,
            'current_page' => $paginated->currentPage(),
            'last_page'    => $paginated->lastPage(),
            'per_page'     => $paginated->perPage(),
            'total'        => $paginated->total(),
            'from'         => $paginated->firstItem(),
            'to'           => $paginated->lastItem(),
        ]);
    }

    /**
     * The filters the list and the export share (see index() for what each means), so a file holds exactly the rows the
     * page showed.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Audit>  $query
     */
    private function applyFilters($query, Request $request): void
    {
        if ($category = $request->input('category')) {
            $cats = is_array($category) ? $category : explode(',', (string) $category);
            $cats = array_values(array_filter(array_map('trim', $cats)));
            if (!empty($cats)) $query->whereIn('category', $cats);
        }

        if ($event = $request->input('event')) {
            $query->where('event', $event);
        }

        if ($source = $request->input('source')) {
            $query->where('source', $source);
        }

        // Origin filters — populated on auth rows by AuditAuthService.
        // client ∈ mobile|web, platform ∈ android|ios|web.
        if ($client = trim((string) $request->input('client', ''))) {
            $query->where('client', $client);
        }

        if ($platform = trim((string) $request->input('platform', ''))) {
            $query->where('device_platform', $platform);
        }

        if ($userId = $request->input('user_id')) {
            $query->where('user_id', (int) $userId);
        }

        // Role filter — plain values (admin/agent/client/editor) match
        // the `user_role` column directly. `team_leader` is special-cased
        // because TL status is computed from the team_agents pivot, not
        // stored on the audit row; we resolve the current TL user_id set
        // and restrict the query to those ids. The Agent filter remains
        // inclusive of TLs (an admin auditing "all agent activity" would
        // expect TL activity to show up too); the team_leader filter is
        // an additive narrow-down.
        if ($role = trim((string) $request->input('role', ''))) {
            if ($role === 'team_leader') {
                $tlUserIds = Agent::query()
                    ->join('team_agents', 'agents.id', '=', 'team_agents.agent_id')
                    ->where('team_agents.is_leader', true)
                    ->where('team_agents.status', 'active')
                    ->pluck('agents.user_id')
                    ->all();
                if (empty($tlUserIds)) {
                    // No active TLs in the system — short-circuit to
                    // an empty result rather than emit `IN ()` which
                    // some MySQL versions choke on.
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereIn('user_id', $tlUserIds);
                }
            } else {
                $query->where('user_role', $role);
            }
        }

        if ($subjectId = $request->input('subject_id')) {
            $query->where('auditable_id', (int) $subjectId);
        }

        if ($subjectType = $request->input('subject_type')) {
            // Accept either a short class name ("Listing") or a fully qualified
            // one. Models don't all live under App\Models any more — the NATCON
            // module keeps its own under App\Natcon\Models — so a short name is
            // matched by suffix rather than by prepending one fixed namespace,
            // which could never have produced App\Natcon\Models\Recipient.
            if (! str_contains($subjectType, '\\')) {
                $query->where(function ($q) use ($subjectType) {
                    $q->where('auditable_type', 'App\\Models\\' . $subjectType)
                      ->orWhere('auditable_type', 'like', '%\\\\' . $subjectType);
                });
            } else {
                $query->where('auditable_type', $subjectType);
            }
        }

        if ($from = $request->input('from')) {
            $query->whereDate('created_at', '>=', $from);
        }

        if ($to = $request->input('to')) {
            $query->whereDate('created_at', '<=', $to);
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $like = '%' . $search . '%';
                $q->where('user_name', 'like', $like)
                  ->orWhere('subject_label', 'like', $like)
                  ->orWhere('description', 'like', $like);
            });
        }
    }

    /**
     * Single audit row WITH its captured email body (mailer rows). Admin-only.
     * The paginated feed strips bodies for weight; the detail modal fetches
     * them here on demand so admins can see exactly what a mailer sent.
     */
    public function show(Request $request, Audit $audit): JsonResponse
    {
        if (($request->user()->role->name ?? null) !== 'admin') {
            abort(403);
        }

        $row = $audit->toArray();
        // Scrub only the noise keys — KEEP the body so the modal can show it.
        $old = is_array($row['old_values'] ?? null) ? $row['old_values'] : [];
        $new = is_array($row['new_values'] ?? null) ? $row['new_values'] : [];
        foreach (self::SCRUB_KEYS as $k) {
            unset($old[$k], $new[$k]);
        }
        $row['old_values'] = $old;
        $row['new_values'] = $new;
        $row['has_email_body'] = !empty($new['body_html']) || !empty($new['body_text']);

        // Resolve each mail recipient's platform role so the modal can label
        // WHO received it (client / agent / admin / …) — admins couldn't tell
        // a client email apart from an agent one at a glance. Addresses with
        // no matching user (external contacts, the shared inbox) resolve to a
        // null role, which the UI renders as "Not a registered user".
        $recipients = is_array($new['recipients'] ?? null) ? $new['recipients'] : [];
        $recipientInfo = [];
        if (!empty($recipients)) {
            $emails = array_values(array_filter(array_map(
                fn ($e) => is_string($e) ? trim($e) : null,
                $recipients
            )));
            $byEmail = User::with('role:id,name')
                ->whereIn('email', $emails)
                ->get(['id', 'name', 'email', 'role_id'])
                ->keyBy(fn ($u) => strtolower((string) $u->email));
            foreach ($emails as $email) {
                $u = $byEmail->get(strtolower($email));
                $recipientInfo[] = [
                    'email' => $email,
                    'role'  => $u?->role?->name,
                    'name'  => $u?->name,
                ];
            }
        }
        $row['recipient_info'] = $recipientInfo;

        $uid = isset($row['user_id']) ? (int) $row['user_id'] : 0;
        $row['user_is_team_leader'] = $uid
            ? (app(TeamLeadershipService::class)->isTeamLeaderBulk([$uid])[$uid] ?? false)
            : false;

        return response()->json(['data' => $row]);
    }

    /**
     * Categories surfaced in the UI dropdown — canonical list + per-category
     * counts from the current dataset.
     */
    public function categories(Request $request): JsonResponse
    {
        if (($request->user()->role->name ?? null) !== 'admin') {
            abort(403);
        }

        $counts = Audit::query()
            ->selectRaw('category, COUNT(*) as total')
            ->whereNotNull('category')
            ->groupBy('category')
            ->orderBy('category')
            ->pluck('total', 'category')
            ->toArray();

        return response()->json([
            'all'    => self::CATEGORIES,
            'counts' => $counts,
        ]);
    }

    /**
     * Overview tab top-of-page stats. Rolls up:
     *   - today / 7-day / 30-day total event counts
     *   - the busiest category in the last 7 days
     *   - mailer_failed count in the last 7 days (signal that SMTP /
     *     transport is unhealthy — admins can spot a brewing incident)
     */
    public function overviewStats(Request $request): JsonResponse
    {
        if (($request->user()->role->name ?? null) !== 'admin') {
            abort(403);
        }

        $now = now();
        $today = $now->copy()->startOfDay();
        $week  = $now->copy()->subDays(7);
        $month = $now->copy()->subDays(30);

        $todayCount = Audit::where('created_at', '>=', $today)->count();
        $weekCount  = Audit::where('created_at', '>=', $week)->count();
        $monthCount = Audit::where('created_at', '>=', $month)->count();

        $topCategory = Audit::query()
            ->selectRaw('category, COUNT(*) as total')
            ->where('created_at', '>=', $week)
            ->whereNotNull('category')
            ->groupBy('category')
            ->orderByDesc('total')
            ->first();

        $failedMailer = Audit::where('event', 'mailer_failed')
            ->where('created_at', '>=', $week)
            ->count();

        return response()->json([
            'today'             => $todayCount,
            'week'              => $weekCount,
            'month'             => $monthCount,
            'top_category'      => $topCategory?->category,
            'top_category_count' => (int) ($topCategory?->total ?? 0),
            'failed_mailer_week' => $failedMailer,
        ]);
    }

    /**
     * Management tab storage panel. Returns the audit table footprint
     * (total rows + byte size via information_schema), the freshest and
     * oldest entries, the four age buckets driving the distribution
     * chart, and a per-threshold deletion preview so the Clear panel
     * can show "N records will be permanently deleted" without an
     * extra round-trip per dropdown change.
     */
    public function storageOverview(Request $request): JsonResponse
    {
        if (($request->user()->role->name ?? null) !== 'admin') {
            abort(403);
        }

        $total  = Audit::count();
        $oldest = Audit::min('created_at');
        $newest = Audit::max('created_at');

        // Bytes via information_schema. Wrapped in a try/catch since
        // some hosting setups (managed RDS read replicas, restricted
        // accounts) block direct information_schema reads — in that
        // case we fall back to a rough per-row estimate so the panel
        // still renders something useful.
        $sizeBytes = 0;
        try {
            $tableName = (new Audit)->getTable();
            $row = DB::selectOne(
                'SELECT (data_length + index_length) AS size_bytes
                   FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name = ?',
                [$tableName]
            );
            $sizeBytes = (int) ($row->size_bytes ?? 0);
        } catch (\Throwable $e) {
            // Conservative average — most audit rows land between
            // 0.7 KB (login events) and 2 KB (full diff rows). 1 KB
            // is a defensible middle estimate when the real query
            // path isn't available.
            $sizeBytes = (int) round($total * 1024);
        }

        $now = now();
        $bucket30  = Audit::where('created_at', '>=', $now->copy()->subDays(30))->count();
        $bucket90  = Audit::whereBetween('created_at', [
            $now->copy()->subDays(90),
            $now->copy()->subDays(30),
        ])->count();
        $bucket180 = Audit::whereBetween('created_at', [
            $now->copy()->subDays(180),
            $now->copy()->subDays(90),
        ])->count();
        $bucketOld = Audit::where('created_at', '<', $now->copy()->subDays(180))->count();

        // Deletion-preview counts for the canonical Clear-panel
        // thresholds. Pre-computed here so the frontend can switch
        // the dropdown without re-hitting the network.
        $previewThresholds = [30, 60, 90, 180, 365];
        $deletionPreview = [];
        foreach ($previewThresholds as $days) {
            $deletionPreview[(string) $days] = Audit::where(
                'created_at',
                '<',
                $now->copy()->subDays($days)
            )->count();
        }

        return response()->json([
            'total_records' => $total,
            'size_bytes'    => $sizeBytes,
            'oldest_entry'  => $oldest,
            'newest_entry'  => $newest,
            'age_distribution' => [
                ['key' => 'last_30',   'label' => 'Last 30 days',        'count' => $bucket30],
                ['key' => '30_90',     'label' => '30-90 days',          'count' => $bucket90],
                ['key' => '90_180',    'label' => '90-180 days',         'count' => $bucket180],
                ['key' => 'older_180', 'label' => 'Older than 180 days', 'count' => $bucketOld],
            ],
            'deletion_preview' => $deletionPreview,
        ]);
    }

    /**
     * Permanently delete all audit rows older than `older_than_days`.
     * Destructive — the frontend gates this behind a confirmation
     * dialog, but admin-role enforcement happens here regardless.
     */
    public function clearOldLogs(Request $request): JsonResponse
    {
        if (($request->user()->role->name ?? null) !== 'admin') {
            abort(403);
        }

        $data = $request->validate([
            // 1 day floor protects against a fat-finger threshold that
            // would wipe everything. 10-year ceiling is a sanity bound.
            'older_than_days' => 'required|integer|min:1|max:3650',
        ]);

        $cutoff = now()->subDays((int) $data['older_than_days']);
        $count  = Audit::where('created_at', '<', $cutoff)->count();
        Audit::where('created_at', '<', $cutoff)->delete();

        return response()->json([
            'deleted' => $count,
            'cutoff'  => $cutoff->toISOString(),
        ]);
    }

    /**
     * Stream audit rows out as CSV or JSON. Streamed (not buffered)
     * so a large export doesn't OOM the PHP worker on a 100K-row
     * table — chunkById walks the table in 500-row pages.
     */
    public function exportLogs(Request $request)
    {
        if (($request->user()->role->name ?? null) !== 'admin') {
            abort(403);
        }

        $data = $request->validate([
            'from'   => 'nullable|date',
            'to'     => 'nullable|date',
            'format' => 'required|in:csv,json',
            // The same filters as the list (see applyFilters), so the file holds what the page showed.
            'category'     => 'nullable|string|max:200',
            'event'        => 'nullable|string|max:64',
            'source'       => 'nullable|string|max:64',
            'client'       => 'nullable|string|max:16',
            'platform'     => 'nullable|string|max:16',
            'user_id'      => 'nullable|integer',
            'role'         => 'nullable|string|max:32',
            'subject_id'   => 'nullable|integer',
            'subject_type' => 'nullable|string|max:191',
            'search'       => 'nullable|string|max:200',
        ]);

        $query = Audit::query()->orderBy('id');
        $this->applyFilters($query, $request);

        $stamp    = now()->format('Ymd-His');
        $reassigned = ($data['event'] ?? null) === InquiryReassignmentService::AUDIT_EVENT;
        $filename = ($reassigned ? 'reassigned-inquiries' : 'activity-logs')."-{$stamp}.{$data['format']}";

        // CSV columns mirror the shape the activity-logs page already
        // surfaces. JSON dump includes the full row including
        // old_values/new_values so a forensic export keeps the diff.
        $csvColumns = [
            'id', 'created_at', 'category', 'event', 'source',
            'client', 'device_platform',
            'user_id', 'user_role', 'user_name',
            'auditable_type', 'auditable_id', 'subject_label',
            'description', 'ip_address', 'url',
        ];

        // Filtered to hand-overs of inquiries: who did it, from which agent to which, why and from where, one row each.
        if ($data['format'] === 'csv' && $reassigned) {
            return new StreamedResponse(function () use ($query) {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, ['id', 'when_manila', 'reassigned_by', 'role', 'from_agent', 'to_agent', 'listing', 'reasons', 'bulk_batch', 'conversation_id', 'ip_address', 'browser']);
                $query->chunkById(500, function ($chunk) use ($handle) {
                    // Rows from before the names were kept as values: look the agents up, once for the whole chunk.
                    $ids = $chunk->flatMap(fn ($r) => [(int) ($r->old_values['agent_user_id'] ?? 0), (int) ($r->new_values['agent_user_id'] ?? 0)])->filter()->unique()->all();
                    $names = $ids === [] ? collect() : User::query()->whereIn('id', $ids)->pluck('name', 'id');

                    foreach ($chunk as $row) {
                        $old = (array) $row->old_values;
                        $new = (array) $row->new_values;
                        $batch = $new['batch'] ?? null;

                        fputcsv($handle, [
                            $row->id,
                            $row->created_at?->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s'),
                            $row->user_name,
                            $row->user_role,
                            $old['agent'] ?? $names[(int) ($old['agent_user_id'] ?? 0)] ?? '',
                            $new['agent'] ?? $names[(int) ($new['agent_user_id'] ?? 0)] ?? '',
                            $new['listing'] ?? $row->subject_label,
                            $new['reasons'] ?? '',
                            $batch === null ? '' : InquiryReassignmentService::batchCode((string) $batch),
                            $row->auditable_id,
                            $row->ip_address,
                            $row->user_agent,
                        ]);
                    }
                });
                fclose($handle);
            }, 200, [
                'Content-Type'        => 'text/csv; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ]);
        }

        if ($data['format'] === 'csv') {
            return new StreamedResponse(function () use ($query, $csvColumns) {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, $csvColumns);
                $query->chunkById(500, function ($chunk) use ($handle, $csvColumns) {
                    foreach ($chunk as $row) {
                        $line = [];
                        foreach ($csvColumns as $col) {
                            $val = $row->{$col};
                            $line[] = is_scalar($val) || $val === null ? (string) $val : json_encode($val);
                        }
                        fputcsv($handle, $line);
                    }
                });
                fclose($handle);
            }, 200, [
                'Content-Type'        => 'text/csv; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ]);
        }

        // JSON path — also streamed so a large export doesn't buffer
        // the whole result set in PHP memory.
        return new StreamedResponse(function () use ($query) {
            echo '[';
            $first = true;
            $query->chunkById(500, function ($chunk) use (&$first) {
                foreach ($chunk as $row) {
                    if (!$first) echo ',';
                    echo json_encode($row->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    $first = false;
                }
            });
            echo ']';
        }, 200, [
            'Content-Type'        => 'application/json; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
