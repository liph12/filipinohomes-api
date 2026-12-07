<?php

namespace App\Models;

use App\Auditing\LogsActivity;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\Auditable;
use Throwable;

/**
 * A company event managed from the dashboard: title, when, where, pictures.
 *
 * Deliberately NOT named Event — NatconEvent owns that word one namespace
 * away, and two same-named models one namespace apart is how the wrong one
 * gets imported (the Announcement/NatconAnnouncement lesson).
 *
 * `status` is the lifecycle: active | deleted. No SoftDeletes — a `deleted`
 * row keeps its photos' s3_keys findable (gallery convention).
 *
 * starts_at/ends_at are stored UTC and edited as wall clocks in `timezone`
 * (see the controller's parsing — the walked-deadline bug, twice).
 *
 * Each event has a PUBLIC PAGE at /events/{slug} with a registration form.
 * The slug is minted once from the title and never regenerated — links get
 * shared. `is_public` takes the page down without deleting the event;
 * `registration_open` closes the form; `capacity` (optional) caps sign-ups.
 *
 * An event runs 1 to 7 consecutive days. `starts_at` is day 1; `day_times` (one entry per day, "HH:MM" or null for
 * the same time as day 1, entry 0 always null) and `day_seats` (seats or null for `capacity`, which is the default
 * per day) say the rest. An event of one day ignores both. `ends_at` is when the last day ends, when it has an end.
 *
 * The sign-up form closes by itself ONE time for the whole event, a day after the last day starts (or at `ends_at`,
 * when that is later): acceptsRegistrations(). It is not "over": a seminar is still open to sign-ups after it has
 * started, for people who join late. isPast() is what the lists use to say it is over, and is not the gate.
 *
 * Every helper reads the columns the way they are when the migration has not run (an empty value is one day), so the
 * code and the schema can be deployed in either order. The one exception is the agent columns (`agent_id`, `placement`):
 * the public lists filter on them, so their migration is run first.
 *
 * An event made by an agent belongs to that agent (`agent_id`) and says where it is meant to appear (`placement`: the
 * agent's own page, the events page, or both). Where it really appears is worked out when a page is read, from that
 * choice, the site-wide setting and whether the agent is active and has a page (AgentEventPlacement::effective()); the
 * stored choice is never rewritten by any of those, so it comes back when they do.
 */
class CompanyEvent extends Model implements Auditable
{
    use LogsActivity;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DELETED = 'deleted';

    protected $table = 'company_events';

    protected string $auditCategory = 'company_events';

    protected array $auditLabelAttributes = ['title'];

    protected $fillable = [
        'title',
        'slug',
        'description',
        'starts_at',
        'ends_at',
        'timezone',
        'place',
        'event_days',
        'day_times',
        'day_seats',
        'video_url',
        'place_lat',
        'place_lng',
        'place_id',
        'registration_fields',
        'retired_registration_fields',
        'status',
        'is_public',
        'registration_open',
        'capacity',
        'created_by',
        'agent_id',
        'placement',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'is_public' => 'boolean',
        'registration_open' => 'boolean',
        'capacity' => 'integer',
        'event_days' => 'integer',
        'day_times' => 'array',
        'day_seats' => 'array',
        'place_lat' => 'float',
        'place_lng' => 'float',
        'registration_fields' => 'array',
        'retired_registration_fields' => 'array',
    ];

    /**
     * Where an agent's event is meant to appear (`placement`): the agent's own page only, the Filipino Homes events page
     * only, or both. A company event (no `agent_id`) has none: it is always on the events page.
     */
    public const PLACEMENT_OWN_PAGE = 'own_page';

    public const PLACEMENT_EVENTS_PAGE = 'events_page';

    public const PLACEMENT_BOTH = 'both';

    public const PLACEMENTS = [self::PLACEMENT_OWN_PAGE, self::PLACEMENT_EVENTS_PAGE, self::PLACEMENT_BOTH];

    /** The most days an event may run. */
    public const MAX_DAYS = 7;

    /** How long after the last day starts the sign-up form stays open (unless the event ends later). */
    public const REGISTRATION_GRACE_HOURS = 24;

    protected static function booted(): void
    {
        // Slug once, from the title, uniqued — and only when empty, so an
        // edited title never changes a link that is already out there.
        static::creating(function (CompanyEvent $event) {
            if ($event->slug) {
                return;
            }
            $base = Str::slug((string) $event->title) ?: 'event-'.Str::lower(Str::random(6));
            $slug = $base;
            $n = 2;
            while (static::where('slug', $slug)->exists()) {
                $slug = $base.'-'.$n++;
            }
            $event->slug = $slug;
        });
    }

    public function photos(): HasMany
    {
        return $this->hasMany(CompanyEventPhoto::class, 'company_event_id');
    }

    public function livePhotos(): HasMany
    {
        return $this->photos()
            ->where('status', CompanyEventPhoto::STATUS_ACTIVE)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(CompanyEventRegistration::class, 'company_event_id');
    }

    /**
     * The agent an event belongs to, deleted or not: an agent who is deleted keeps their events (which are then shown
     * nowhere, see AgentEventPlacement::effective()), and the dashboards still say whose they are.
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id')->withTrashed();
    }

    /** Whether an agent made it (it has a placement), as opposed to a company event made by an admin. */
    public function isAgentEvent(): bool
    {
        return $this->agent_id !== null;
    }

