<?php

namespace App\Services\Listing;

use App\Models\Agent;
use App\Models\Listing;
use App\Models\Property;
use App\Models\PropertyAttribute;
use App\Models\Project;
use App\Models\PropertySubtype;
use App\Models\Barangay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use App\Models\AssumeDetail;
use App\Models\NearbyFacility;

class ListingService
{
    protected function normalizedValue(?string $value): string
    {
        return strtolower(trim((string) $value));
    }

    protected function roundedCoordinateValue($value): ?float
    {
        return is_numeric($value) ? round((float) $value, 4) : null;
    }

    protected function prioritizeProjectsWithStreet($query)
    {
        return $query
            ->orderByRaw("CASE WHEN TRIM(COALESCE(street, '')) <> '' THEN 0 ELSE 1 END")
            ->orderBy('id');
    }

    protected function findMatchingProjectByLocation(array $data, string $projectName): ?Project
    {
        $normalizedName = $this->normalizedValue($projectName);
        if ($normalizedName === '') {
            return null;
        }

        $barangayId = !empty($data['address_id']) ? (int) $data['address_id'] : null;
        $normalizedAddress = $this->normalizedValue($data['address'] ?? '');
        $geo = is_array($data['geo_coordinates'] ?? null) ? $data['geo_coordinates'] : [];
        $lat = $this->roundedCoordinateValue($geo['lat'] ?? null);
        $lng = $this->roundedCoordinateValue($geo['lng'] ?? null);

        $queries = [];

        if ($lat !== null && $lng !== null) {
            $queries[] = function () use ($normalizedName, $lat, $lng, $barangayId) {
                $query = Project::query()
                    ->whereRaw('LOWER(TRIM(name)) = ?', [$normalizedName])
                    ->whereRaw('ROUND(CAST(latitude AS DECIMAL(12,8)), 4) = ?', [$lat])
                    ->whereRaw('ROUND(CAST(longitude AS DECIMAL(12,8)), 4) = ?', [$lng]);

                if ($barangayId !== null) {
                    $query->where('brgy_id', $barangayId);
                }

                return $this->prioritizeProjectsWithStreet($query)->first();
            };
        }

        if ($barangayId !== null && $normalizedAddress !== '') {
            $queries[] = function () use ($normalizedName, $normalizedAddress, $barangayId) {
                return $this->prioritizeProjectsWithStreet(Project::query()
                    ->whereRaw('LOWER(TRIM(name)) = ?', [$normalizedName])
                    ->where('brgy_id', $barangayId)
                    ->whereRaw('LOWER(TRIM(complete_address)) = ?', [$normalizedAddress])
                )->first();
            };
        }

        if ($normalizedAddress !== '') {
            $queries[] = function () use ($normalizedName, $normalizedAddress) {
                return $this->prioritizeProjectsWithStreet(Project::query()
                    ->whereRaw('LOWER(TRIM(name)) = ?', [$normalizedName])
                    ->whereRaw('LOWER(TRIM(complete_address)) = ?', [$normalizedAddress])
                )->first();
            };
        }

        if ($barangayId !== null) {
            $queries[] = function () use ($normalizedName, $barangayId) {
                return $this->prioritizeProjectsWithStreet(Project::query()
                    ->whereRaw('LOWER(TRIM(name)) = ?', [$normalizedName])
                    ->where('brgy_id', $barangayId)
                )->first();
            };
        }

        foreach ($queries as $resolve) {
            $project = $resolve();
            if ($project) {
                return $project;
            }
        }

        return null;
    }

