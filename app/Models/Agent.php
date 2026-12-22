<?php

namespace App\Models;

use App\Auditing\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Contracts\Auditable;

class Agent extends Model implements Auditable
{
    use HasFactory, SoftDeletes;
    use LogsActivity;

    /**
     * Every value agents.status can hold, in the enum's order. The column is a
     * MySQL enum altered by raw SQL, so AgentStatusesTest checks this against
     * the latest enum migration — change both together.
     */
    public const STATUSES = ['active', 'inactive', 'resigned', 'deactivated', 'terminated'];

    /**
     * The statuses whose PUBLIC listings stay on the website: an active agent's, and a deactivated one's (away too
     * long: the 45-day sweep, agents:deactivate-dormant). A deactivated agent cannot answer, so the Designated Agent
     * takes their inquiries and the public sees Filipinohomes as the contact (Services\Inquiry\DesignatedAgent). The
     * agent themself stays off the directory, with their profile and their own website closed, as before. Inactive,
     * resigned and terminated are an admin's decision about the person and still take the listings down.
     *
     * The ONE definition of the agent half of "publicly listed": Listing::scopePubliclyListed() and every query that
     * writes the same rule out on a join (the sitemap, the SEO counts, the price guide, the AI's listing search) read it
     * from here, so they cannot drift.
     */
    public const LISTING_STATUSES = ['active', 'deactivated'];

    /** Whether this agent's public listings are on the website (see LISTING_STATUSES); never for a deleted agent. */
    public function listsPublicly(): bool
    {
        return ! $this->trashed() && in_array($this->status, self::LISTING_STATUSES, true);
    }

    /** The same rule for a raw SQL string, on the given column: "a.status IN ('active','deactivated')". */
    public static function listingStatusSql(string $column): string
    {
        return $column." IN ('".implode("','", self::LISTING_STATUSES)."')";
    }

    /**
     * Audit sources that mean "an admin set this agent's status". The LR sync
     * and the dormancy-lockout repair treat a later admin decision as final, so
     * accepting a reactivation request has to count the same as the dropdown.
     */
    public const ADMIN_STATUS_SOURCES = ['admin_status_dropdown', 'reactivation_approval'];

    protected string $auditCategory = 'agents';

    protected array $auditLabelAttributes = ['first_name', 'last_name'];

    protected $fillable = [
        'first_name',
        'middle_name',
        'suffix',
        'last_name',
        'mobile_no',
        'whats_app_no',
        'address',
        'socials',
        'bio',
        'avatar',
        'geo_location',
        // Last save through the profile-edit form (not updated_at — see the
        // 2026_09_09 migration). Drives the dashboard's profile reminder.
        'profile_updated_at',
        'member_since',
        'user_id',
        'status',
        'lr_email',
        'birthdate',
        // When we last ASKED Leuterio Realty for this agent's birthday (see
        // birthdays:backfill-birthdates) — distinct from having one, because
        // "LR doesn't know" has to stop the next run re-asking forever.
        'birthdate_checked_at',
        'gender',
        'region',
        'lr_state',
    ];

    /**
     * The LR sync's bookkeeping (agents:sync-lr-status). Never serialised:
     * FullListingController::show returns the whole agent to any agent or
     * admin, and LR's view of who is employed is nobody else's business.
     */
    protected $hidden = [
        'lr_employment_lookup',
        'lr_employment_status',
        'lr_employment_checked_at',
        'lr_employment_changed_at',
        // The team LR has the agent on, and whether an admin set their FH team
        // by hand (LrTeamReconciler). Bookkeeping, like the four above.
        'lr_team_id',
        'lr_team_name',
        'lr_is_leader',
        'lr_team_changed_at',
        'team_admin_set_at',
    ];

