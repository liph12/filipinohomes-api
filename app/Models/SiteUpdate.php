<?php

namespace App\Models;

use App\Auditing\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * One "What's new" entry: what changed, where to find it, what the reader needs to do.
 *
 * Deliberately NOT named Update or Announcement: Announcement is the mobile app's push broadcast and NatconAnnouncement
 * is the convention's landing page (the same-name-one-namespace-away trap). This is the website's own notes.
 *
 * `audience` says who it applies to: agent, team_leader, secretary (regional), team_secretary. Updates are for the people who USE the dashboard;
 * admins write and publish them and do not receive them (the user's call, 2026-12-14). A draft, an archived entry and one with a publish time in the future
 * are not visible to anyone but admins: always ask through scopeVisibleTo(), never by hand.
 *
 * The slug is minted once from the title and never rewritten, so a link that was shared keeps working.
 */
class SiteUpdate extends Model implements Auditable
{
    use LogsActivity;
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_ARCHIVED];

    public const KINDS = ['new', 'improved', 'fixed'];

    public const AREAS = ['listings', 'inquiries', 'agents_teams', 'analytics', 'events', 'ai_tools', 'account', 'system'];

    public const AUDIENCES = ['agent', 'team_leader', 'secretary', 'team_secretary'];

    /** An update counts as unread, and a "New" tag shows, only for this long after it was published. */
    public const UNREAD_DAYS = 90;

    public const NEW_TAG_DAYS = 14;

    protected $table = 'site_updates';

    protected string $auditCategory = 'updates';

    protected array $auditLabelAttributes = ['title'];

    protected $fillable = [
        'slug', 'title', 'summary', 'what_changed', 'where_to_find', 'what_to_do', 'kind', 'area', 'audience',
        'show_popup', 'is_pinned', 'status', 'published_at', 'try_path', 'feature_key', 'internal_notes',
        'import_key', 'likes_count', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'audience' => 'array',
        'show_popup' => 'boolean',
        'is_pinned' => 'boolean',
        'published_at' => 'datetime',
        'likes_count' => 'integer',
    ];

    protected static function booted(): void
    {
        // Once, from the title, uniqued: an edited title never changes a link that is already out there.
        static::creating(function (SiteUpdate $update) {
            if ($update->slug) {
                return;
            }
            $base = Str::slug((string) $update->title) ?: 'update-'.Str::lower(Str::random(6));
            $slug = $base;
            $n = 2;
            while (static::withTrashed()->where('slug', $slug)->exists()) {
                $slug = $base.'-'.$n++;
            }
            $update->slug = $slug;
        });
    }

    public function images(): HasMany
    {
        return $this->hasMany(SiteUpdateImage::class, 'site_update_id')->orderBy('sort_order')->orderBy('id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(SiteUpdateReceipt::class, 'site_update_id');
    }

    /** Published, and its time has come. */
    public function scopeLive(Builder $query): Builder
    {
        // Qualified: the reader's queries join the receipts table.
        return $query->where('site_updates.status', self::STATUS_PUBLISHED)
            ->whereNotNull('site_updates.published_at')
            ->where('site_updates.published_at', '<=', now());
    }

    /**
     * What a reader who holds these audience keys (see SiteUpdateAudience::keysFor) may see. An empty list sees nothing.
     *
     * @param  list<string>  $keys
     */
    public function scopeVisibleTo(Builder $query, array $keys): Builder
    {
        $query->live();

        $keys = array_values(array_intersect($keys, self::AUDIENCES));
        if ($keys === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $w) use ($keys) {
            foreach ($keys as $key) {
                $w->orWhereJsonContains('site_updates.audience', $key);
            }
        });
    }

    /** The audience keys, cleaned of anything unknown, in the order the editor lists them. */
    public static function cleanAudience(mixed $audience): array
    {
        return array_values(array_intersect(self::AUDIENCES, array_map('strval', (array) $audience)));
    }
}