    /**
     * @param  \Closure(Listing): void|null  $within  run inside the same transaction, once the listing exists: if it
     *                                                 throws, the listing is not made (used to note which prepared
     *                                                 listing it was made from, so the two commit together)
     */
    public function createListing(array $data, Agent $agent, ?\Closure $within = null): Listing
    {
        $this->validatePropertySubtype(
            $data['property_subtype_id'],
            $data['property_type_id']
        );

        // No featuring without a valid Authority to Sell, and a listing being made never has one yet: its ATS
        // starts as pending (createProperty). Refused before anything is written.
        if (! empty($data['is_featured'])) {
            throw new \InvalidArgumentException(ListingFeaturing::NEW_LISTING);
        }

        $listing = DB::transaction(function () use ($data, $agent, $within) {

            $propertyAttribute = $this->createPropertyAttribute($data);

            $property = $this->createProperty(
                $data,
                $propertyAttribute->id,
                $data['furnishing_id'] ?? null
            );

            // Create listing
            $listing = $this->createListingRecord(
                $data,
                $property->id,
                $data['category_id'] ?? null,
                $agent->id
            );

            if (empty($data['seo_tags'])) {
                $this->syncSeoTags($listing);
            }

            $listing->load(['property', 'category', 'agent']);

            // Persist nearby facilities in the new schema (one row per property with JSON columns)
            $facilitiesPayload = $this->buildNearbyFacilitiesPayload($data);
            if (!empty($facilitiesPayload)) {
                NearbyFacility::updateOrCreate(
                    ['property_id' => $property->id],
                    $facilitiesPayload
                );
            }

            $this->syncAssumeDetail($listing, $data);

            if ($within !== null) {
                $within($listing);
            }

            return $listing;
        });

        Cache::forget('projects_db');

        return $listing;
    }

    /**
     * Normalize incoming nearby facilities from either 'nearby_facilities' (new)
     * or legacy 'nearby_places' (old) into an associative array matching
     * nearby_facilities table columns.
     */
    protected function buildNearbyFacilitiesPayload(array $data): array
    {
        $allowed = [
            'school', 'hospital', 'clinic', 'pharmacy', 'fire_station', 'police_station',
            // Popular-place keys — surfaced to the listing AI so it can mention
            // recognizable landmarks (Ayala Center, Ayala Triangle, etc.).
            'mall', 'park', 'attraction',
            // Transport (MRT/LRT, bus and jeepney terminals) — new listings only, no backfill.
            'transport_station',
        ];

        // New flexible format handling under 'nearby_facilities'
        if (!empty($data['nearby_facilities']) && is_array($data['nearby_facilities'])) {
            $nf = $data['nearby_facilities'];
            $payload = [];

            foreach ($allowed as $key) {
                if (!isset($nf[$key])) {
                    continue;
                }

                $value = $nf[$key];

                // Case 1: Already an array of objects
                if (is_array($value) && $this->isList($value)) {
                    $payload[$key] = [];
                    foreach ($value as $item) {
                        $payload[$key][] = $this->normalizeFacilityItem($item);
                    }
                    continue;
                }

                // Case 2: Single object describing facility
                if (is_array($value) && !$this->isList($value)) {
                    $payload[$key] = [$this->normalizeFacilityItem($value)];
                    continue;
                }

                // Case 3: Simple string e.g., 'hospital' => 'Community Hospital'
                if (is_string($value)) {
                    $commonGeo = $nf['geo_coordinates'] ?? null; // optional sibling
                    $commonDistance = $nf['distance'] ?? null;     // optional sibling
                    $payload[$key] = [
                        $this->normalizeFacilityItem([
                            'name'            => $value,
                            'geo_coordinates' => $commonGeo,
                            'distance'        => $commonDistance,
                        ])
                    ];
                    continue;
                }
            }

            return array_filter($payload, fn($v) => !empty($v));
        }

        // Legacy format: 'nearby_places' => [{type, name, distance_meters, geo_coordinates{lat,lng}, address}]
        if (!empty($data['nearby_places']) && is_array($data['nearby_places'])) {
            $grouped = [
                'school' => [], 'hospital' => [], 'clinic' => [],
                'pharmacy' => [], 'fire_station' => [], 'police_station' => [],
            ];

            foreach ($data['nearby_places'] as $p) {
                $type = $p['type'] ?? '';
                if ($type === 'police') { // map old to new
                    $type = 'police_station';
                }
                if (!array_key_exists($type, $grouped)) {
                    continue;
                }

                $coords = $p['geo_coordinates'] ?? [];
                $grouped[$type][] = [
                    'name'            => $p['name'] ?? null,
                    'distance_meters' => $this->parseDistanceToMeters($p['distance'] ?? $p['distance_meters'] ?? null),
                    'lat'             => isset($coords['lat']) ? (float) $coords['lat'] : null,
                    'lng'             => isset($coords['lng']) ? (float) $coords['lng'] : null,
                    'address'         => $p['address'] ?? null,
                ];
            }

            // Remove empty groups
            return array_filter($grouped, fn ($v) => !empty($v));
        }

        return [];
    }

