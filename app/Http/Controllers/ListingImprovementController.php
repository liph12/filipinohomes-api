<?php

namespace App\Http\Controllers;

use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Models\Listing;
use App\Services\Listing\ListingImprovementService;
use App\Services\OpenAI\CacheService;
use App\Services\OpenAI\ListingCommandService;
use App\Services\TeamLeadershipService;
use App\Support\RolePreview;
use App\Support\SecretaryRegions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * "Needs improvement": the listings that fall short on quality or SEO (ListingImprovementService), and a
 * suggested title and description for one of them.
 *
 * Who sees which listings is the audit queue's rule: an admin every listing, a secretary the agents of their
 * office region, a team leader the teams they lead. On top of that every agent sees their own.
 *
 * A suggestion is only ever a draft. Nothing here saves it: the person reads it and saves it through the
 * listing's own edit (PATCH /full-listing/{listing}), so the edit rules and the audit trail are the same as for
 * a change typed by hand. That is why a suggestion is offered only to someone who may edit the listing: its
 * agent, or an admin.
 */
class ListingImprovementController extends Controller
{
    private const INTENT_PHRASE = '/for\s+sale|for\s+rent|foreclos(?:ure|ed)|assume\s+balance|rush\s+sale|for\s+assume|sacrifice\s+sale|resale|pre[\s-]?owned|for\s+lease|rent[\s-]?to[\s-]?own|short[\s-]?term[\s-]?rent|ready\s+for\s+occupancy/i';

    public function __construct(
        protected ListingImprovementService $improvements,
        protected TeamLeadershipService $leadership,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $scope = $this->scope($request);
        $user = $request->user();
        $ownAgentId = (int) ($user->agent?->id ?? 0);
        $isAdmin = $user->role?->name === 'admin';

        $data = $this->improvements->list($scope['where'], $request->only(['reason', 'group', 'agent', 'q', 'page', 'per_page']));

        foreach ($data['listings']['rows'] as &$row) {
            $row['can_edit'] = $isAdmin || ($ownAgentId > 0 && $row['agent']['id'] === $ownAgentId);
        }
        unset($row);

        return response()->json([
            'scope' => ['key' => $scope['key'], 'label' => $scope['label'], 'available' => $scope['available']],
        ] + $data);
    }

    /**
     * A suggested title and description for one listing, written from the listing's own saved details.
     * `fields` picks which (title, description); left out, it is whatever the listing is listed for.
     * `title` is the title as the person has it in their box (not yet saved): it is the one reviewed, and the
     * one the description is written for. Left out, the saved title is used.
     */
    public function suggest(Request $request, Listing $listing, ListingCommandService $ai, CacheService $limits): JsonResponse
    {
        $user = $request->user();
        $ownAgentId = (int) ($user->agent?->id ?? 0);

        if ($user->role?->name !== 'admin' && ($ownAgentId < 1 || (int) $listing->agent_id !== $ownAgentId)) {
            return response()->json(['message' => 'Only the listing\'s agent or an admin can ask for a suggestion.'], 403);
        }

        $validated = $request->validate([
            'fields' => 'sometimes|array',
            'fields.*' => 'in:title,description',
            'title' => 'sometimes|nullable|string|max:255',
        ]);

        $fields = $validated['fields'] ?? null;
        if (empty($fields)) {
            $reasons = $this->improvements->reasonsFor($listing);
            $fields = [];
            if (array_filter($reasons, fn ($r) => str_starts_with($r, 'title_') || $r === 'duplicate_title')) {
                $fields[] = 'title';
            }
            if (array_intersect($reasons, ['short_description', 'duplicate_description'])) {
                $fields[] = 'description';
            }
            $fields = $fields ?: ['title', 'description'];
        }

        // Counted against the same daily allowance as the listing form's AI buttons.
        $limit = $limits->updateDailyLimit($request, 'create_text');
        if ($limit->getStatusCode() !== 200) {
            return $limit;
        }

        $listing->load([
            'category',
            'property.propertyAttribute.subtype.type',
            'property.furnishing',
            'property.barangay.city.province',
            'property.nearbyFacility',
            'property.project',
        ]);
        // The title being worked on: the one in the person's box when they sent it, otherwise the saved one.
        $currentTitle = trim((string) ($validated['title'] ?? '')) ?: (string) $listing->name;
        $context = $this->context($listing, $currentTitle);
        $currentDescription = (string) ($listing->property?->description ?? '');
        $answer = ['title' => null, 'description' => null];

        try {
            if (in_array('title', $fields, true)) {
                // The current description is context for the title only: a description is always written fresh.
                $result = $ai->improveTitle($currentTitle, $context + array_filter(['description' => $currentDescription]));
                $suggestions = [];
                foreach ((array) ($result['suggestions'] ?? []) as $s) {
                    if (is_array($s) && is_string($s['title'] ?? null) && trim($s['title']) !== '') {
                        $suggestions[] = ['title' => trim($s['title']), 'score' => (int) ($s['score'] ?? 0)];
                    }
                }
                if ($suggestions === []) {
                    return response()->json(['message' => 'No title suggestion came back. Please try again.'], 502);
                }
                $answer['title'] = [
                    'current' => $currentTitle,
                    'score' => isset($result['score']) ? (int) $result['score'] : null,
                    'feedback' => is_string($result['feedback'] ?? null) ? $result['feedback'] : null,
                    // The title names another area than the saved barangay (see ListingCommandService::keepWrittenArea).
                    'location_note' => is_string($result['location_note'] ?? null) ? $result['location_note'] : null,
                    'suggestions' => $suggestions,
                ];
            }

            if (in_array('description', $fields, true)) {
                $result = $ai->generateDescription($currentTitle, $context);
                $draft = trim((string) ($result['description'] ?? ''));
                if ($draft === '') {
                    return response()->json(['message' => 'No description came back. Please try again.'], 502);
                }
                $answer['description'] = ['current' => $currentDescription, 'draft' => $draft];
            }
        } catch (RateLimitException|OverloadedException $e) {
            return response()->json(['message' => 'The AI service is busy. Please try again in a moment.'], 429);
        } catch (\Throwable $e) {
            Log::warning('Listing improvement suggestion failed', ['listing_id' => $listing->id, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'The suggestion could not be made. Please try again.'], 500);
        }

        return response()->json(['listing' => ['id' => $listing->id, 'slug' => $listing->slug]] + $answer);
    }

