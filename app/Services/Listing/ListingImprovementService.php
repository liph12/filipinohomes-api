<?php

namespace App\Services\Listing;

use App\Models\Listing;
use App\Support\PhilippinePin;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Needs improvement": the listings a buyer can see today that fall short on quality or on SEO, worked out from
 * the listing's own data. Nobody has to edit or audit a listing for it to appear, and a listing leaves the list
 * by itself once it is fixed (every answer is read live, nothing is stored).
 *
 * What is checked is a listing the public is shown: public, its property still active (not sold or rented), its
 * agent active, and not flagged (a flagged listing is already with its agent through the audit).
 *
 * The thresholds are the ones the product already uses, never new ones: five photos, a 120-character
 * description, a pin inside the Philippines and a 10 sqm area (ListingQualityService), a price the site can show
 * (ListingPriceRules), and a title of 5 to 18 words (the title scorer in ListingCommandService).
 *
 * A listing is only ever listed for something the create/edit form asks of it (the website's validateStep and
 * its attributes step), so nothing here can be a thing the agent has no field to fix:
 *   - five photos and a featured photo, for every listing;
 *   - an area, in the field the form shows for that type: floor area for a condo or a house, lot area for
 *     land, either of the two for commercial;
 *   - bedrooms, bathrooms and parking are NOT checked. The form asks for bedrooms only on a house and on a
 *     Loft or Penthouse condo, the other condos say it in their subtype ("2 Bedrooms", "Studio"), and 0 is an
 *     answer the form accepts (some properties really have none). The column is 0 for "none" and for "never
 *     asked" alike, so a 0 is never treated as missing.
 *
 * One aggregate pass for the counts, one page for the rows; the SQL runs unchanged on MySQL and SQLite.
 */
class ListingImprovementService
{
    public const TITLE_MIN_WORDS = 5;

    public const TITLE_MAX_WORDS = 18;

    public const QUALITY = 'quality';

    public const SEO = 'seo';

    /**
     * Every reason a listing can be listed for. `ai` marks the ones a suggested title or description can fix;
     * the rest need the agent (photos, the pin, the numbers, the ATS).
     */
    public const REASONS = [
        'few_photos' => ['label' => 'Fewer than 5 photos', 'group' => self::QUALITY, 'ai' => false],
        'no_featured_photo' => ['label' => 'No featured photo', 'group' => self::QUALITY, 'ai' => false],
        'short_description' => ['label' => 'Description too short', 'group' => self::QUALITY, 'ai' => true],
        'no_pin' => ['label' => 'No map pin', 'group' => self::QUALITY, 'ai' => false],
        'no_floor_area' => ['label' => 'No floor area', 'group' => self::QUALITY, 'ai' => false],
        'no_lot_area' => ['label' => 'No lot area', 'group' => self::QUALITY, 'ai' => false],
        'price' => ['label' => 'Price cannot be shown', 'group' => self::QUALITY, 'ai' => false],
        'no_location' => ['label' => 'No city or barangay', 'group' => self::QUALITY, 'ai' => false],
        'ats_expired' => ['label' => 'ATS expired', 'group' => self::QUALITY, 'ai' => false],
        'title_short' => ['label' => 'Title too short', 'group' => self::SEO, 'ai' => true],
        'title_long' => ['label' => 'Title too long', 'group' => self::SEO, 'ai' => true],
        'title_caps' => ['label' => 'Title in all capitals', 'group' => self::SEO, 'ai' => true],
        'title_no_location' => ['label' => 'Title does not name the place', 'group' => self::SEO, 'ai' => true],
        'duplicate_title' => ['label' => 'Same title as another listing', 'group' => self::SEO, 'ai' => true],
        'duplicate_description' => ['label' => 'Same description as another listing', 'group' => self::SEO, 'ai' => true],
    ];