    protected $casts = [
        'socials' => 'array',
        'avatar' => 'array',
        // {x, y, w, ar, src}: where the face is in the photo (agents:import-avatar-focus); AgentResource emits it
        // only while `src` is still the agent's photo.
        'avatar_focus' => 'array',
        'geo_location' => 'array',
        'profile_updated_at' => 'datetime',
        'birthdate' => 'date',
        'birthdate_checked_at' => 'datetime',
        'lr_employment_checked_at' => 'datetime',
        'lr_employment_changed_at' => 'datetime',
        'lr_is_leader' => 'boolean',
        'lr_team_changed_at' => 'datetime',
        'team_admin_set_at' => 'datetime',
        'response_metrics_updated_at' => 'datetime',
        'within_1h_response_pct' => 'float',
        'unanswered_response_pct' => 'float',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Whether a status switches the account off: anything but `active`, so a
     * status added later is blocked by default instead of silently let
     * through. No status at all (a user with no agent row) is not blocked.
     */
    public static function isBlockedStatus(?string $status): bool
    {
        return $status !== null && $status !== 'active';
    }

    /**
     * This agent is switched off (resigned, terminated, inactive, deactivated):
     * no platform access, no public listings, and nothing worth emailing.
     * Admins are never blocked — they also work as agents, and a stray status
     * on an admin's own agent row must not lock them out (same rule as
     * EnsureAgentActive).
     */
    public function isBlocked(): bool
    {
        return self::isBlockedStatus($this->status) && ! ($this->user?->isAdmin() ?? false);
    }

    public function listings()
    {
        return $this->hasMany(Listing::class, 'agent_id');
    }

    /**
     * Who may appear on the PUBLIC agent pages — the /agents directory, office
     * pages, the "N agents online" pill and the agent's own profile page:
     * every agent, plus any admin with at least one publicly-listed listing.
     *
     * Admins also work as agents, so their posted listings should put them in
     * front of clients like anyone else — but an admin with nothing posted has
     * no business in the directory, so the listing is the condition. "Posted"
     * means publicly listed (Listing::publiclyListed), so an admin whose only
     * listings are private doesn't surface with a profile reading
     * "0 listings".
     *
     * The single definition: keep every public surface on this scope (and the
     * profile page on isEligibleForPublicDirectory()) so they cannot drift.
     */
    public function scopeEligibleForPublicDirectory($query)
    {
        return $query->where(function ($q) {
            $q->whereHas('user.role', fn ($r) => $r->where('name', 'agent'))
                ->orWhere(function ($admin) {
                    $admin->whereHas('user.role', fn ($r) => $r->where('name', 'admin'))
                        ->whereHas('listings', fn ($l) => $l->publiclyListed());
                });
        });
    }

    /**
     * The Agents Management roster (Agents & Teams, `managed=1`): agents, plus
     * admins with at least one listing (public or private — staff see private
     * listings too). Admins who list properties work as agents, so they belong
     * in the roster and its search; an admin with no listings stays out.
     */
    public function scopeAgentsAndListingAdmins($query)
    {
        return $query->where(function ($q) {
            $q->whereHas('user.role', fn ($r) => $r->where('name', 'agent'))
                ->orWhere(function ($admin) {
                    $admin->whereHas('user.role', fn ($r) => $r->where('name', 'admin'))
                        ->whereHas('listings');
                });
        });
    }

    /** Instance form of scopeEligibleForPublicDirectory(), for a single agent. */
    public function isEligibleForPublicDirectory(): bool
    {
        return static::query()->whereKey($this->getKey())->eligibleForPublicDirectory()->exists();
    }

    public function pageBuilder()
    {
        return $this->hasOne(PageBuilder::class, 'agent_id');
    }

    /**
     * Whether the agent has a page of their own (the Website Builder page, /website/{slug}) that is not deleted. This is
     * what an agent needs before they can make an event: every agent already has a profile, so that cannot be the gate.
     */
    public function hasOwnPage(): bool
    {
        return $this->pageBuilder()->exists();
    }

    /**
     * Whether this agent's page is there for the public: the agent is active and not deleted, and an admin's page also
     * waits for a listing on the website (the same rule as the agents directory). The one rule behind PageBuilder::publiclyVisible().
     */
    public function pageIsPublic(): bool
    {
        if ($this->trashed() || $this->status !== 'active') {
            return false;
        }

        $ownedByAdmin = $this->loadMissing('user.role')->user?->role?->name === 'admin';

        return ! $ownedByAdmin || $this->isEligibleForPublicDirectory();
    }

    public function teamMembers()
    {
        return $this->hasMany(TeamAgent::class, 'agent_id');
    }

    public function teamLeader()
    {
        return $this->hasOne(TeamAgent::class, 'agent_id')
            ->where('is_leader', true);
    }
}
