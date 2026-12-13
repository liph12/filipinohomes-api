<?php

namespace App\Services\Inquiry;

use App\Support\LeadChannel;
use Illuminate\Support\Facades\DB;

/**
 * Inquiry Analytics — the actual listings behind an inquiry count (drill from a
 * location row, a client row, or a map cluster), and the individual inquiries
 * on a single listing. Both reuse baseInquiryQuery() so they honor the exact
 * same date / category / property-type / location / client scope as the rest of
 * the dashboard.
 */
class InquiryListingsService extends InquiryInsightsService
{
    /** One row per inquired listing within the current scope. */
    public function listings(int $page = 1, int $perPage = 25, string $sortBy = 'inquiries', string $sortDir = 'desc'): array
    {
        $perPage = max(1, min($perPage, 100));
        $page = max(1, $page);

        // Distinct inquired listings + total inquiries in scope.
        $totalListings = (int) $this->baseInquiryQuery()->distinct()->count('listings.id');
        $totalInquiries = (int) $this->baseInquiryQuery()->count();

        $orderCol = match ($sortBy) {
            'price'   => 'price',
            'newest'  => 'latest_inquiry_at',
            default   => 'inquiry_count',
        };
        $dir = strtolower($sortDir) === 'asc' ? 'asc' : 'desc';

        $rows = $this->baseInquiryQuery()
            ->leftJoin('agents', 'agents.id', '=', 'listings.agent_id')
            ->groupBy(
                DB::raw('listings.id'),
                DB::raw('listings.name'),
                DB::raw('listings.slug'),
                DB::raw('listings.code'),
                DB::raw('listings.price'),
                DB::raw('listings.featured_photo'),
                DB::raw('properties.status'),
                DB::raw('categories.name'),
                DB::raw('property_types.name'),
                DB::raw('property_subtypes.name'),
                DB::raw($this->cityNameExpr()),
                DB::raw($this->provinceNameExpr()),
                DB::raw($this->barangayNameExpr()),
                DB::raw('agents.first_name'),
                DB::raw('agents.last_name'),
                DB::raw('listings.agent_id')
            )
            ->orderBy($orderCol, $dir)
            ->orderBy('listings.id', 'asc') // stable tiebreaker for pagination
            ->forPage($page, $perPage)
            ->get([
                DB::raw('listings.id as id'),
                DB::raw('listings.name as name'),
                DB::raw('listings.slug as slug'),
                DB::raw('listings.code as code'),
                DB::raw('listings.price as price'),
                DB::raw('listings.featured_photo as featured_photo'),
                DB::raw('properties.status as status'),
                DB::raw('categories.name as category'),
                DB::raw('property_types.name as property_type'),
                DB::raw('property_subtypes.name as subtype'),
                DB::raw($this->cityNameExpr() . ' as city_name'),
                DB::raw($this->provinceNameExpr() . ' as province_name'),
                DB::raw($this->barangayNameExpr() . ' as barangay_name'),
                DB::raw("TRIM(CONCAT(COALESCE(agents.first_name,''),' ',COALESCE(agents.last_name,''))) as agent_name"),
                DB::raw('listings.agent_id as agent_id'),
                DB::raw('COUNT(*) as inquiry_count'),
                DB::raw('COUNT(DISTINCT chats.user_id) as unique_clients'),
                DB::raw('MAX(chats.created_at) as latest_inquiry_at'),
            ]);

        // Resolve each agent's photo + team + leadership separately (NOT a join)
        // so the one-to-many team_agents rows can't inflate the inquiry COUNT(*).
        $agentInfo = $this->agentInfoForAgents($rows->pluck('agent_id')->all());

        $data = $rows->map(function ($r) use ($agentInfo) {
            $loc = array_filter([$r->barangay_name, $r->city_name, $r->province_name]);
            $aid = $r->agent_id ? (int) $r->agent_id : null;
            $team = $aid ? ($agentInfo[$aid] ?? null) : null;

            return [
                'id'                => (int) $r->id,
                'name'              => (string) ($r->name ?? 'Untitled listing'),
                'slug'              => $r->slug,
                'code'              => $r->code,
                'price'             => $r->price !== null ? (float) $r->price : null,
                'photo'             => $this->firstPhoto($r->featured_photo),
                'status'            => $r->status,
                'category'          => $r->category,
                'property_type'     => $r->property_type,
                'subtype'           => $r->subtype,
                'location'          => implode(', ', $loc),
                'agent_name'        => $r->agent_name ?: null,
                'agent_photo'       => $team['photo'] ?? null,
                'agent_role'        => $aid ? (($team['is_leader'] ?? false) ? 'Team Leader' : 'Agent') : null,
                'team_name'         => $team['team_name'] ?? null,
                'inquiry_count'     => (int) $r->inquiry_count,
                'unique_clients'    => (int) $r->unique_clients,
                'latest_inquiry_at' => $r->latest_inquiry_at,
            ];
        })->all();

        return [
            'data'   => $data,
            'totals' => [
                'total_listings'           => $totalListings,
                'total_inquiries_in_scope' => $totalInquiries,
            ],
            'meta' => [
                'page'      => $page,
                'per_page'  => $perPage,
                'last_page' => max(1, (int) ceil($totalListings / $perPage)),
                'sort_by'   => $sortBy,
                'sort_dir'  => $dir,
            ],
        ];
    }

