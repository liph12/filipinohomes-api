<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use App\Auditing\LogsActivity;
use App\Services\Agent\AgentCachePurger;
use OwenIt\Auditing\Contracts\Auditable;
class Property extends Model implements Auditable
{
    use HasFactory;
    use SoftDeletes;
    use LogsActivity;

    protected string $auditCategory = 'listings';
    protected array $auditLabelAttributes = ['name', 'address'];

    /**
     * Property rows are only created via ListingService::createListing, in
     * the same transaction as the parent Listing — the Listing's own
     * `created` audit captures that flow. Skip `created` here to avoid
     * duplicate "created" rows for a single listing creation. Updates and
     * deletes (status changes, cascade soft-deletes) are still audited.
     */
    protected $auditEvents = ['updated', 'deleted', 'restored'];

    protected $fillable = [
        'name',
        'project_id',
        'address',
        'status',
        'status_change_date',
        'status_remark',
        // What it actually sold for, when the agent says (ListingStatusChanger). Hidden below.
        'sold_price',
        'ats_expiration_date',
        'ats_attachments',
        'ats_remarks',
        'agent_ats_remarks',
        'ats_status',
        'reviewed_by',
        'photos',
        'amenities',
        'description',
        'address_id',
        'geo_coordinates',
        'is_project',
        'property_attribute_id',
        'furnishing_id',
        'turnover_status',
        'updated_at',
        'created_at',
        'photos_variants_generated_at',
    ];

    /**
     * A closing price is between the agent and the company. No resource lists it; this keeps it out too if a
     * Property is ever serialized whole.
     */
    protected $hidden = ['sold_price'];

    protected $casts = [
        'photos'     => 'array',
        'amenities'  => 'array',
        'geo_coordinates'  => 'array',
        'ats_attachments'  => 'array',
        'ats_remarks'       => 'string',
        'agent_ats_remarks' => 'string',
        'is_project' => 'boolean',
        'project_id' => 'integer',
        'status_change_date' => 'date',
        'ats_expiration_date' => 'date',
        'reviewed_by' => 'integer',
        'photos_variants_generated_at' => 'datetime',
    ];

    public function propertyAttribute()
    {
        return $this->belongsTo(PropertyAttribute::class, 'property_attribute_id');
    }

    public function furnishing()
    {
        return $this->belongsTo(Furnishing::class, 'furnishing_id');
    }

    public function project()
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * Where Pre-selling / RFO (turnover_status) applies, by type → subtype names.
     * '*' = every subtype. Land is left out: "Ready for occupancy" doesn't fit a
     * lot. Keep in sync with TURNOVER_SUBTYPES in the frontend (types/Listing.ts).
     */
    public const TURNOVER_SUBTYPES = [
        'condominium' => '*',
        'house' => ['townhouse', 'house and lot', 'apartment'],
        'commercial' => ['office', 'space'],
    ];

    public static function allowsTurnover(?int $propertyAttributeId): bool
    {
        if (! $propertyAttributeId) {
            return false;
        }
        $subtype = PropertySubtype::with('type:id,name')
            ->whereKey(PropertyAttribute::whereKey($propertyAttributeId)->value('property_subtype_id'))
            ->first(['id', 'name', 'property_type_id']);
        $allowed = self::TURNOVER_SUBTYPES[strtolower((string) $subtype?->type?->name)] ?? null;

        return $allowed === '*'
            || (is_array($allowed) && in_array(strtolower((string) $subtype?->name), $allowed, true));
    }

    protected static function booted()
    {
        // Clear the stale variant flag when photos change (see Listing).
        static::updating(function ($model) {
            if ($model->isDirty('photos')) {
                $model->photos_variants_generated_at = null;
            }
        });

        static::saving(function ($model) {
            if (!empty($model->ats_expiration_date) && \Illuminate\Support\Carbon::parse($model->ats_expiration_date)->isPast()) {
                $model->ats_status = 'expired';
            }

            // Pre-selling / RFO only where it applies (see TURNOVER_SUBTYPES).
            if ($model->turnover_status !== null && ! self::allowsTurnover($model->property_attribute_id)) {
                $model->turnover_status = null;
            }
        });

        // Auto-expire when a property is retrieved and ATS is due
        static::retrieved(function ($model) {
            try {
                if (!empty($model->ats_expiration_date)
                    && $model->ats_status !== 'expired'
                    && \Illuminate\Support\Carbon::parse($model->ats_expiration_date)->isPast()) {
                    // Avoid touching updated_at noisily
                    $originalTimestamps = $model->timestamps;
                    $model->timestamps = false;
                    $model->forceFill(['ats_status' => 'expired'])->saveQuietly();
                    $model->timestamps = $originalTimestamps;
                }
            } catch (\Throwable $e) {
                // Best-effort safeguard; do not block requests on failure
            }
        });

        static::creating(function ($model) {
            if (Auth::check()) {
                $model->created_by = Auth::id();
                $model->updated_by = Auth::id();
            }
        });

        static::updating(function ($model) {
            if (Auth::check()) {
                $model->updated_by = Auth::id();
            }
        });

        static::deleting(function ($model) {
            $usesSoftDeletes = in_array(SoftDeletes::class, class_uses($model) ?: []);
            if ($usesSoftDeletes && Auth::check()) {
                $model->deleted_by = Auth::id();
                $model->save();
            }
        });

        // AgentCard shows the property's status/photo indirectly through its
        // listings (a listing's own `updated` hook only fires on the Listing
        // row itself, not when the underlying Property changes) — a status
        // flip (e.g. sold/rented via ListingController@updateStatus, which
        // writes `properties` not `listings`) or a photo change needs an
        // explicit purge here for every listing built on this property.
        static::updated(function ($model) {
            if ($model->wasChanged(['status', 'photos'])) {
                $agentIds = $model->listings()->withTrashed()->pluck('agent_id');
                foreach ($agentIds->unique()->filter() as $agentId) {
                    app(AgentCachePurger::class)->purgeAgent((int) $agentId);
                }
            }
        });
    }

