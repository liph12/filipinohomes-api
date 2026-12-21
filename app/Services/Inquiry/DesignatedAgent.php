<?php

namespace App\Services\Inquiry;

use App\Mail\InquiryReassignedMailer;
use App\Models\Audit;
use App\Models\Category;
use App\Models\City;
use App\Models\Conversation;
use App\Models\Listing;
use App\Models\Province;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Designated Agents: a listing inquiry for an agent who is inactive is forwarded to the Designated Agent of the
 * listing's city (admin sidebar > Designated Agent, under Reassign Inquiries: DesignatedAgentController).
 *
 * The admin lists Designated Agents, each with the cities they cover and, optionally, the listing categories they take
 * (none picked: every category). A city belongs to one of them at most for any one category, so one agent can have
 * Cebu City's For Sale listings and another its For Rent ones. One more may be named for "all other cities", also
 * optionally for some categories only. On the page, picking a province ticks all its cities and narrows the city list
 * to it; the admin may untick some. The provinces are kept only to show the picker as it was: an inquiry follows the
 * ticked cities, never a province, so two agents can split one province. An inactive agent's inquiry goes to the agent
 * covering its listing's city (the city of the listing's barangay); when no one covers that city, or that agent cannot
 * take inquiries right now, to the "all other cities" agent; when neither can, it stays with its agent as before.
 *
 * It runs at the moment an inquiry is accepted (InquiryModerationService::accept, which every approval goes through: a
 * moderator, the automatic approver, an inquiry approved as it is sent, an approval confirmed from an AI suggestion;
 * and, for an admin's own inquiry, which is approved without that step, ChatController::forwardAutoAccepted),
 * BEFORE anything is sent. So the agent's email, push and text, and the assistant's first reply to the client (with the
 * agent's name and numbers), are all the Designated Agent's: to the client, they are their agent from the start.
 * Nothing in the chat says it was forwarded, and the buyer sees "Filipinohomes" in place of the agent, on the listing
 * page and in the chat alike (FilipinohomesContact).
 *
 * Its own settings (`designated_agent` in the settings table), separate from the Inquiry Filipinohomes Assistant's.
 * "Inactive" is measured the same way (never logged in, or no login and no activity on the site or app for a number of
 * days: InquiryAiReplyService::userInactive), with this page's own number of days.
 *
 * Left alone: inquiries from another agent (agent to agent), direct messages to an agent (chat type "agent": the client
 * chose that agent), an inquiry whose own agent is the Designated Agent it would go to, one the Designated Agent sent
 * themself, and, with `exclude_team_members`
 * on, an inquiry whose listing owner belongs to a team (their team can follow it up).
 *
 * What changes is what a secretary's hand-over changes (InquiryReassignmentService), done by "System": the
 * conversation's agent, the chat's members, one inquiry_reassignments row (reassigned_by null, reason inactive_agent)
 * and one System Logs row. The listing stays its agent's. Its agent gets the usual short notice that an inquiry was
 * passed on, after the commit; a failed email never undoes the forward.
 */
class DesignatedAgent
{
    /** System Logs source of a forward (category "inquiries", event "reassigned"). */
    public const AUDIT_SOURCE = 'designated_agent';

    /** inquiry_reassignments.reason, and the reason the listing agent's notice gives. */
    public const REASON = 'inactive_agent';

    /** The settings table key. */
    public const SETTINGS_KEY = 'designated_agent';

    /**
     * agents: [{user_id, city_ids: int[], province_ids: int[]}], each city in one entry at most (province_ids: the
     * provinces picked to fill city_ids, shown on the page; a province may be in several entries; category_ids: the
     * listing categories taken, [] for all; a city is in two entries only when their categories don't overlap);
     * other_cities_category_ids: the categories the "all other cities" agent takes, [] for all;
     * each entry's inactive_days / exclude_team_members, and other_cities_inactive_days /
     * other_cities_exclude_team_members: that agent's own rule for the inquiries they would get, null for the page's
     * (inactive_days, exclude_team_members below); other_cities_user_id: the agent for every
     * city no entry covers (null: those stay with their agent); inactive_days: no login or activity for this long;
     * exclude_team_members: never forward the inquiries of an owner who belongs to a team.
     */
    public const DEFAULTS = [
        'agents' => [],
        'other_cities_user_id' => null,
        'other_cities_category_ids' => [],
        'other_cities_inactive_days' => null,
        'other_cities_exclude_team_members' => null,
        'inactive_days' => 30,
        'exclude_team_members' => true,
        'agent_note' => self::DEFAULT_NOTE,
    ];

    /**
     * What the Designated Agent's email, text and push open with, so they know whose buyer this is. {agent} is their
     * first name. Editable on the page.
     */
    public const DEFAULT_NOTE = 'Dear {agent}, a buyer is referred to you by Anthony Leuterio.';

    /** Whether this account is on the page now (for some cities, or for all other cities): their "Referred by Boss Ton". */
    public function isDesignated(int $userId): bool
    {
        $s = $this->settings();

        return $s['other_cities_user_id'] === $userId
            || in_array($userId, array_column($s['agents'], 'user_id'), true);
    }

    /** The note for this Designated Agent, with their first name in it; null when the page's note is blank. */
    public function noteFor(int $userId): ?string
    {
        $note = trim($this->settings()['agent_note']);
        if ($note === '') {
            return null;
        }
        $user = User::with('agent')->find($userId);
        $first = trim((string) ($user?->agent?->first_name ?: $user?->name)) ?: 'agent';

        return str_replace('{agent}', $first, $note);
    }

    /** A row's own number of days (1-365), or null for the page's. */
    private static function ownDays(mixed $v): ?int
    {
        return $v === null || $v === '' ? null : max(1, min(365, (int) $v));
    }

    /** A row's own team rule, or null for the page's. */
    private static function ownBool(mixed $v): ?bool
    {
        return $v === null || $v === '' ? null : (bool) $v;
    }

    /** Whether two category lists share a category ([] is every category). */
    public static function categoriesOverlap(array $a, array $b): bool
    {
        return $a === [] || $b === [] || array_intersect($a, $b) !== [];
    }

    /** Whether a category list ([] is every category) takes a listing of this category. */
    public static function takesCategory(array $categoryIds, ?int $categoryId): bool
    {
        return $categoryIds === [] || ($categoryId !== null && in_array($categoryId, $categoryIds, true));
    }

    /** @return list<int> positive, unique ids */
    private static function ids(mixed $list): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) $list), fn ($id) => $id > 0)));
    }

    /** @var array<string, bool> "user|days" => whether that account can take inquiries now (available()) */
    private array $availability = [];

    public function __construct(private readonly InquiryAiReplyService $assistant) {}

    /** @return array{agents: list<array{user_id: int, city_ids: list<int>, province_ids: list<int>, category_ids: list<int>}>, other_cities_user_id: ?int, other_cities_category_ids: list<int>, inactive_days: int, exclude_team_members: bool} */
    public function settings(): array
    {
        $raw = Setting::get(self::SETTINGS_KEY);
        $stored = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $m = [...self::DEFAULTS, ...(is_array($stored) ? $stored : [])];

        $agents = [];
        $taken = [];   // city id => the category lists already given it
        foreach ((array) $m['agents'] as $entry) {
            $userId = (int) ($entry['user_id'] ?? 0);
            if ($userId <= 0 || isset($agents[$userId])) {
                continue;
            }
            $categories = self::ids($entry['category_ids'] ?? []);
            $cities = [];
            foreach (self::ids($entry['city_ids'] ?? []) as $cityId) {
                $clash = array_filter($taken[$cityId] ?? [], fn ($other) => self::categoriesOverlap($other, $categories));
                if ($clash === []) {
                    $taken[$cityId][] = $categories;
                    $cities[] = $cityId;
                }
            }
            $provinces = [];
            foreach ((array) ($entry['province_ids'] ?? []) as $provinceId) {
                $provinceId = (int) $provinceId;
                if ($provinceId > 0 && ! in_array($provinceId, $provinces, true)) {
                    $provinces[] = $provinceId;
                }
            }
            $agents[$userId] = [
                'user_id' => $userId,
                'city_ids' => $cities,
                'province_ids' => $provinces,
                'category_ids' => $categories,
                'inactive_days' => self::ownDays($entry['inactive_days'] ?? null),
                'exclude_team_members' => self::ownBool($entry['exclude_team_members'] ?? null),
            ];
        }

        $other = (int) ($m['other_cities_user_id'] ?? 0);

        return [
            'agents' => array_values($agents),
            'other_cities_user_id' => $other > 0 ? $other : null,
            'other_cities_category_ids' => $other > 0 ? self::ids($m['other_cities_category_ids'] ?? []) : [],
            'other_cities_inactive_days' => $other > 0 ? self::ownDays($m['other_cities_inactive_days'] ?? null) : null,
            'other_cities_exclude_team_members' => $other > 0 ? self::ownBool($m['other_cities_exclude_team_members'] ?? null) : null,
            'inactive_days' => max(1, min(365, (int) $m['inactive_days'])),
            'exclude_team_members' => (bool) $m['exclude_team_members'],
            'agent_note' => mb_substr(trim((string) ($m['agent_note'] ?? '')), 0, 300),
        ];
    }

    /** @param  array{agents?: array, other_cities_user_id?: ?int, other_cities_category_ids?: array, inactive_days?: int, exclude_team_members?: bool}  $input */
    public function saveSettings(array $input): array
    {
        Setting::set(self::SETTINGS_KEY, json_encode([...$this->settings(), ...array_intersect_key($input, self::DEFAULTS)]));

        return $this->settings();
    }

    /**
     * Forwards the inquiry to the Designated Agent when the rule applies. Returns their user id when it did, null when
     * it left the inquiry alone. Never throws: on a failure the inquiry stays with its agent and the approval goes on.
     */
    public function apply(Conversation $conversation): ?int
    {
        try {
            return $this->forward($conversation);
        } catch (Throwable $e) {
            Log::warning('Designated Agent: forwarding an inquiry failed; it stays with its agent', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** Whether this account can take forwarded inquiries now: an active agent who is not inactive themself. */
    public function available(int $userId, ?array $settings = null): bool
    {
        $s = $settings ?? $this->settings();

        // Kept for this instance's life (one request's use of it): a page of cards asks about the same few agents.
        return $this->availability[$userId.'|'.$s['inactive_days']] ??= (function () use ($userId, $s): bool {
            $user = User::with('agent')->find($userId);

            return $user && $user->agent && $user->agent->status === 'active' && ! $this->inactive($userId, $s);
        })();
    }

    /**
     * The same answer as contactIsFilipinohomes, for a whole page of listing cards at once: sets `contact_filipinohomes`
     * on each listing whose agent is deactivated or whose inquiries would be forwarded now, so its card names
     * Filipinohomes, not the agent
     * (ListingResourceCollection). Made for the public result pages: it reads only what the feed already loaded (the
     * agent, their account with its last login, the property's barangay) and never loads anything card by card. The
     * queries it adds are per page, not per card: who covers each city and category on the page, and one for the
     * owners' teams. A listing whose relations are not loaded is left alone. Never throws.
     *
     * @param  iterable<mixed>  $listings
     */
    public function flagCards(iterable $listings): void
    {
        try {
            $s = $this->settings();
            $nobodyDesignated = $s['agents'] === [] && ! $s['other_cities_user_id'];

            $receivers = [];   // "city|category" => the receiver, or false
            $inactive = [];    // "owner|days" => bool
            $candidates = [];  // [listing, owner id, receiver] whose owner is inactive
            foreach ($listings as $listing) {
                if (! $listing instanceof Listing || ! $listing->relationLoaded('agent') || ! $listing->agent) {
                    continue;
                }
                $agent = $listing->agent;
                // A deactivated agent's listing says Filipinohomes whoever covers its city (contactIsFilipinohomes).
                if ($agent->status === 'deactivated') {
                    $listing->setAttribute('contact_filipinohomes', true);

                    continue;
                }
                if ($nobodyDesignated || ! $listing->relationLoaded('property')) {
                    continue;
                }
                $property = $listing->property;
                $ownerId = (int) ($agent->user_id ?? 0);
                if ($ownerId === 0 || ! $property || ! $property->relationLoaded('barangay')) {
                    continue;
                }
                $cityId = (int) ($property->barangay?->city_id ?? 0);
                $categoryId = $listing->category_id ? (int) $listing->category_id : null;

                $key = $cityId.'|'.$categoryId;
                $receivers[$key] ??= $this->receiverFor($cityId ?: null, $categoryId, $s) ?? false;
                $to = $receivers[$key];
                if ($to === false || $to['user_id'] === $ownerId) {
                    continue;
                }

                $days = (int) $to['inactive_days'];
                $inactive[$ownerId.'|'.$days] ??= $this->ownerInactive($agent, $ownerId, $days);
                if ($inactive[$ownerId.'|'.$days]) {
                    $candidates[] = [$listing, $ownerId, $to];
                }
            }
            if ($candidates === []) {
                return;
            }

            // Owners on a team keep their inquiries where that is the rule: one query for every owner on the page.
            $onATeam = [];
            $teamOwners = array_values(array_unique(array_map(fn ($c) => $c[1], array_filter($candidates, fn ($c) => $c[2]['exclude_team_members']))));
            if ($teamOwners !== []) {
                $onATeam = array_flip(DB::table('team_agents as ta')
                    ->join('agents as a', 'a.id', '=', 'ta.agent_id')
                    ->whereIn('a.user_id', $teamOwners)
                    ->where('ta.status', 'active')
                    ->pluck('a.user_id')
                    ->map(fn ($id) => (int) $id)
                    ->all());
            }

            foreach ($candidates as [$listing, $ownerId, $to]) {
                if (! ($to['exclude_team_members'] && isset($onATeam[$ownerId]))) {
                    $listing->setAttribute('contact_filipinohomes', true);
                }
            }
        } catch (Throwable $e) {
            Log::warning('Designated Agent: checking a page of listings failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Whether a card's agent is inactive, from what the feed loaded with them (their account's last login and last
     * activity) when it did, else by the usual two reads.
     */
    private function ownerInactive(mixed $agent, int $ownerId, int $days): bool
    {
        $user = $agent->relationLoaded('user') ? $agent->user : null;
        if (! $user || ! array_key_exists('login_logs_max_logged_in_at', $user->getAttributes())) {
            return $this->inactive($ownerId, ['inactive_days' => $days]);
        }
        $cutoff = now()->subDays($days);
        $recent = fn ($at) => $at && Carbon::parse($at)->gte($cutoff);

        return ! $recent($user->getAttributes()['login_logs_max_logged_in_at']) && ! $recent($user->last_online_at);
    }

    /**
     * Who an inactive agent's inquiry on a listing in this city and category goes to, and why: the agent covering the
     * city (one of their ticked cities) for that category, else the "all other cities" agent when they take that
     * category. Null when neither can take it. With the rule that applies: that agent's own inactive days and team
     * setting, or the page's.
     *
     * @return array{user_id: int, via: 'city'|'other_cities', inactive_days: int, exclude_team_members: bool}|null
     */
    public function receiverFor(?int $cityId, ?int $categoryId = null, ?array $settings = null): ?array
    {
        $s = $settings ?? $this->settings();

        if ($cityId) {
            foreach ($s['agents'] as $entry) {
                if (in_array($cityId, $entry['city_ids'], true) && self::takesCategory($entry['category_ids'], $categoryId)
                    && $this->available($entry['user_id'], $s)) {
                    return [
                        'user_id' => $entry['user_id'],
                        'via' => 'city',
                        'inactive_days' => $entry['inactive_days'] ?? $s['inactive_days'],
                        'exclude_team_members' => $entry['exclude_team_members'] ?? $s['exclude_team_members'],
                    ];
                }
            }
        }

        $other = $s['other_cities_user_id'];

        return $other && self::takesCategory($s['other_cities_category_ids'], $categoryId) && $this->available($other, $s)
            ? [
                'user_id' => $other,
                'via' => 'other_cities',
                'inactive_days' => $s['other_cities_inactive_days'] ?? $s['inactive_days'],
                'exclude_team_members' => $s['other_cities_exclude_team_members'] ?? $s['exclude_team_members'],
            ]
            : null;
    }

    /**
     * Whether the public sees Filipinohomes as this listing's contact, not its agent (the listing payload's
     * `contact_filipinohomes`, ListingController): the agent's account is deactivated (their listings stay on the
     * website, Agent::LISTING_STATUSES, but they are locked out and cannot answer, whether or not a Designated Agent
     * covers the city), or a buyer's inquiry would be forwarded now (forwardsListing). Never throws: on a failure, false.
     */
    public function contactIsFilipinohomes(Listing $listing): bool
    {
        try {
            $listing->loadMissing('agent');

            return $listing->agent?->status === 'deactivated' || $this->forwardsListing($listing);
        } catch (Throwable $e) {
            Log::warning('Designated Agent: checking a listing\'s contact failed', ['listing_id' => $listing->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Whether a buyer's inquiry on this listing would be forwarded now: its agent is inactive (or deactivated) and a
     * Designated Agent takes it. Never throws: on a failure, false.
     */
    public function forwardsListing(Listing $listing): bool
    {
        try {
            $s = $this->settings();
            if ($s['agents'] === [] && ! $s['other_cities_user_id']) {
                return false;
            }
            $listing->loadMissing('agent');
            $ownerId = (int) ($listing->agent?->user_id ?? 0);

            return $ownerId > 0 && $this->receiverForListing($listing, $ownerId, $s) !== null;
        } catch (Throwable $e) {
            Log::warning('Designated Agent: checking a listing failed', ['listing_id' => $listing->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Who an inquiry on this listing, whose agent is $ownerId, goes to: the Designated Agent of its city (the city of
     * its property's barangay) and category, when the owner is inactive by that agent's rule and, when that is the
     * rule, not on a team (their team can follow it up). Null when it stays with its agent.
     *
     * @return array{user_id: int, via: 'city'|'other_cities', inactive_days: int, exclude_team_members: bool}|null
     */
    private function receiverForListing(Listing $listing, int $ownerId, array $s): ?array
    {
        $listing->loadMissing(['property.barangay.city.province', 'category']);
        $cityId = $listing->property?->barangay?->city?->id;
        $categoryId = $listing->category_id ? (int) $listing->category_id : null;

        $to = $this->receiverFor($cityId ? (int) $cityId : null, $categoryId, $s);
        if ($to === null || $to['user_id'] === $ownerId) {
            return null;
        }

        // The rule of the agent it would go to (their own, or the page's): the owner must be inactive that long. An
        // owner whose account is deactivated is away whatever their last sign-in says: they are locked out of the
        // dashboard (a sign-in still stamps them as seen), so they cannot answer.
        $listing->loadMissing('agent');
        $deactivated = $listing->agent?->status === 'deactivated' && (int) $listing->agent->user_id === $ownerId;
        if (! $deactivated && ! $this->inactive($ownerId, ['inactive_days' => $to['inactive_days']])) {
            return null;
        }

        // ... and an owner on a team keeps their inquiries when that is the rule.
        if ($to['exclude_team_members'] && $this->onATeam($ownerId)) {
            return null;
        }

        return $to;
    }

    /**
     * The settings as the page shows them: each agent with their cities, provinces and whether they can take inquiries right now,
     * and the "all other cities" agent.
     */
    public function info(?array $settings = null): array
    {
        $s = $settings ?? $this->settings();
        $cityIds = array_merge(...array_map(fn ($e) => $e['city_ids'], $s['agents'] ?: [['city_ids' => []]]));
        $cities = $cityIds === [] ? collect() : City::with('province:id,name')->whereIn('id', $cityIds)->get(['id', 'name', 'province_id'])->keyBy('id');
        $provinceIds = array_merge(...array_map(fn ($e) => $e['province_ids'], $s['agents'] ?: [['province_ids' => []]]));
        $provinces = $provinceIds === [] ? collect() : Province::whereIn('id', $provinceIds)->get(['id', 'name'])->keyBy('id');
        $categories = Category::orderBy('id')->get(['id', 'name'])->keyBy('id');
        $categoryRows = fn (array $ids) => array_values(array_filter(array_map(
            fn ($id) => ($c = $categories->get($id)) ? ['id' => (int) $c->id, 'name' => trim((string) $c->name)] : null,
            $ids,
        )));

        $agents = [];
        foreach ($s['agents'] as $entry) {
            $agent = $this->agentInfo($entry['user_id'], $s);
            if ($agent === null) {
                continue; // the account is gone, or is no longer an agent
            }
            $agents[] = [
                ...$agent,
                'cities' => array_values(array_filter(array_map(fn ($id) => $cities->get($id)?->pickerRow(), $entry['city_ids']))),
                'provinces' => array_values(array_filter(array_map(
                    fn ($id) => ($p = $provinces->get($id)) ? ['id' => (int) $p->id, 'name' => trim((string) $p->name)] : null,
                    $entry['province_ids'],
                ))),
                'categories' => $categoryRows($entry['category_ids']),
                'inactive_days' => $entry['inactive_days'],
                'exclude_team_members' => $entry['exclude_team_members'],
            ];
        }

        return [
            'agents' => $agents,
            'other_cities' => ($o = $s['other_cities_user_id'] ? $this->agentInfo($s['other_cities_user_id'], $s) : null)
                ? [
                    ...$o,
                    'categories' => $categoryRows($s['other_cities_category_ids']),
                    'inactive_days' => $s['other_cities_inactive_days'],
                    'exclude_team_members' => $s['other_cities_exclude_team_members'],
                ]
                : null,
        ];
    }

    /** Never logged in, or no login and no activity for this page's number of days. */
    private function inactive(int $userId, array $s): bool
    {
        return $this->assistant->userInactive($userId, ['inactive_agent_days' => $s['inactive_days']]);
    }

    /** Whether this account's agent is on a team now (an active membership, as a member or its leader). */
    private function onATeam(int $userId): bool
    {
        return DB::table('team_agents as ta')
            ->join('agents as a', 'a.id', '=', 'ta.agent_id')
            ->where('a.user_id', $userId)
            ->where('ta.status', 'active')
            ->exists();
    }

    /** One agent as the page shows them; null when the account is gone or has no agent profile. */
    private function agentInfo(int $userId, array $s): ?array
    {
        $user = User::with('agent')->find($userId);
        if (! $user || ! $user->agent) {
            return null;
        }
        $a = $user->agent;

        return [
            'user_id' => (int) $user->id,
            'agent_id' => (int) $a->id,
            'name' => trim(trim((string) $a->first_name).' '.trim((string) $a->last_name)) ?: $user->name,
            'email' => $user->email,
            'avatar' => is_array($a->avatar) ? ($a->avatar[0] ?? null) : ($a->avatar ?: null),
            'status' => $a->status,
            'last_online_at' => $user->last_online_at?->toIso8601String(),
            'available' => $this->available((int) $user->id, $s),
        ];
    }

    private function forward(Conversation $conversation): ?int
    {
        $s = $this->settings();
        if ($s['agents'] === [] && ! $s['other_cities_user_id']) {
            return null; // nobody chosen
        }

        $fromId = (int) ($conversation->agent_user_id ?? 0);
        $chat = $conversation->chat;

        // A listing inquiry with an agent. Direct messages (chat type "agent": the client chose that agent) stay.
        if ($fromId === 0 || ! $chat || $chat->type === 'agent' || ! $chat->listing) {
            return null;
        }

        // Agent to agent: never forwarded.
        $sender = $chat->user;
        $sender?->loadMissing('role');
        if ($sender?->role?->name === 'agent') {
            return null;
        }

        $listing = $chat->listing;
        $to = $this->receiverForListing($listing, $fromId, $s);
        if ($to === null) {
            return null;
        }
        $toId = $to['user_id'];

        // The Designated Agent's own inquiry: never forwarded to themself.
        if ($toId === (int) $chat->user_id) {
            return null;
        }
        $city = $listing->property?->barangay?->city;
        $province = $city?->province;
        $category = $listing->category?->name;

        $now = now();
        $listingName = $listing->name;

        $forwarded = DB::transaction(function () use ($conversation, $chat, $fromId, $toId, $now, $listingName, $city, $province, $category, $to): bool {
            $locked = DB::table('conversations')->where('id', $conversation->id)->lockForUpdate()->first();

            // Someone else moved it meanwhile: leave it.
            if (! $locked || (int) $locked->agent_user_id !== $fromId) {
                return false;
            }

            DB::table('conversations')->where('id', $conversation->id)->update([
                'agent_user_id' => $toId,
                'reassigned_at' => $now,
                'updated_at' => $now,
            ]);

            // The inactive agent leaves the whole chat (a re-inquiry after a rejection has more than one conversation).
            $conversationIds = DB::table('conversations')->where('chat_id', $chat->id)->pluck('id')->all();
            DB::table('conversation_users')->whereIn('conversation_id', $conversationIds)->where('user_id', $fromId)->delete();

            DB::table('inquiry_reassignments')->insert([
                'conversation_id' => $conversation->id,
                'from_agent_user_id' => $fromId,
                'to_agent_user_id' => $toId,
                'reassigned_by' => null,
                'reason' => self::REASON,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit($conversation->id, $fromId, $toId, $listingName, (int) $chat->id, (int) $to['inactive_days'], $city?->name, $province?->name, $category, $to['via']);

            return true;
        });

        if (! $forwarded) {
            return null;
        }

        // The model the approval goes on with: the Designated Agent is its agent now. Set as the saved values, so the
        // approval's own save neither writes them again nor logs a second change.
        $conversation->forceFill(['agent_user_id' => $toId, 'reassigned_at' => $now]);
        $conversation->syncOriginalAttributes(['agent_user_id', 'reassigned_at']);
        $conversation->unsetRelation('agentUser');

        $this->tellListingAgent($fromId, $listingName);

        return $toId;
    }

    /** One System Logs row: from which agent to which, on which listing, in which city, and why. Names as they were then. */
    private function audit(int $conversationId, int $fromId, int $toId, ?string $listingName, int $chatId, int $days, ?string $city, ?string $province, ?string $category, string $via): void
    {
        try {
            $from = self::nameOf($fromId) ?? 'the agent';
            $to = self::nameOf($toId) ?? 'the Designated Agent';
            $covers = ($via === 'city' ? ($city ? "Designated Agent for {$city}" : 'Designated Agent') : 'Designated Agent for all other cities')
                .($category ? " ({$category})" : '');

            Audit::create([
                'user_id' => null,
                'user_type' => null,
                'user_role' => null,
                'user_name' => 'System',
                'event' => InquiryReassignmentService::AUDIT_EVENT,
                'category' => 'inquiries',
                'source' => self::AUDIT_SOURCE,
                'auditable_type' => Conversation::class,
                'auditable_id' => $conversationId,
                'subject_label' => $listingName,
                'description' => sprintf(
                    'Forwarded to the %s: the inquiry%s went to %s. %s is inactive (no login or activity in %d days)',
                    $covers,
                    $listingName ? " on {$listingName}" : '',
                    $to,
                    $from,
                    $days,
                ),
                'old_values' => ['agent' => $from, 'agent_user_id' => $fromId],
                'new_values' => array_filter([
                    'agent' => $to,
                    'agent_user_id' => $toId,
                    'reasons' => 'inactive agent',
                    'listing' => $listingName,
                    'city' => $city,
                    'province' => $province,
                    'category' => $category,
                    'matched' => $via,
                    'chat_id' => $chatId,
                ], fn ($v) => $v !== null && $v !== ''),
            ]);
        } catch (Throwable $e) {
            // The forward is saved (and in inquiry_reassignments); a failed log line must not undo it.
            Log::warning('Designated Agent audit write failed', ['conversation_id' => $conversationId, 'error' => $e->getMessage()]);
        }
    }

    /** The usual notice to the listing's agent that an inquiry was passed on, after the commit. */
    private function tellListingAgent(int $fromId, ?string $listingName): void
    {
        DB::afterCommit(function () use ($fromId, $listingName): void {
            try {
                $old = User::with('agent')->find($fromId);

                if ($old && $old->email) {
                    Mail::to($old->email)->send(new InquiryReassignedMailer($old->agent?->first_name ?: $old->name, $listingName, [self::REASON]));
                }
            } catch (Throwable $e) {
                Log::warning('Designated Agent: notice to the listing agent failed', ['agent_user_id' => $fromId, 'error' => $e->getMessage()]);
            }
        });
    }

    /** The agent's profile name, or the account's name when there is no profile. */
    private static function nameOf(int $userId): ?string
    {
        $user = User::with('agent')->find($userId);
        if (! $user) {
            return null;
        }
        $profile = trim(trim((string) $user->agent?->first_name).' '.trim((string) $user->agent?->last_name));

        return $profile !== '' ? $profile : (trim((string) $user->name) ?: null);
    }
}