    protected function normalizeFacilityItem(array $item): array
    {
        $coords = $item['geo_coordinates'] ?? $item['coords'] ?? null;
        $lat = null;
        $lng = null;
        if (is_array($coords)) {
            $lat = isset($coords['lat']) ? (float) $coords['lat'] : null;
            $lng = isset($coords['lng']) ? (float) $coords['lng'] : null;
        } else {
            $lat = isset($item['lat']) ? (float) $item['lat'] : null;
            $lng = isset($item['lng']) ? (float) $item['lng'] : null;
        }

        return [
            'name'            => $item['name'] ?? $item['value'] ?? null,
            'distance_meters' => $this->parseDistanceToMeters($item['distance'] ?? $item['distance_meters'] ?? null),
            'lat'             => $lat,
            'lng'             => $lng,
            'address'         => $item['address'] ?? null,
        ];
    }

    protected function parseDistanceToMeters($distance): ?int
    {
        if ($distance === null || $distance === '') {
            return null;
        }

        if (is_numeric($distance)) {
            return (int) round((float) $distance);
        }

        if (is_string($distance)) {
            $s = trim(strtolower($distance));
            // Replace commas, handle "1.2 km", "750 m", etc.
            $s = str_replace(',', '', $s);
            if (str_ends_with($s, 'km')) {
                $num = (float) trim(substr($s, 0, -2));
                return (int) round($num * 1000);
            }
            if (str_ends_with($s, 'm')) {
                $num = (float) trim(substr($s, 0, -1));
                return (int) round($num);
            }
            // Fallback: extract leading number
            if (preg_match('/([0-9]+(\.[0-9]+)?)/', $s, $m)) {
                $num = (float) $m[1];
                // Heuristic: if mentions 'km' anywhere, treat as km
                if (str_contains($s, 'km')) {
                    return (int) round($num * 1000);
                }
                return (int) round($num);
            }
        }

        return null;
    }

