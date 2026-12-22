<?php

namespace App\Http\Resources;

use App\Support\AvatarUrl;
use App\Support\OfficeRegionMap;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

class AgentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->user;

        // last_login_at / login_count: prefer eager-loaded aggregates
        // (withCount + withMax on the user relation) to avoid an N+1 — list
        // endpoints add them so they pay zero extra queries. Single-agent
        // endpoints that don't load them fall back to a direct query.
        $userAttrs = $user ? $user->getAttributes() : [];
        $lastLoginAt = array_key_exists('login_logs_max_logged_in_at', $userAttrs)
            ? ($userAttrs['login_logs_max_logged_in_at']
                ? Carbon::parse($userAttrs['login_logs_max_logged_in_at'])->toISOString()
                : null)
            : optional($user?->loginLogs()->latest('logged_in_at')->first())->logged_in_at?->toISOString();
        $loginCount = array_key_exists('login_logs_count', $userAttrs)
            ? (int) $userAttrs['login_logs_count']
            : ($user?->loginLogs()->count() ?? 0);

        // Agent avatar first, the user's when that is blank. `avatar` is an
        // array cast, so `??` alone let `[]` / `[""]` through and the
        // frontend never reached the user fallback (blank tiles on the
        // admin audit page).
        $avatar = AvatarUrl::clean(self::firstNonBlank($this->avatar) ?? $user?->avatar);

        return [
            'id' => $this->id,
            'status' => $this->status ?? 'active',
            'deleted_at' => $this->deleted_at,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'last_name' => $this->last_name,
            'suffix' => $this->suffix,
            'full_name' => collect([$this->first_name, $this->middle_name, $this->last_name])
                ->filter()
                ->join(' ')
                             ?: $user?->name
                             ?: 'Guest User',
            'avatar' => $avatar,
            // Where the face is in that photo, so the cards can show head and shoulders: {x, y, w, ar}, or null.
            'avatar_focus' => self::focusFor($this->avatar_focus, $avatar),
            'email' => $user?->email,
            'lr_email' => $this->lr_email,
            'birthdate' => $this->birthdate,
            'gender' => $this->gender,
            // FH office region (drives Secretary scoping). region_label is the
            // human form; lr_state is the raw LR state it was derived from.
            'region' => $this->region,
            'region_label' => $this->region ? OfficeRegionMap::label($this->region) : null,
            // A secretary's full coverage (Leuterio Realty region + admin-added ones); empty for everyone else.
            'regions' => $user?->role?->name === 'secretary'
                ? \App\Support\SecretaryRegions::describe($this->region, \App\Support\SecretaryRegions::extrasFor((int) $user->id))
                : [],
            'lr_state' => $this->lr_state,
            'mobile_no' => $this->mobile_no ?? $user?->mobile_no,
            'whats_app_no' => $this->whats_app_no,
            'address' => $this->address,
            'socials' => $this->socials,
            'bio' => $this->bio,
            'geo_location' => $this->geo_location,
            // Last save through the profile form; null = never. The dashboard's
            // profile reminder reads this (not updated_at, which other jobs bump).
            'profile_updated_at' => $this->profile_updated_at?->toISOString(),
            'member_since' => $this->member_since,
            // Fallback for member_since when the LR import left it blank.
            'created_at' => $this->created_at,
            'listings_count' => $this->listings_count ?? 0,
            'public_listings_count' => $this->public_listings_count ?? 0,
            'private_listings_count' => $this->private_listings_count ?? 0,
            'sold_count' => $this->sold_count ?? 0,
            'rented_count' => $this->rented_count ?? 0,
            'leased_count' => $this->leased_count ?? 0,
            // Total price of every SOLD listing, public and private — the
            // agent-website "Sales Volume" stat (see AgentController::show).
            'sold_value' => (float) ($this->sold_value ?? 0),
            'ongoing_inquiries_count' => $this->ongoing_inquiries_count ?? 0,
            'closed_inquiries_count' => $this->closed_inquiries_count ?? 0,
            // Every conversation ever aimed at the agent (any status) — the
            // denominator for "responded X of Y inquiries" displays.
            'total_inquiries_count' => $this->total_inquiries_count ?? 0,
            'listings_in_range_count' => (int) ($this->listings_in_range_count ?? 0),
            'team' => $this->whenLoaded('teamMembers', function () {
                $tm = $this->teamMembers->first();
                if (! $tm || ! $tm->team) {
                    return null;
                }

                return [
                    'id' => $tm->team->id,
                    'name' => $tm->team->name,
                    // Surfaced in Agents Management so admins can spot team
                    // leaders (and know who to contact about idle agents).
                    'is_leader' => (bool) ($tm->is_leader ?? false),
                ];
            }),
            'median_first_response_seconds' => $this->median_first_response_seconds,
            'within_1h_response_pct' => $this->within_1h_response_pct !== null
                ? (float) $this->within_1h_response_pct
                : null,
            'unanswered_response_pct' => $this->unanswered_response_pct !== null
                ? (float) $this->unanswered_response_pct
                : null,
            'response_sample_size' => $this->response_sample_size,
            'response_metrics_window_days' => $this->response_metrics_window_days,
            // Rolled up by AgentRatingRollupService whenever an
            // agent_reviews row changes. avg_rating is null when the
            // agent has no visible reviews; total_reviews is always an
            // int (0 when none).
            'avg_rating' => $this->avg_rating !== null ? (float) $this->avg_rating : null,
            'total_reviews' => (int) ($this->total_reviews ?? 0),
            'page_slug' => $this->pageBuilder?->slug,
            'last_login_at' => $lastLoginAt,
            // Public presence signal. Bumped every 60s by the
            // frontend session-ping heartbeat; surfaces decide
            // "online" by comparing against a 5-minute threshold.
            'last_online_at' => $user?->last_online_at?->toISOString(),
            'login_count' => $loginCount,
            'user' => new UserResource($user),
            'listings' => AgentListingResource::collection($this->whenLoaded('listings')),
            'listings_pagination' => $this->when(
                $this->relationLoaded('listings') && $this->listings instanceof LengthAwarePaginator,
                function () {
                    $paginator = $this->listings;

                    return [
                        'links' => [
                            'first' => $paginator->url(1),
                            'last' => $paginator->url($paginator->lastPage()),
                            'prev' => $paginator->previousPageUrl(),
                            'next' => $paginator->nextPageUrl(),
                        ],
                        'meta' => [
                            'current_page' => $paginator->currentPage(),
                            'from' => $paginator->firstItem(),
                            'last_page' => $paginator->lastPage(),
                            'per_page' => $paginator->perPage(),
                            'to' => $paginator->lastItem(),
                            'total' => $paginator->total(),
                        ],
                    ];
                }
            ),
        ];
    }

    /**
     * The stored face position (agents.avatar_focus, filled by agents:import-avatar-focus), but only while it was
     * measured on the photo being emitted: `src` must equal its URL (the first one, when the avatar is a list). A
     * new photo therefore drops the old position by itself, whichever path saved it. Null when there is none, when
     * the photo changed, or when a value is out of range.
     *
     * @return array{x: float, y: float, w: float, ar: float}|null
     */
    public static function focusFor(mixed $focus, mixed $avatar): ?array
    {
        $url = is_array($avatar) ? ($avatar[0] ?? null) : $avatar;
        if (! is_array($focus) || ! is_string($url) || $url === '' || ($focus['src'] ?? null) !== $url) {
            return null;
        }

        $out = [];
        foreach (['x', 'y', 'w', 'ar'] as $key) {
            $value = $focus[$key] ?? null;
            if (! is_numeric($value)) {
                return null;
            }
            $out[$key] = round((float) $value, 4);
        }
        $inside = fn (float $v) => $v > 0 && $v < 1;
        if (! $inside($out['x']) || ! $inside($out['y']) || ! $inside($out['w']) || $out['ar'] < 0.2 || $out['ar'] > 5) {
            return null;
        }

        return $out;
    }

    /**
     * The stored avatar (array cast — or a bare string on legacy rows) with
     * blank entries dropped; null when nothing usable is left, so callers can
     * `??` to the user's avatar. Keeps the array shape the frontend expects.
     */
    public static function firstNonBlank(mixed $value): mixed
    {
        if (is_array($value)) {
            $kept = array_values(array_filter($value, static fn ($v) => is_string($v) && trim($v) !== ''));

            return $kept === [] ? null : $kept;
        }

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