    /**
     * With the name and slug of the project this property is linked to (properties.project_id), as two columns of
     * the property itself: project_name and project_slug. For a list of cards, which shows the project's name and
     * links to it and has no use for the whole project. A removed project is not named. One query, no extra rows.
     */
    public function scopeWithProjectLabel($query)
    {
        return $query->withAggregate('project', 'name')->withAggregate('project', 'slug');
    }

    /**
     * A VALID Authority to Sell, the one definition: a file is on record
     * (has_ats_files — the status alone says nothing, every property starts
     * as "approve"), an admin approved it, and its expiry date has not come.
     * The date itself already counts as expired, the same rule as the saving /
     * retrieved hooks above and listings:review-expired-ats, so the date is
     * checked here directly: the "expired" status flip is lazy and may not
     * have been written yet.
     */
    public function scopeWithValidAts($query)
    {
        $today = \Illuminate\Support\Carbon::today()->toDateString();

        return $query
            ->where($query->qualifyColumn('has_ats_files'), 1)
            ->where($query->qualifyColumn('ats_status'), 'approve')
            ->where(fn ($q) => $q->whereNull($q->qualifyColumn('ats_expiration_date'))
                ->orWhereDate($q->qualifyColumn('ats_expiration_date'), '>', $today));
    }

    /** The same rule as scopeWithValidAts(), for a property already loaded with those columns. */
    public function hasValidAts(): bool
    {
        if (! (bool) $this->has_ats_files || $this->ats_status !== 'approve') {
            return false;
        }

        return empty($this->ats_expiration_date)
            || \Illuminate\Support\Carbon::parse($this->ats_expiration_date)->startOfDay()->gt(\Illuminate\Support\Carbon::today());
    }

    /** How far ahead the "Expiring soon" ATS filter looks (My Listings, All Listings). */
    public const ATS_EXPIRING_DAYS = 30;

    /**
     * Whether the generated has_ats_files column is there. It has been for months, so this is a guard for the lists'
     * two new ATS counts: a database that does not have it counts them as 0 instead of failing the whole page.
     */
    public static function hasAtsFilesColumn(): bool
    {
        // Remembered for this application instance (one request), not for the process: the answer must follow the
        // database it is asked about.
        $key = 'properties.has_ats_files';

        if (! app()->bound($key)) {
            app()->instance($key, \Illuminate\Support\Facades\Schema::hasColumn('properties', 'has_ats_files'));
        }

        return (bool) app($key);
    }

    /** A valid Authority to Sell that runs out within $days: the "Expiring in 30 days" filter. */
    public function scopeAtsExpiringWithin($query, int $days = self::ATS_EXPIRING_DAYS)
    {
        $until = \Illuminate\Support\Carbon::today()->addDays($days)->toDateString();

        return $query->withValidAts()
            ->whereNotNull($query->qualifyColumn('ats_expiration_date'))
            ->whereDate($query->qualifyColumn('ats_expiration_date'), '<=', $until);
    }

    /** No Authority to Sell file on record, whatever the status says: the "No ATS on file" filter. */
    public function scopeWithoutAtsFile($query)
    {
        return $query->where(fn ($q) => $q->where($q->qualifyColumn('has_ats_files'), 0)
            ->orWhereNull($q->qualifyColumn('has_ats_files')));
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function deleter()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function barangay()
    {
        return $this->belongsTo(Barangay::class, 'address_id');
    }

    public function nearbyFacility()
    {
        return $this->hasOne(NearbyFacility::class, 'property_id');
    }

    public function publicListing()
    {
        return $this->hasOne(Listing::class, 'property_id')->publiclyListed();
    }

    public function listings()
    {
        return $this->hasMany(Listing::class, 'property_id');
    }
}