    /**
     * Reads, in one go, what AgentEventPlacement::effective() needs of the host of every agent event of a list: the agent,
     * their page and the user's role (an admin's page has one more condition to be public).
     */
    public function scopeWithHost(Builder $query): Builder
    {
        return $query->with(['agent' => fn ($agent) => $agent->with(['pageBuilder', 'user.role'])]);
    }

    /**
     * The events the Filipino Homes events page lists, whatever else is true of them: the company's, and the events of an
     * ACTIVE agent that are placed there. Under the setting `own_page` every agent event is on its agent's page only, so
     * none is listed (the stored placements are kept, and count again when agents may choose).
     */
    public function scopeOnEventsPage(Builder $query, string $mode): Builder
    {
        if ($mode !== 'choose') {
            return $query->whereNull('agent_id');
        }

        return $query->where(function (Builder $q): void {
            $q->whereNull('agent_id')->orWhere(function (Builder $agent): void {
                $agent->whereIn('placement', [self::PLACEMENT_EVENTS_PAGE, self::PLACEMENT_BOTH])
                    ->whereIn('agent_id', Agent::query()->select('id')->where('status', 'active'));
            });
        });
    }

    /**
     * One agent's events that are placed on their own page (the caller has already checked that the page is there to be
     * seen): all of them under the setting `own_page`, and when agents may choose every one that is not placed on the events
     * page only. A placement that is empty or not one of the three counts as their own page, as AgentEventPlacement::effective()
     * reads it (the writer never leaves one, so this is the same rule said once more, held by a test).
     */
    public function scopeOnAgentPage(Builder $query, int $agentId, string $mode): Builder
    {
        $query->where('agent_id', $agentId);

        if ($mode !== 'choose') {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q->whereNull('placement')->orWhere('placement', '!=', self::PLACEMENT_EVENTS_PAGE));
    }

    /** Upcoming first among the living; the controller orders the rest. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    /** What the public site may show: live AND published. */
    public function scopePublished(Builder $query): Builder
    {
        return $query->live()->where('is_public', true);
    }

    /** How many days it runs: 1 to 7, and 1 for an event from before days existed. */
    public function dayCount(): int
    {
        return max(1, min(self::MAX_DAYS, (int) ($this->event_days ?? 1)));
    }

    /**
     * When a day starts (UTC): day 1 is `starts_at`, each next one is the next calendar day at the event's own wall
     * clock, at its `day_times` entry or, with none, the same time as day 1.
     */
    public function dayStart(int $day): ?Carbon
    {
        return $this->starts_at === null ? null : self::dayStartOf($this->starts_at, $this->zone(), (array) ($this->day_times ?? []), $day);
    }

    /**
     * The same for values that are not on a row yet (what the writer checks before it saves).
     *
     * @param  array<int, mixed>  $dayTimes
     */
    public static function dayStartOf(Carbon $firstStart, string $zone, array $dayTimes, int $day): Carbon
    {
        $local = $firstStart->clone()->setTimezone($zone);

        if ($day > 1) {
            $local = $local->addDays($day - 1);
            $time = $dayTimes[$day - 1] ?? null;

            if (is_string($time) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $parts) === 1) {
                $local = $local->setTime((int) $parts[1], (int) $parts[2], 0);
            }
        }

        return $local->utc();
    }

    /** When the last day starts: `starts_at` for an event of one day. */
    public function lastDayStart(): ?Carbon
    {
        return $this->dayStart($this->dayCount());
    }

    /** The seats of a day (1 to dayCount): its own number, else the event's; null is no limit. An event of one day has `capacity` only. */
    public function seatLimit(int $day): ?int
    {
        if ($this->dayCount() > 1) {
            $own = ((array) ($this->day_seats ?? []))[$day - 1] ?? null;

            if ($own !== null) {
                return (int) $own;
            }
        }

        return $this->capacity === null ? null : (int) $this->capacity;
    }

    /** When the sign-up form closes by itself: a day after the last day starts, or when the event ends if that is later. */
    public function registrationClosesAt(): ?Carbon
    {
        $closes = $this->lastDayStart()?->clone()->addHours(self::REGISTRATION_GRACE_HOURS);

        if ($closes === null) {
            return $this->ends_at;
        }

        return $this->ends_at !== null && $this->ends_at->greaterThan($closes) ? $this->ends_at : $closes;
    }

    /** Whether the public form takes sign-ups now: not closed by hand, and not past the automatic close. */
    public function acceptsRegistrations(): bool
    {
        $closes = $this->registrationClosesAt();

        return (bool) $this->registration_open && ($closes === null || $closes->isFuture());
    }

    /** Over once its end, or when it has none the start of its last day, is behind us. For ordering and "over" labels; not the sign-up gate. */
    public function isPast(): bool
    {
        $anchor = $this->ends_at ?? $this->lastDayStart();

        return $anchor !== null && $anchor->isPast();
    }

    /** The event's own zone; Manila when it names one PHP does not know. */
    private function zone(): string
    {
        $name = $this->timezone ?: 'Asia/Manila';

        try {
            Carbon::now($name);

            return $name;
        } catch (Throwable) {
            return 'Asia/Manila';
        }
    }
}