    /**
     * The counts and one page of listings.
     *
     * @param  array{agent_ids?: list<int>|null, region?: string|null}  $scope  whose listings (neither = everyone's)
     * @param  array{reason?: string, group?: string, agent?: string, q?: string, page?: int, per_page?: int}  $filters
     * @return array<string, mixed>
     */
    public function list(array $scope, array $filters = []): array
    {
        $reasons = $this->reasonSql();
        $any = '('.implode(' OR ', $reasons).')';

        $reason = (string) ($filters['reason'] ?? '');
        $reason = isset(self::REASONS[$reason]) ? $reason : '';
        $group = (string) ($filters['group'] ?? '');
        $group = in_array($group, [self::QUALITY, self::SEO], true) ? $group : '';
        $agent = trim((string) ($filters['agent'] ?? ''));
        $q = trim((string) ($filters['q'] ?? ''));
        $perPage = max(5, min(100, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $sum = fn (string $sql, string $as) => "SUM(CASE WHEN {$sql} THEN 1 ELSE 0 END) as {$as}";
        $selects = ['COUNT(*) as checked', $sum($any, 'affected')];
        foreach ([self::QUALITY, self::SEO] as $g) {
            $selects[] = $sum($this->groupSql($reasons, $g), "group_{$g}");
        }
        foreach ($reasons as $key => $sql) {
            $selects[] = $sum($sql, "r_{$key}");
        }
        $totals = $this->base($scope)->selectRaw(implode(', ', $selects))->first();

        $list = $this->base($scope)->whereRaw($any);
        if ($reason !== '') {
            $list->whereRaw($reasons[$reason]);
        } elseif ($group !== '') {
            $list->whereRaw($this->groupSql($reasons, $group));
        }
        if ($agent !== '') {
            if (ctype_digit($agent)) {
                $list->where('agents.id', (int) $agent);
            } else {
                foreach (preg_split('/\s+/', $agent) as $word) {
                    $list->where(fn ($w) => $w->where('agents.first_name', 'like', "%{$word}%")->orWhere('agents.last_name', 'like', "%{$word}%"));
                }
            }
        }
        if ($q !== '') {
            $list->where(fn ($w) => $w->where('listings.name', 'like', "%{$q}%")->orWhere('listings.code', 'like', "%{$q}%"));
        }

        $total = (int) (clone $list)->count();
        $flags = implode(', ', array_map(fn ($key, $sql) => "CASE WHEN {$sql} THEN 1 ELSE 0 END as f_{$key}", array_keys($reasons), $reasons));
        $count = implode(' + ', array_map(fn ($sql) => "(CASE WHEN {$sql} THEN 1 ELSE 0 END)", $reasons));

        $rows = $list->select(
            'listings.id', 'listings.name', 'listings.slug', 'listings.code', 'listings.price', 'listings.featured_photo',
            'listings.verification_status', 'listings.created_at', 'listings.agent_id',
            'categories.name as category', 'pt.name as type', 'pst.name as subtype', 'properties.address',
            'agents.first_name', 'agents.last_name',
        )
            ->selectRaw('COALESCE('.$this->jsonLength('properties.photos').', 0) as photo_count')
            ->selectRaw($this->charLength("COALESCE(properties.description, '')").' as description_chars')
            ->selectRaw($flags)
            // The listings with the most to fix first, then the newest.
            ->orderByRaw("({$count}) DESC")
            ->orderByDesc('listings.created_at')
            ->orderByDesc('listings.id')
            ->forPage($page, $perPage)
            ->get()
            ->map(function ($r) {
                $photo = is_string($r->featured_photo) ? json_decode($r->featured_photo, true) : null;

                return [
                    'id' => (int) $r->id,
                    'name' => (string) $r->name,
                    'slug' => (string) $r->slug,
                    'code' => $r->code,
                    'price' => $r->price === null ? null : (float) $r->price,
                    'photo' => is_array($photo) && is_string($photo[0] ?? null) ? $photo[0] : null,
                    'category' => (string) $r->category,
                    'type' => (string) $r->type,
                    'subtype' => (string) $r->subtype,
                    'address' => (string) ($r->address ?? ''),
                    'photo_count' => (int) $r->photo_count,
                    'description_chars' => (int) $r->description_chars,
                    'verification_status' => $r->verification_status,
                    'agent' => ['id' => (int) $r->agent_id, 'name' => trim("{$r->first_name} {$r->last_name}")],
                    'reasons' => array_values(array_filter(array_keys(self::REASONS), fn ($k) => (int) $r->{"f_{$k}"} === 1)),
                    'created_at' => (string) $r->created_at,
                ];
            })
            ->all();

        $byReason = [];
        foreach (array_keys(self::REASONS) as $key) {
            $byReason[$key] = (int) ($totals->{"r_{$key}"} ?? 0);
        }

        return [
            'totals' => [
                'checked' => (int) ($totals->checked ?? 0),
                'affected' => (int) ($totals->affected ?? 0),
                'quality' => (int) ($totals->{'group_'.self::QUALITY} ?? 0),
                'seo' => (int) ($totals->{'group_'.self::SEO} ?? 0),
                'by_reason' => $byReason,
            ],
            'reasons' => array_map(
                fn ($key, $meta) => ['key' => $key] + $meta,
                array_keys(self::REASONS),
                self::REASONS,
            ),
            // The rules the checks apply, so the page can state them without copying them.
            'thresholds' => [
                'photos' => ListingQualityService::MIN_PHOTOS,
                'description_chars' => ListingQualityService::MIN_DESCRIPTION_CHARS,
                'area_sqm' => ListingQualityService::MIN_AREA_SQM,
                'title_min_words' => self::TITLE_MIN_WORDS,
                'title_max_words' => self::TITLE_MAX_WORDS,
            ],
            'listings' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'rows' => $rows],
        ];
    }

    /**
     * The reasons one listing is on the list for (empty when it is fine, or is not a listing that is checked).
     *
     * @return list<string>
     */
    public function reasonsFor(Listing $listing): array
    {
        $reasons = $this->reasonSql();
        $flags = implode(', ', array_map(fn ($key, $sql) => "CASE WHEN {$sql} THEN 1 ELSE 0 END as f_{$key}", array_keys($reasons), $reasons));
        $row = $this->base([])->where('listings.id', $listing->id)->selectRaw($flags)->first();

        if ($row === null) {
            return [];
        }

        return array_values(array_filter(array_keys(self::REASONS), fn ($k) => (int) $row->{"f_{$k}"} === 1));
    }

    /**
     * The listings that are checked, with every table a reason reads. The city is LEFT-joined so its absence
     * shows; the two "same as another listing" sets are joined in so a reason stays a plain condition.
     *
     * @param  array{agent_ids?: list<int>|null, region?: string|null}  $scope
     */
    private function base(array $scope): Builder
    {
        $title = 'LOWER(TRIM(listings.name))';

        // The same title used more than once by one agent.
        $sameTitle = $this->live('l2', 'p2', 'a2')
            ->selectRaw('l2.agent_id as agent_id, LOWER(TRIM(l2.name)) as title_key')
            ->whereRaw("TRIM(COALESCE(l2.name, '')) <> ''")
            ->groupByRaw('l2.agent_id, LOWER(TRIM(l2.name))')
            ->havingRaw('COUNT(*) > 1');

        // A real description (a short one is its own reason) that more than one listing carries.
        $sameDescription = $this->live('l3', 'p3', 'a3')
            ->selectRaw('p3.description as description_key')
            ->whereRaw($this->charLength("COALESCE(p3.description, '')").' >= '.ListingQualityService::MIN_DESCRIPTION_CHARS)
            ->groupBy('p3.description')
            ->havingRaw('COUNT(*) > 1');

        $query = $this->live('listings', 'properties', 'agents')
            ->join('categories', 'categories.id', '=', 'listings.category_id')
            ->leftJoin('property_attributes as pa', 'pa.id', '=', 'properties.property_attribute_id')
            ->leftJoin('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
            ->leftJoin('property_types as pt', 'pt.id', '=', 'pst.property_type_id')
            ->leftJoin('barangays as addr_b', 'addr_b.id', '=', 'properties.address_id')
            ->leftJoin('cities as c', 'c.id', '=', DB::raw('COALESCE(properties.geo_city_id, addr_b.city_id)'))
            ->leftJoinSub($sameTitle, 'dup_t', fn ($j) => $j->on('dup_t.agent_id', '=', 'listings.agent_id')->on('dup_t.title_key', '=', DB::raw($title)))
            ->leftJoinSub($sameDescription, 'dup_d', 'dup_d.description_key', '=', 'properties.description')
            ->where(fn ($w) => $w->whereNull('listings.verification_status')->orWhere('listings.verification_status', '!=', 'flagged'));

        if (array_key_exists('agent_ids', $scope) && $scope['agent_ids'] !== null) {
            $query->whereIn('listings.agent_id', $scope['agent_ids'] === [] ? [0] : $scope['agent_ids']);
        }
        if (! empty($scope['regions'])) {
            $query->whereIn('agents.region', $scope['regions']);
        }

        return $query;
    }

    /** A listing the public is shown: not deleted, public, its property active, its agent active. */
    private function live(string $l, string $p, string $a): Builder
    {
        return DB::table('listings'.($l === 'listings' ? '' : " as {$l}"))
            ->join('properties'.($p === 'properties' ? '' : " as {$p}"), "{$p}.id", '=', "{$l}.property_id")
            ->join('agents'.($a === 'agents' ? '' : " as {$a}"), "{$a}.id", '=', "{$l}.agent_id")
            ->whereNull("{$l}.deleted_at")
            ->whereNull("{$p}.deleted_at")
            ->whereNull("{$a}.deleted_at")
            ->where("{$a}.status", 'active')
            ->where("{$p}.status", 'active')
            ->where("{$l}.visibility", 'public');
    }

    /**
     * Each reason as a SQL condition over base()'s tables. Every one is true or false, never NULL, so NOT and
     * SUM read them the same way.
     *
     * @return array<string, string>
     */
    private function reasonSql(): array
    {
        $sqm = ListingQualityService::MIN_AREA_SQM;
        $name = "COALESCE(listings.name, '')";
        $words = "(LENGTH(TRIM({$name})) - LENGTH(REPLACE(TRIM({$name}), ' ', '')) + 1)";
        // "Cebu City" and "City of Naga" are named in a title as "Cebu" and "Naga".
        $city = "LOWER(TRIM(REPLACE(REPLACE(c.name, ' City', ''), 'City of ', '')))";
        // "Lagao (1st & 3rd)" is named in a title as "Lagao".
        $barangay = "LOWER(TRIM(CASE WHEN INSTR(addr_b.name, '(') > 1 THEN SUBSTR(addr_b.name, 1, INSTR(addr_b.name, '(') - 1) ELSE addr_b.name END))";
        $today = "'".Carbon::today()->toDateString()."'";

        $pin = '('.$this->geoLat().' BETWEEN '.PhilippinePin::SOUTH.' AND '.PhilippinePin::NORTH
            .' AND '.$this->geoLng().' BETWEEN '.PhilippinePin::WEST.' AND '.PhilippinePin::EAST.')';
        // The area field the form shows for the type, named for what is missing: floor area for a condo or a
        // house, lot area for land. Commercial needs one of the two, so it is listed (for both) only with neither.
        $noFloor = "(COALESCE(pa.floor_area, 0) < {$sqm})";
        $noLot = "(COALESCE(pa.lot_area, 0) < {$sqm})";
        $type = "COALESCE(pt.name, '')";
        // Case matters here: on MySQL a plain comparison ignores it.
        $bin = $this->isSqlite() ? '' : 'BINARY ';

        return [
            'few_photos' => '(COALESCE('.$this->jsonLength('properties.photos').', 0) < '.ListingQualityService::MIN_PHOTOS.')',
            'no_featured_photo' => '(COALESCE('.$this->jsonLength('listings.featured_photo').', 0) < 1)',
            'short_description' => '('.$this->charLength("COALESCE(properties.description, '')").' < '.ListingQualityService::MIN_DESCRIPTION_CHARS.')',
            'no_pin' => "(COALESCE({$pin}, 0) = 0)",
            'no_floor_area' => "(CASE WHEN {$type} = 'Land' THEN 0 WHEN {$type} = 'Commercial' THEN ({$noFloor} AND {$noLot}) ELSE {$noFloor} END = 1)",
            'no_lot_area' => "(CASE WHEN {$type} = 'Land' THEN {$noLot} WHEN {$type} = 'Commercial' THEN ({$noFloor} AND {$noLot}) ELSE 0 END = 1)",
            'price' => '(NOT '.$this->believablePrice().')',
            'no_location' => '(c.id IS NULL)',
            'ats_expired' => "(COALESCE(properties.has_ats_files, 0) = 1 AND (COALESCE(properties.ats_status, '') = 'expired'"
                ." OR (properties.ats_expiration_date IS NOT NULL AND properties.ats_expiration_date <= {$today})))",
            'title_short' => "({$words} < ".self::TITLE_MIN_WORDS.')',
            'title_long' => "({$words} > ".self::TITLE_MAX_WORDS.')',
            'title_caps' => "({$bin}{$name} = {$bin}UPPER({$name}) AND {$bin}{$name} <> {$bin}LOWER({$name}))",
            'title_no_location' => "(c.id IS NOT NULL AND INSTR(LOWER({$name}), {$city}) = 0"
                ." AND (addr_b.id IS NULL OR INSTR(LOWER({$name}), {$barangay}) = 0))",
            'duplicate_title' => '(dup_t.title_key IS NOT NULL)',
            'duplicate_description' => '(dup_d.description_key IS NOT NULL)',
        ];
    }

    /**
     * @param  array<string, string>  $reasons
     */
    private function groupSql(array $reasons, string $group): string
    {
        $inGroup = array_filter($reasons, fn ($key) => self::REASONS[$key]['group'] === $group, ARRAY_FILTER_USE_KEY);

        return '('.implode(' OR ', $inGroup).')';
    }

    /**
     * The site's own "can this price be shown" rule (ListingPriceRules), with its figures written into the SQL:
     * they are all numbers, and a condition with no bindings can be used in a SUM, a WHERE and an ORDER BY alike.
     */
    private function believablePrice(): string
    {
        [$sql, $bindings] = ListingPriceRules::believableSql(ListingFeedSwitch::approvedPrices());

        foreach ($bindings as $value) {
            $number = is_int($value) ? (string) $value : rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
            $sql = preg_replace('/\?/', $number, $sql, 1);
        }

        return $sql;
    }

    private function isSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    private function jsonLength(string $column): string
    {
        return $this->isSqlite() ? "json_array_length({$column})" : "JSON_LENGTH({$column})";
    }

    private function charLength(string $expression): string
    {
        return $this->isSqlite() ? "LENGTH({$expression})" : "CHAR_LENGTH({$expression})";
    }

    private function geoLat(): string
    {
        return $this->isSqlite()
            ? "CAST(json_extract(properties.geo_coordinates, '$.lat') AS REAL)"
            : "CAST(JSON_UNQUOTE(JSON_EXTRACT(properties.geo_coordinates, '$.lat')) AS DECIMAL(12,8))";
    }

    private function geoLng(): string
    {
        return $this->isSqlite()
            ? "CAST(json_extract(properties.geo_coordinates, '$.lng') AS REAL)"
            : "CAST(JSON_UNQUOTE(JSON_EXTRACT(properties.geo_coordinates, '$.lng')) AS DECIMAL(12,8))";
    }
}