    /** Individual inquiries on a single listing (client + date), within scope. */
    public function listingInquiries(int $listingId, int $page = 1, int $perPage = 25): array
    {
        $perPage = max(1, min($perPage, 100));
        $page = max(1, $page);

        $base = fn () => $this->baseInquiryQuery()->where('listings.id', $listingId);

        $total = (int) $base()->count();

        $rows = $base()
            ->orderByDesc('chats.created_at')
            ->forPage($page, $perPage)
            ->get([
                DB::raw('chats.id as chat_id'),
                DB::raw('inq.id as client_id'),
                DB::raw('inq.name as client_name'),
                DB::raw('inq.avatar as avatar'),
                DB::raw('inq.mobile_no as mobile_no'),
                DB::raw('inq.email as email'),
                DB::raw('inq.birthdate as birthdate'),
                DB::raw('inq.gender as gender'),
                DB::raw('chats.created_at as inquired_at'),
            ]);

        // Listing header (name + slug) for the drawer's level-2 title.
        $listing = DB::table('listings')->where('id', $listingId)->first(['name', 'slug']);

        $data = $rows->map(fn ($r) => [
            'chat_id'     => (int) $r->chat_id,
            'client_id'   => (int) $r->client_id,
            'client_name' => (string) ($r->client_name ?? 'Unknown'),
            'photo'       => $r->avatar ?: null,
            'phone'       => $r->mobile_no ?: null,
            'email'       => $r->email ?: null,
            'birthdate'   => $r->birthdate ? substr((string) $r->birthdate, 0, 10) : null,
            'gender'      => $r->gender ?: null,
            'inquired_at' => $r->inquired_at,
        ])->all();

        return [
            'data'    => $data,
            'listing' => [
                'id'   => $listingId,
                'name' => $listing->name ?? 'Listing',
                'slug' => $listing->slug ?? null,
            ],
            'totals' => ['total_inquiries' => $total],
            'meta'   => [
                'page'      => $page,
                'per_page'  => $perPage,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    /**
     * Master table: one row per inquiry (chat) in scope — the flat "see it all"
     * view. Sortable by date / price / client / listing; searchable by client
     * or listing name; paginated.
     */
    public function inquiries(int $page = 1, int $perPage = 25, string $sortBy = 'date', string $sortDir = 'desc', ?string $search = null): array
    {
        $perPage = max(1, min($perPage, 100));
        $page = max(1, $page);
        $dir = strtolower($sortDir) === 'asc' ? 'asc' : 'desc';

        $base = function () use ($search) {
            $q = $this->baseInquiryQuery();
            if ($search !== null && trim($search) !== '') {
                $term = '%' . trim($search) . '%';
                $q->where(function ($w) use ($term) {
                    $w->where('inq.name', 'like', $term)
                      ->orWhere('listings.name', 'like', $term);
                });
            }
            return $q;
        };

        $orderCol = match ($sortBy) {
            'price'   => 'listings.price',
            'client'  => 'inq.name',
            'listing' => 'listings.name',
            default   => 'chats.created_at',
        };

        $total = (int) $base()->count();

        $rows = $base()
            ->orderBy($orderCol, $dir)
            ->orderBy('chats.id', 'desc')
            ->forPage($page, $perPage)
            ->get([
                DB::raw('chats.id as chat_id'),
                DB::raw('chats.created_at as inquired_at'),
                DB::raw('inq.name as client_name'),
                DB::raw('inq.avatar as client_photo'),
                DB::raw('listings.id as listing_id'),
                DB::raw('listings.name as listing_name'),
                DB::raw('listings.slug as listing_slug'),
                DB::raw('listings.agent_id as agent_id'),
                DB::raw('listings.price as price'),
                DB::raw('properties.status as status'),
                DB::raw('categories.name as category'),
                DB::raw('property_types.name as property_type'),
                DB::raw($this->cityNameExpr() . ' as city_name'),
                DB::raw($this->provinceNameExpr() . ' as province_name'),
                // Where the client came from; null until this host has the column.
                DB::raw(LeadChannel::ready() ? 'chats.lead_channel as lead_channel' : 'NULL as lead_channel'),
            ]);

        $agentInfo = $this->agentInfoForAgents($rows->pluck('agent_id')->all());

        $data = $rows->map(function ($r) use ($agentInfo) {
            $loc = array_filter([$r->city_name, $r->province_name]);
            $aid = $r->agent_id ? (int) $r->agent_id : null;
            $agent = $aid ? ($agentInfo[$aid] ?? null) : null;

            return [
                'chat_id'       => (int) $r->chat_id,
                'inquired_at'   => $r->inquired_at,
                'client_name'   => (string) ($r->client_name ?? 'Unknown'),
                'client_photo'  => $r->client_photo ?: null,
                'listing_id'    => (int) $r->listing_id,
                'listing_name'  => (string) ($r->listing_name ?? 'Untitled listing'),
                'listing_slug'  => $r->listing_slug,
                'price'         => $r->price !== null ? (float) $r->price : null,
                'status'        => $r->status,
                'category'      => $r->category,
                'property_type' => $r->property_type,
                'location'      => implode(', ', $loc),
                'agent_name'    => $agent['name'] ?? null,
                'agent_photo'   => $agent['photo'] ?? null,
                'agent_role'    => $aid ? (($agent['is_leader'] ?? false) ? 'Team Leader' : 'Agent') : null,
                'team_name'     => $agent['team_name'] ?? null,
                'lead_channel'  => $r->lead_channel !== null && $r->lead_channel !== '' ? (string) $r->lead_channel : null,
                'lead_channel_label' => LeadChannel::label($r->lead_channel),
            ];
        })->all();

        return [
            'data'   => $data,
            'totals' => ['total_inquiries' => $total],
            'meta'   => [
                'page'      => $page,
                'per_page'  => $perPage,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'sort_by'   => $sortBy,
                'sort_dir'  => $dir,
            ],
        ];
    }

    /**
     * [agent_id => ['name', 'photo', 'team_name', 'is_leader']] for the given
     * agent ids. Name = first+last (fallback linked user name); photo =
     * agents.avatar falling back to the user's avatar (mirrors AgentResource).
     * Team/leadership from the active team_agents pivot; a leader designation
     * wins if the agent appears on more than one active team row.
     */
    private function agentInfoForAgents(array $agentIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($v) => (int) $v, $agentIds))));
        if (empty($ids)) {
            return [];
        }