    protected function isList(array $arr): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($arr);
        }
        $i = 0;
        foreach ($arr as $k => $_) {
            if ($k !== $i++) return false;
        }
        return true;
    }

    protected function validatePropertySubtype(int $propertySubtypeId, int $propertyTypeId): void
    {
        $propertySubtype = PropertySubtype::findOrFail($propertySubtypeId);

        if ($propertySubtype->property_type_id !== $propertyTypeId) {
            throw new \InvalidArgumentException(
                'Property subtype does not belong to the selected property type'
            );
        }
    }

    protected function createPropertyAttribute(array $data): PropertyAttribute
    {
        return PropertyAttribute::create([
            'bedroom_count'      => $data['bedroom_count'] ?? null,
            'bathroom_count'     => $data['bathroom_count'] ?? null,
            'garage_count'       => $data['garage_count'] ?? null,
            'lot_area'           => $data['lot_area'] ?? null,
            'floor_area'         => $data['floor_area'] ?? null,
            'property_subtype_id' => $data['property_subtype_id'],
        ]);
    }

    protected function createProperty(
        array $data,
        int $propertyAttributeId,
        ?int $furnishingId
    ): Property {
        $project = $this->resolveProject($data);
        $propertyName = $project?->name ?? $data['name'];

        if (($data['is_project'] ?? false) && isset($data['project']['name']) && !$project) {
            $propertyName = $data['project']['name'];
        }

        $property = Property::create([
            'name'                 => $propertyName,
            'project_id'           => $project?->id,
            'address'              => $data['address'],
            'photos'               => $data['photos'] ?? [],
            'amenities'            => $data['amenities'] ?? [],
            'description'          => $data['description'] ?? null,
            'geo_coordinates'      => $data['geo_coordinates'] ?? null,
            'ats_expiration_date'  => $data['ats_expiration_date'] ?? null,
            'ats_attachments'      => $data['ats_attachments'] ?? [
                'photos' => [],
                'documents' => [],
            ],
            'ats_remarks'          => $data['ats_remarks'] ?? null,
            'agent_ats_remarks'    => $data['agent_ats_remarks'] ?? null,
            'ats_status'           => 'pending',
            'is_project'           => $data['is_project'] ?? false,
            'property_attribute_id' => $propertyAttributeId,
            'furnishing_id'        => $furnishingId,
            'turnover_status'      => $data['turnover_status'] ?? null,
            'address_id'           => $data['address_id'] ?? null,
        ]);

        // Resolve the true location from the map pin (for Inquiry Analytics)
        // after the response — the barangay dropdown is unreliable.
        $pid = $property->id;
        defer(fn () => app(PropertyGeoResolver::class)->resolveById($pid));

        return $property;
    }

    protected function resolveProject(array $data): ?Project
    {
        if (!($data['is_project'] ?? false)) {
            return null;
        }

        $projectId = $data['project_id'] ?? data_get($data, 'project.id');
        if (!empty($projectId)) {
            return Project::find($projectId);
        }

        $projectName = trim((string) (
            data_get($data, 'project.name')
            ?? ($data['project_name'] ?? '')
        ));
        if ($projectName === '') {
            return null;
        }

        $project = $this->findMatchingProjectByLocation($data, $projectName);

        if (!$project) {
            $project = Project::create($this->buildProjectPayload($data, $projectName));
        }

        $this->syncProjectProperties($project);

        return $project;
    }

    protected function buildProjectPayload(array $data, string $projectName): array
    {
        $address = trim((string) ($data['address'] ?? ''));
        $barangay = !empty($data['address_id'])
            ? Barangay::with('city.province')->find($data['address_id'])
            : null;
        $city = $barangay?->city;
        $province = $city?->province;
        $geo = is_array($data['geo_coordinates'] ?? null) ? $data['geo_coordinates'] : [];
        $street = $address !== '' ? trim((string) Str::before($address, ',')) : null;

        return [
            'name' => $projectName,
            'prov_id' => $province?->id,
            'city_id' => $city?->id,
            'brgy_id' => $barangay?->id,
            'street' => $street,
            'mapaddress' => $address,
            'complete_address' => $address,
            'latitude' => isset($geo['lat']) ? (string) $geo['lat'] : '',
            'longitude' => isset($geo['lng']) ? (string) $geo['lng'] : '',
            'date_updated' => now(),
            'featured_photo' => null,
            'photos_url' => null,
        ];
    }

    protected function syncProjectProperties(Project $project): void
    {
        $projectName = trim((string) $project->name);
        if ($projectName === '') {
            return;
        }

        $normalizedAddress = $this->normalizedValue($project->complete_address);
        $lat = $this->roundedCoordinateValue($project->latitude);
        $lng = $this->roundedCoordinateValue($project->longitude);
        $hasLocationFilter = $project->brgy_id !== null || $normalizedAddress !== '' || ($lat !== null && $lng !== null);

        if (!$hasLocationFilter) {
            return;
        }

        $query = Property::query()
            ->where('is_project', true)
            ->whereNull('project_id')
            ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower($projectName)]);

        if ($project->brgy_id !== null) {
            $query->where('address_id', $project->brgy_id);
        }

        if ($normalizedAddress !== '') {
            $query->whereRaw("LOWER(TRIM(COALESCE(address, ''))) = ?", [$normalizedAddress]);
        }

        if ($lat !== null && $lng !== null) {
            $query
                ->whereRaw("ROUND(CAST(JSON_UNQUOTE(JSON_EXTRACT(geo_coordinates, '$.lat')) AS DECIMAL(12,8)), 4) = ?", [$lat])
                ->whereRaw("ROUND(CAST(JSON_UNQUOTE(JSON_EXTRACT(geo_coordinates, '$.lng')) AS DECIMAL(12,8)), 4) = ?", [$lng]);
        }

        $query->update(['project_id' => $project->id]);
    }

    protected function createListingRecord(
        array $data,
        int $propertyId,
        ?int $categoryId,
        int $agentId
    ): Listing {
        return Listing::create([
            'visibility'    => $data['visibility'] ?? 'private',
            'name'          => $data['name'],
            'slug'          => $this->uniqueListingSlug($data['slug'] ?? $data['name']),
            'price'         => $data['price'],
            'featured_photo' => isset($data['featured_photo'])
                ? (is_array($data['featured_photo'])
                    ? $data['featured_photo']
                    : [$data['featured_photo']])
                : null,
            'is_featured'   => $data['is_featured'] ?? false,
            'clicks'        => 0,
            'property_id'   => $propertyId,
            'category_id'   => $categoryId,
            'agent_id'      => $agentId,
            'seo_tags'      => !empty($data['seo_tags']) ? $data['seo_tags'] : null,
            // The agent's own video link, once its column exists (ListingVideo::ready()).
            ...\App\Support\ListingVideo::fromInput($data),
        ]);
    }

    protected function syncSeoTags(Listing $listing): void
    {
        try {
            $response = Http::get(
                'https://api.leuteriorealty.com/fh/v2/public/api/generate-description-tags/' . urlencode($listing->name)
            );

            if ($response->failed()) {
                Log::warning('SEO tag generation failed', [
                    'listing_id' => $listing->id,
                    'status'     => $response->status(),
                ]);
                return;
            }

            $data = $response->json();
            $tags = $data['tags'] ?? $data['data']['tags'] ?? [];

            if (!empty($tags)) {
                $listing->update(['seo_tags' => $tags]);
            }
        } catch (\Throwable $e) {
            Log::error('syncSeoTags exception', [
                'listing_id' => $listing->id,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    /**
     * The name a listing's property keeps when the listing is saved.
     *
     * A project listing's property is named after its PROJECT, never after the listing's title. A save that does not
     * send the project again (the audit and edit forms often leave it out) still has one: the project the property is
     * already linked to. Without that fallback the title was written over the project's name (a card read "For Rent:
     * City Suites Ultima Studio…" in place of "City Suites Ultima"), and the name flipped back and forth with every
     * save, depending on whether the form sent the project. An ordinary listing's property carries the listing's own
     * name, as it always has.
     */
    public function propertyNameOnUpdate(Property $property, ?Project $project, bool $isProject, array $data): ?string
    {
        $linkedProject = $project ?? ($isProject && $property->project_id ? $property->project : null);

        if ($isProject && $linkedProject) {
            return $linkedProject->name;
        }
        if ($isProject && isset($data['project']['name'])) {
            return $data['project']['name'];
        }
        if (! $isProject && isset($data['name'])) {
            return $data['name'];
        }

        return $property->name;
    }

    public function updateListing(array $data, Listing $listing, Agent $agent): Listing
    {
        if (isset($data['property_subtype_id'], $data['property_type_id'])) {
            $this->validatePropertySubtype(
                $data['property_subtype_id'],
                $data['property_type_id']
            );
        }

        $updatedListing = DB::transaction(function () use ($data, $listing, $agent) {
            $property          = $listing->property;
            $propertyAttribute = $property->propertyAttribute;
            $project           = $this->resolveProject($data);
            $isProject         = array_key_exists('is_project', $data)
                ? (bool) $data['is_project']
                : (bool) $property->is_project;

            $attributeData = array_intersect_key($data, array_flip([
                'bedroom_count', 'bathroom_count', 'garage_count',
                'lot_area', 'floor_area', 'property_subtype_id'
            ]));
            $propertyAttribute->update($attributeData);

            $propertyName = $this->propertyNameOnUpdate($property, $project, $isProject, $data);

            $propertyFields = [
                'address', 'photos', 'amenities', 'description',
                'geo_coordinates', 'ats_expiration_date', 'ats_attachments', 'ats_remarks', 'agent_ats_remarks', 'is_project', 'furnishing_id', 'turnover_status', 'address_id'
            ];
            $propertyData         = array_intersect_key($data, array_flip($propertyFields));
            $propertyData['name'] = $propertyName;

            if (!$isProject) {
                $propertyData['project_id'] = null;
            } elseif ($project) {
                $propertyData['project_id'] = $project->id;
            } elseif (array_key_exists('project_id', $data) && $data['project_id'] === null) {
                $propertyData['project_id'] = null;
            }

            // Any ATS change re-opens review: attachments, expiration date, or
            // the agent's ATS remark. All three send ats_status back to pending
            // and clear the reviewer.
            $atsChanged = false;

            if (array_key_exists('ats_attachments', $data)
                && $this->attachmentsChanged($property->ats_attachments, $data['ats_attachments'])) {
                $atsChanged = true;
            }

            if (array_key_exists('ats_expiration_date', $data)) {
                $incomingExp = !empty($data['ats_expiration_date'])
                    ? \Illuminate\Support\Carbon::parse($data['ats_expiration_date'])->toDateString()
                    : null;
                $existingExp = $property->ats_expiration_date
                    ? $property->ats_expiration_date->toDateString()
                    : null;
                if ($incomingExp !== $existingExp) {
                    $atsChanged = true;
                }
            }

            if (array_key_exists('agent_ats_remarks', $data)
                && trim((string) ($data['agent_ats_remarks'] ?? '')) !== trim((string) ($property->agent_ats_remarks ?? ''))) {
                $atsChanged = true;
            }

            if ($atsChanged) {
                $propertyData['ats_status'] = 'pending';
                // Reset reviewer when going back to pending
                $propertyData['reviewed_by'] = null;
            }

            // If ats_status is explicitly provided and changed, record reviewer
            if (isset($data['ats_status'])) {
                $incomingStatus = $data['ats_status'];
                if ($incomingStatus !== $property->ats_status) {
                    $propertyData['ats_status'] = $incomingStatus;
                    $propertyData['reviewed_by'] = Auth::id();
                }
            }
            // Detect a pin change before persisting so we can re-resolve the
            // geocoded location only when it actually moved.
            $geoChanged = array_key_exists('geo_coordinates', $propertyData)
                && json_encode($propertyData['geo_coordinates']) !== json_encode($property->geo_coordinates);

            $property->update($propertyData);

            if ($geoChanged) {
                $pid = $property->id;
                defer(fn () => app(PropertyGeoResolver::class)->resolveById($pid, true));
            }

            // SLUG PERMANENCE: the slug is generated ONCE at creation and never
            // regenerated on update. The URL is the listing's identity — its
            // Google index entry, ranking signals, backlinks, and shares all
            // attach to it. The old behavior (re-slugging whenever the name
            // changed) 404'd the indexed URL every time an agent/admin cleaned
            // up a title, feeding GSC's "Not found (404)" pile and killing the
            // page's rankings. Titles are presentation; edit them freely.
            // (Deliberate slug changes are still possible via direct model
            // update — the Listing `updating` observer records the old slug in
            // listing_slug_histories so the frontend 301s it.)
            $listingFields = [
                'name', 'price', 'visibility', 'status',
                'category_id', 'is_featured', 'seo_tags'
            ];
            $listingData = [...array_intersect_key($data, array_flip($listingFields)), ...\App\Support\ListingVideo::fromInput($data)];

            // Keep manual featuring consistent with the auto-expire hook: if this
            // edit turns the listing featured while its old token expiry is
            // already past, clear the stale date (indefinite manual feature) so
            // the hook doesn't immediately un-feature it. A future expiry stays.
            if (! empty($listingData['is_featured'])
                && $listing->featured_until !== null
                && $listing->featured_until->isPast()) {
                $listingData['featured_until'] = null;
            }

            if (isset($data['featured_photo'])) {
                $listingData['featured_photo'] = is_array($data['featured_photo'])
                    ? $data['featured_photo']
                    : [$data['featured_photo']];
            }

            $wasFeatured = (bool) $listing->is_featured;

            $listing->update($listingData);

            // No featuring without a valid Authority to Sell. Asked AFTER the property and the listing are
            // written, so it judges what this edit leaves behind (an ATS it just sent back to pending, a listing
            // it just made private); the exception undoes the whole edit. A listing that was featured already
            // is not re-judged here: an ordinary edit of it must still save.
            if (! $wasFeatured && ! empty($listingData['is_featured'])
                && ($refusal = ListingFeaturing::refusal($listing)) !== null) {
                throw new \InvalidArgumentException($refusal);
            }

            if (empty($listing->seo_tags) && empty($data['seo_tags'])) {
                $this->syncSeoTags($listing);
                $listing->refresh();
            }

            // Update nearby facilities if provided
            $facilitiesPayload = $this->buildNearbyFacilitiesPayload($data);
            if (!empty($facilitiesPayload)) {
                NearbyFacility::updateOrCreate(
                    ['property_id' => $property->id],
                    $facilitiesPayload
                );
            }

            $assumeChanged = $this->syncAssumeDetail($listing, $data);

            $wasActuallyUpdated = $listing->wasChanged() ||
                                  $property->wasChanged()  ||
                                  $propertyAttribute->wasChanged() ||
                                  $assumeChanged;

            $listing->load(['property.propertyAttribute.subtype.type', 'category', 'agent']);
            $listing->was_actually_updated = $wasActuallyUpdated;

            return $listing;
        });

        Cache::forget('projects_db');

        return $updatedListing;
    }

    /**
     * Build a unique listing slug from a name/base. If the slugified value is
     * already taken it appends -2, -3, … until it's free (matching the projects
     * table's scheme). Soft-deleted listings are included in the check because
     * the unique slug index still reserves their slug. Pass $ignoreId to exclude
     * the row currently being updated.
     */
    protected function uniqueListingSlug(string $base, ?int $ignoreId = null): string
    {
        $slug = Str::slug($base);
        if ($slug === '') {
            $slug = 'listing';
        }

        $candidate = $slug;
        $i = 1;
        while (
            Listing::withTrashed()
                ->where('slug', $candidate)
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
            // Historical slugs are reserved too: they 301 old indexed URLs to
            // their listing, and a new listing claiming one would shadow that
            // redirect (the direct lookup wins over the history fallback).
            || DB::table('listing_slug_histories')
                ->where('slug', $candidate)
                ->when($ignoreId, fn ($q) => $q->where('listing_id', '!=', $ignoreId))
                ->exists()
        ) {
            $i++;
            $candidate = "{$slug}-{$i}";
        }

        return $candidate;
    }

    /**
     * Determine if ATS attachments changed vs existing, treating null/empty as same and comparing deeply.
     */
    protected function attachmentsChanged($existing, $incoming): bool
    {
        $normExisting = $this->normalizeAttachments($existing);
        $normIncoming = $this->normalizeAttachments($incoming);

        return $this->stableHash($normExisting) !== $this->stableHash($normIncoming);
    }

    protected function normalizeAttachments($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            }
        }

        $result = [
            'photos'    => [],
            'documents' => [],
        ];

        if (is_array($value)) {
            $result['photos']    = isset($value['photos']) && is_array($value['photos']) ? array_values($value['photos']) : [];
            $result['documents'] = isset($value['documents']) && is_array($value['documents']) ? array_values($value['documents']) : [];
        }

        // Sort to ensure order-insensitive comparison
        $this->deepSort($result['photos']);
        $this->deepSort($result['documents']);

        return $result;
    }

    protected function deepSort(array &$arr): void
    {
        usort($arr, function ($a, $b) {
            $ha = is_array($a) ? json_encode($this->deepSortedCopy($a)) : json_encode($a);
            $hb = is_array($b) ? json_encode($this->deepSortedCopy($b)) : json_encode($b);
            return $ha <=> $hb;
        });
    }

    protected function deepSortedCopy($val)
    {
        if (!is_array($val)) return $val;
        $copy = $val;
        foreach ($copy as &$v) {
            if (is_array($v)) $v = $this->deepSortedCopy($v);
        }
        // Normalize list ordering
        if ($this->isList($copy)) {
            usort($copy, function ($a, $b) {
                $ha = json_encode($a);
                $hb = json_encode($b);
                return $ha <=> $hb;
            });
        } else {
            ksort($copy);
        }
        return $copy;
    }

    protected function stableHash($val): string
    {
        return md5(json_encode($this->deepSortedCopy($val)) ?: '');
    }

    /**
     * Keep the listing's assume terms in step with its category.
     *
     * Writing it here rather than in the controller means create and update
     * share one rule, including the cleanup: switch a listing away from
     * Assume Balance and its assume row goes, so a stale loan balance can never
     * resurface on a plain For Sale listing later.
     *
     * cash_out_price is mirrored from listings.price — on these listings the
     * price IS the cash-out, and storing it on both sides lets the computation
     * run without loading the listing.
     *
     * @return bool whether anything actually changed (feeds the caller's dirty check)
     */
    private function syncAssumeDetail(Listing $listing, array $data): bool
    {
        $isAssume = AssumeDetail::isAssumeCategory($listing->category_id);

        if (! $isAssume) {
            // Category moved away from Assume Balance (or never was) — drop any row.
            return (bool) AssumeDetail::where('listing_id', $listing->id)->delete();
        }

        $input = $data['assume'] ?? null;
        if (! is_array($input)) {
            return false;
        }

        $fields = [
            'stage', 'total_contract_price', 'amount_paid_to_date',
            'remaining_equity_monthly', 'remaining_equity_months', 'loan_balance',
            'existing_monthly_amortization', 'transfer_fee', 'reservation_fee', 'other_fees',
            'lender_type', 'lender_name', 'loan_status', 'arrears_status', 'arrears_amount',
            'developer_allows_transfer', 'developer_name', 'turnover_status', 'turnover_date',
        ];

        $payload = array_intersect_key($input, array_flip($fields));
        // Fees are NOT nullable in the table (they default to 0) — an agent
        // clearing the box must mean zero, not NULL.
        foreach (['transfer_fee', 'reservation_fee', 'other_fees'] as $fee) {
            if (array_key_exists($fee, $payload) && $payload[$fee] === null) {
                $payload[$fee] = 0;
            }
        }
        $payload['cash_out_price'] = $listing->price;

        $row = AssumeDetail::updateOrCreate(['listing_id' => $listing->id], $payload);

        // The Assume Terms step is where these listings answer turnover (the
        // attributes step hides its own picker), so copy it onto the property:
        // one place to read it from for every listing. Property's saving hook
        // still drops it for subtypes where turnover doesn't apply.
        $propertyChanged = false;
        $property = $listing->property;
        if ($property && array_key_exists('turnover_status', $payload)) {
            $property->turnover_status = $row->turnover_status ?: null;
            if ($property->isDirty('turnover_status')) {
                $property->save();
                $propertyChanged = $property->wasChanged('turnover_status');
            }
        }

        return $row->wasRecentlyCreated || $row->wasChanged() || $propertyChanged;
    }
}