    /**
     * Whose listings this request is shown, and which other views the person may switch to.
     *
     * @return array{key: string, label: string, available: list<array{key: string, label: string}>, where: array<string, mixed>}
     */
    private function scope(Request $request): array
    {
        $user = $request->user();
        // Scoping, so an admin's "Change Role" preview applies (it can only narrow).
        $role = RolePreview::scopeRole($request);
        $ownAgentId = (int) ($user->agent?->id ?? 0);
        $asked = (string) $request->input('scope', '');

        $mine = ['key' => 'mine', 'label' => 'My listings'];
        $views = [];

        if ($role === 'admin') {
            $views['all'] = ['label' => 'All listings', 'where' => []];
        } elseif ($role === 'secretary') {
            // An admin previewing the secretary view is scoped to the region on their own agent profile.
            $regions = $user->isSecretary()
                ? $user->secretaryRegions()
                : array_values(array_filter([(string) $user->agent?->region]));
            if ($regions === []) {
                abort(403);
            }
            $views['region'] = ['label' => 'Agents under '.SecretaryRegions::labels($regions), 'where' => ['regions' => $regions]];
        } elseif ($role === 'agent') {
            $led = $this->leadership->getLedAgentIds($user->id);
            if ($led !== []) {
                $views['team'] = ['label' => 'My team', 'where' => ['agent_ids' => array_values(array_map('intval', $led))]];
            }
        }

        if ($ownAgentId > 0 && $role !== 'secretary') {
            $views['mine'] = ['label' => $mine['label'], 'where' => ['agent_ids' => [$ownAgentId]]];
        }

        if ($views === []) {
            abort(403);
        }

        // An agent opens on their own listings; everyone else on the widest view they have.
        $default = $role === 'agent' && isset($views['mine']) ? 'mine' : array_key_first($views);
        $key = isset($views[$asked]) ? $asked : $default;

        return [
            'key' => $key,
            'label' => $views[$key]['label'],
            'available' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v['label']], array_keys($views), $views),
            'where' => $views[$key]['where'],
        ];
    }

    /**
     * The listing's saved facts, in the shape the title and description writers read. Only what is on the
     * listing goes in: the writers are told never to add a place, landmark or project that is not here.
     *
     * @return array<string, mixed>
     */
    private function context(Listing $listing, string $title): array
    {
        $property = $listing->property;
        $attributes = $property?->propertyAttribute;
        $barangay = $property?->barangay;
        $city = $barangay?->city;

        $nearby = [];
        $facility = $property?->nearbyFacility;
        if ($facility !== null) {
            foreach ($facility->getFillable() as $kind) {
                $items = $facility->{$kind};
                if ($kind !== 'property_id' && is_array($items) && $items !== []) {
                    $nearby[$kind] = $items;
                }
            }
        }

        $number = fn ($value) => is_numeric($value) && (float) $value > 0 ? $value + 0 : null;

        // The phrase the agent chose to lead the title with ("Resale", "Rush Sale", "For Lease"…) is theirs to
        // keep: named here, the writers lead with it and do not call it a mistake. The same phrases, read the
        // same way, as the listing form sends (PropertyDetailsForm) and the title scorer accepts.
        $intent = preg_match(self::INTENT_PHRASE, $title, $m) ? $m[0] : null;
        $keywords = preg_match('/\bRFO\b/i', $title) ? ['RFO'] : [];

        return array_filter([
            'category' => $listing->category?->name,
            'property_type' => $attributes?->subtype?->type?->name,
            'property_subtype' => $attributes?->subtype?->name,
            'project_name' => $property?->project?->name,
            'bedrooms' => $number($attributes?->bedroom_count),
            'bathrooms' => $number($attributes?->bathroom_count),
            'parking' => $number($attributes?->garage_count),
            'floor_area' => $number($attributes?->floor_area),
            'lot_area' => $number($attributes?->lot_area),
            'price' => $number($listing->price),
            'furnishing' => $property?->furnishing?->name,
            'amenities' => is_array($property?->amenities) ? array_values(array_filter($property->amenities, 'is_string')) : null,
            'address' => $property?->address,
            'barangay' => $barangay?->name,
            'city' => $city?->name,
            'province' => $city?->province?->name,
            'nearby_facilities' => $nearby,
            'preferred_intent' => $intent,
            'preferred_keywords' => $keywords,
        ], fn ($value) => $value !== null && $value !== '' && $value !== []);
    }
}