        $rows = DB::table('agents')
            ->leftJoin('users as agent_user', 'agent_user.id', '=', 'agents.user_id')
            ->leftJoin('team_agents', function ($j) {
                $j->on('team_agents.agent_id', '=', 'agents.id')
                    ->where('team_agents.status', '=', 'active');
            })
            ->leftJoin('teams', 'teams.id', '=', 'team_agents.team_id')
            ->whereIn('agents.id', $ids)
            ->get([
                'agents.id as agent_id',
                DB::raw("TRIM(CONCAT(COALESCE(agents.first_name,''),' ',COALESCE(agents.last_name,''))) as agent_name"),
                DB::raw('agent_user.name as user_name'),
                'agents.avatar as agent_avatar',
                DB::raw('agent_user.avatar as user_avatar'),
                'team_agents.is_leader as is_leader',
                'teams.name as team_name',
            ]);

        $map = [];
        foreach ($rows as $r) {
            $aid = (int) $r->agent_id;
            $photo = $r->agent_avatar ?: ($r->user_avatar ?: null);
            $name = trim((string) $r->agent_name) ?: ($r->user_name ?: null);
            if (! isset($map[$aid])) {
                $map[$aid] = [
                    'name'      => $name,
                    'photo'     => $photo,
                    'team_name' => $r->team_name,
                    'is_leader' => (bool) $r->is_leader,
                ];
            } else {
                if ($r->is_leader) {
                    $map[$aid]['is_leader'] = true;
                    $map[$aid]['team_name'] = $r->team_name;
                }
                if (empty($map[$aid]['photo']) && $photo) {
                    $map[$aid]['photo'] = $photo;
                }
            }
        }

        return $map;
    }

    /** First photo URL from the featured_photo JSON column. */
    private function firstPhoto($raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        if (is_array($decoded)) {
            $first = $decoded[0] ?? null;
            if (is_string($first)) {
                return $first;
            }
            if (is_array($first)) {
                return $first['url'] ?? $first['path'] ?? null;
            }
        }
        if (is_string($decoded)) {
            return $decoded;
        }

        return null;
    }
}
