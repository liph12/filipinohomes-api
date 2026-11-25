<?php

namespace App\Services\ListingDrafts;

use App\Mcp\Support\McpUrl;
use App\Models\ListingDraft;
use Illuminate\Support\Facades\DB;

/**
 * A prepared listing as it is told: to Claude (a short summary), on a list, and to the website's create
 * form, which is given it in the shape GET /full-listing/{id} gives a real listing, so the form that edits a
 * listing can open one, with what is not known left empty (never as a 0 the agent did not give).
 */
final class DraftPresenter
{
    public static function link(ListingDraft $draft): string
    {
        return McpUrl::draft($draft->public_id);
    }

    /**
     * What Claude is told it saved: the facts, in words, without the ids.
     *
     * @return array<string, mixed>
     */
    public static function summary(ListingDraft $draft): array
    {
        $p = (array) $draft->payload;
        $place = self::place($p);
        $type = array_filter([DraftCatalog::typeName(self::int($p['property_type_id'] ?? null)), DraftCatalog::subtypeName(self::int($p['property_subtype_id'] ?? null))]);

        return array_filter([
            'title' => $p['name'] ?? null,
            'category' => DraftCatalog::categoryName(self::int($p['category_id'] ?? null)),
            'type' => $type === [] ? null : implode(' · ', $type),
            'price' => self::money($p['price'] ?? null),
            'project' => self::projectName($p),
            'location' => self::where($place),
            'street' => $p['street'] ?? null,
            'bedrooms' => $p['bedroom_count'] ?? null,
            'bathrooms' => $p['bathroom_count'] ?? null,
            'garage' => $p['garage_count'] ?? null,
            'lot_area_sqm' => $p['lot_area'] ?? null,
            'floor_area_sqm' => $p['floor_area'] ?? null,
            'furnishing' => DraftCatalog::furnishingName(self::int($p['furnishing_id'] ?? null)),
            'turnover' => $p['turnover_status'] ?? null,
            'amenities' => empty($p['amenities']) ? null : $p['amenities'],
            'ats_expires' => $p['ats_expiration_date'] ?? null,
            'description' => isset($p['description']) ? (mb_strlen((string) $p['description']) > 200 ? mb_substr((string) $p['description'], 0, 200).'…' : $p['description']) : null,
            'pasalo' => empty($p['assume']) ? null : $p['assume'],
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * One row of a list.
     *
     * @return array<string, mixed>
     */
    public static function row(ListingDraft $draft): array
    {
        $p = (array) $draft->payload;
        $type = array_filter([DraftCatalog::typeName(self::int($p['property_type_id'] ?? null)), DraftCatalog::subtypeName(self::int($p['property_subtype_id'] ?? null))]);

        return [
            'id' => $draft->public_id,
            'title' => $draft->title,
            'category' => DraftCatalog::categoryName(self::int($p['category_id'] ?? null)),
            'type' => $type === [] ? null : implode(' · ', $type),
            'price' => isset($p['price']) && is_numeric($p['price']) ? (float) $p['price'] : null,
            'location' => self::where(self::place($p)),
            'needs' => (array) (($draft->missing ?? [])['ask_the_agent'] ?? []),
            'updated_at' => $draft->updated_at?->toIso8601String(),
            'expires_at' => $draft->expires_at->toIso8601String(),
        ];
    }

    /**
     * What GET /full-listing/{id} would say about it, for the create form to open (see useEditModeLoader), and
     * what the form is told about the draft itself.
     *
     * @return array{data: array<string, mixed>, draft: array<string, mixed>}
     */
    public static function form(ListingDraft $draft): array
    {
        $p = (array) $draft->payload;
        $place = self::place($p);
        $typeId = self::int($p['property_type_id'] ?? null);
        $subtypeId = self::int($p['property_subtype_id'] ?? null);
        $projectId = self::int($p['project_id'] ?? null);
        $projectName = self::projectName($p);
        $assume = (array) ($p['assume'] ?? []);

        $address = $place['barangay'] === null ? null : [
            'id' => $place['barangay']['id'],
            'name' => $place['barangay']['name'],
            'city' => $place['city'],
            'province' => $place['province'],
        ];

        $data = [
            'id' => null,
            'category_id' => self::int($p['category_id'] ?? null),
            'name' => $p['name'] ?? '',
            'price' => $p['price'] ?? null,
            'visibility' => 'public',
            'featured_photo' => null,
            'seo_tags' => null,
            'verification_status' => null,
            'audit_notes' => null,
            'audit_checklist' => null,
            'audited_at' => null,
            'project_id' => $projectId,
            'project' => $projectId === null ? null : ['id' => $projectId, 'name' => $projectName],
            'assume_detail' => $assume === [] ? null : $assume,
            'property' => [
                'project_id' => $projectId,
                'is_project' => $projectId !== null,
                'name' => $projectName,
                'address' => self::address($place, $p['street'] ?? null),
                'description' => $p['description'] ?? null,
                'ats_expiration_date' => $p['ats_expiration_date'] ?? null,
                'geo_coordinates' => null,
                'ats_attachments' => ['photos' => [], 'documents' => []],
                'agent_ats_remarks' => null,
                'ats_remarks' => null,
                'furnishing_id' => self::int($p['furnishing_id'] ?? null),
                'turnover_status' => $p['turnover_status'] ?? null,
                'amenities' => array_values((array) ($p['amenities'] ?? [])),
                'photos' => [],
                'nearby_facility' => null,
                'address_id' => $address,
                'property_attribute' => [
                    'property_subtype_id' => $subtypeId,
                    'bedroom_count' => $p['bedroom_count'] ?? null,
                    'bathroom_count' => $p['bathroom_count'] ?? null,
                    'garage_count' => $p['garage_count'] ?? null,
                    'lot_area' => $p['lot_area'] ?? null,
                    'floor_area' => $p['floor_area'] ?? null,
                    // The type is told through the subtype (where the form reads it), and stands without one.
                    'subtype' => $typeId === null && $subtypeId === null ? null : [
                        'id' => $subtypeId,
                        'name' => DraftCatalog::subtypeName($subtypeId),
                        'type' => ['id' => $typeId, 'name' => DraftCatalog::typeName($typeId)],
                    ],
                ],
            ],
        ];

        return ['data' => $data, 'draft' => [
            'id' => $draft->public_id,
            // One whose claim lapsed is open to the agent again, and is told as such.
            'status' => $draft->hasLapsedClaim() ? ListingDraft::OPEN : $draft->status,
            'notes' => $draft->notes,
            'missing' => $draft->missing,
            'project_name' => $projectId === null ? ($p['project_name'] ?? null) : null,
            'location' => [
                'province' => $place['province'],
                'city' => $place['city'],
                'barangay' => $place['barangay'],
                'street' => $p['street'] ?? null,
            ],
            'revisions' => $draft->revisions,
            'updated_at' => $draft->updated_at?->toIso8601String(),
            'expires_at' => $draft->expires_at->toIso8601String(),
        ]];
    }

    /**
     * The place a prepared listing is at, as FH's rows: the barangay with its city and province, or the city
     * with its province, or the province.
     *
     * @param  array<string, mixed>  $payload
     * @return array{province: array{id: int, name: string, code: string|null}|null, city: array{id: int, name: string, postalcode: string|null}|null, barangay: array{id: int, name: string}|null}
     */
    public static function place(array $payload): array
    {
        $none = ['province' => null, 'city' => null, 'barangay' => null];
        $barangayId = self::int($payload['barangay_id'] ?? null);
        $cityId = self::int($payload['city_id'] ?? null);
        $provinceId = self::int($payload['province_id'] ?? null);

        if ($barangayId !== null) {
            $row = DB::table('barangays')->join('cities', 'cities.id', '=', 'barangays.city_id')->leftJoin('provinces', 'provinces.id', '=', 'cities.province_id')
                ->where('barangays.id', $barangayId)
                ->first(['barangays.id as barangay_id', 'barangays.name as barangay_name', 'cities.id as city_id', 'cities.name as city_name', 'cities.postalcode', 'provinces.id as province_id', 'provinces.name as province_name', 'provinces.code as province_code']);
        } elseif ($cityId !== null) {
            $row = DB::table('cities')->leftJoin('provinces', 'provinces.id', '=', 'cities.province_id')
                ->where('cities.id', $cityId)
                ->first(['cities.id as city_id', 'cities.name as city_name', 'cities.postalcode', 'provinces.id as province_id', 'provinces.name as province_name', 'provinces.code as province_code']);
        } elseif ($provinceId !== null) {
            $row = DB::table('provinces')->where('id', $provinceId)->first(['id as province_id', 'name as province_name', 'code as province_code']);
        } else {
            return $none;
        }

        if ($row === null) {
            return $none;
        }

        return [
            'province' => isset($row->province_id) ? ['id' => (int) $row->province_id, 'name' => (string) $row->province_name, 'code' => isset($row->province_code) ? (string) $row->province_code : null] : null,
            'city' => isset($row->city_id) ? ['id' => (int) $row->city_id, 'name' => (string) $row->city_name, 'postalcode' => isset($row->postalcode) ? (string) $row->postalcode : null] : null,
            'barangay' => isset($row->barangay_id) ? ['id' => (int) $row->barangay_id, 'name' => (string) $row->barangay_name] : null,
        ];
    }

    /**
     * An address the way the form writes it: the street, the barangay, the city, the province, the postal code
     * and the country, as far as each is known. Nothing is known: no address.
     *
     * @param  array{province: array<string, mixed>|null, city: array<string, mixed>|null, barangay: array<string, mixed>|null}  $place
     */
    public static function address(array $place, ?string $street): string
    {
        $parts = [$street, $place['barangay']['name'] ?? null, $place['city']['name'] ?? null, $place['province']['name'] ?? null, $place['city']['postalcode'] ?? null];

        if (array_filter($parts, fn (mixed $part): bool => $part !== null && $part !== '') === []) {
            return '';
        }

        return implode(', ', array_filter([...$parts, 'Philippines'], fn (mixed $part): bool => $part !== null && $part !== ''));
    }

    /** "Lahug, Cebu City, Cebu", as far as it is known. */
    private static function where(array $place): ?string
    {
        $parts = array_filter([$place['barangay']['name'] ?? null, $place['city']['name'] ?? null, $place['province']['name'] ?? null]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    /** The development's name: FH's own when it is matched, as it was written when it is not. */
    private static function projectName(array $payload): ?string
    {
        $id = self::int($payload['project_id'] ?? null);

        if ($id !== null) {
            $name = DB::table('projects')->where('id', $id)->value('name');

            return $name === null ? null : (string) $name;
        }

        return isset($payload['project_name']) ? (string) $payload['project_name'] : null;
    }

    private static function money(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return '₱'.number_format($number, fmod($number, 1.0) === 0.0 ? 0 : 2);
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
