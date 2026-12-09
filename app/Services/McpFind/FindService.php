<?php

namespace App\Services\McpFind;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Models\AssumeDetail;
use App\Models\CompanyEvent;
use App\Services\Events\AgentEventPlacement;
use App\Services\Reports\Executive\ReportQueries;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\Executive\RowHydrator;
use App\Services\Reports\Executive\TeamDirectory;
use App\Support\LeftCompany;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Finds a record the way an admin names it ("Maria Santos", "CEB-12345", "Mantra open house") and says what it
 * is and where to open it. It is what the admin tool fh_find answers with, kept here, outside app/Mcp, because
 * finding a record is a query and the tools themselves hold none (the fence test reads app/Mcp for them).
 *
 * What it will not do, on purpose:
 *  - It searches names, titles and codes, never a contact detail: a phone number or an email address typed in
 *    finds nothing, and no answer carries one. Nor a photo or an avatar: an answer names things, it does not
 *    show them. Every result is built field by field from an allow-list, so a column added to a table later
 *    cannot leak through it.
 *  - It does not write, and it does not pick one of many: at most LIMIT results, the closest first, and `more`
 *    when there were others, so a text that fits a hundred records says so and the person narrows it.
 *  - It never finds someone who has left Filipino Homes (LeftCompany: resigned, terminated or a removed agent
 *    profile), a listing of theirs, their place in a team or an event they hosted.
 *  - A link is built only by McpLinks, which is the one place that knows where the website keeps a page, and
 *    which page a record's `link` opens is RecordLinks' to say, as for every other tool.
 *
 * Why the listing search is a query of its own rather than the Executive Report's listing chain
 * (ReportQueries::listingBase() and listingDetails()): that chain is the report's definition of a listing, which
 * leaves out the Assume Balance category and does not carry the audit state or the Authority to Sell. A person
 * asking "what is CEB-12345" means any listing they can see on the site. What is reused: RowHydrator for an
 * agent's facts, name and team (so an agent reads here as in the AI Report's drill lists), and TeamDirectory for
 * the members the AI Report credits to a team.
 */
final class FindService
{
    /** What can be found. */
    public const KINDS = ['agent', 'listing', 'team', 'event'];

    /** One letter would match half the company. */
    public const MIN_CHARS = 2;

    public const MAX_CHARS = 80;

    /**
     * A listing is looked for inside every listing's code, title and page address, which no index can serve, and
     * two letters match thousands of them: so it is asked for a little more than the others.
     */
    public const LISTING_MIN_CHARS = 3;

    /** The words of the text that are looked for (every one has to be found, so more of them only narrow it). */
    public const MAX_WORDS = 5;

    /** The most results in one answer; there is `more` when there were others. */
    public const LIMIT = 10;

    /** The events looked through before the upcoming ones are put first (a company has tens of them, not thousands). */
    private const EVENT_WINDOW = 200;

    private readonly RowHydrator $hydrator;

    /** @param  TeamDirectory  $teams  shared with the hydrator, so the team memberships are read once, not twice */
    public function __construct(ReportQueries $queries, private readonly TeamDirectory $teams)
    {
        $this->hydrator = new RowHydrator($queries, $teams);
    }

    /**
     * @return array{kind: string, count: int, more: bool, results: list<array<string, mixed>>, note?: string}
     *
     * @throws InvalidArgumentException when the kind is not one that can be found, or the text is too short or too long
     */
    public function find(string $kind, string $text): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('kind has to be one of: '.implode(', ', self::KINDS).'.');
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if (mb_strlen($text) < self::MIN_CHARS) {
            throw new InvalidArgumentException('Give at least '.self::MIN_CHARS.' characters of the name or code.');
        }

        if (mb_strlen($text) > self::MAX_CHARS) {
            throw new InvalidArgumentException('Give at most '.self::MAX_CHARS.' characters of the name or code.');
        }

        if ($kind === 'listing' && mb_strlen($text) < self::LISTING_MIN_CHARS) {
            throw new InvalidArgumentException('Give at least '.self::LISTING_MIN_CHARS.' characters of the listing\'s title or code.');
        }

        // Every finder returns up to LIMIT + 1 results: the extra one is how it knows there were more.
        $found = match ($kind) {
            'agent' => $this->agents($text),
            'listing' => $this->listings($text),
            'team' => $this->teamsNamed($text),
            'event' => $this->events($text),
        };

        $more = count($found) > self::LIMIT;
        $results = array_slice($found, 0, self::LIMIT);
        $answer = ['kind' => $kind, 'count' => count($results), 'more' => $more];

        if ($results === []) {
            $answer['note'] = $this->nothing($kind);
        } elseif ($more) {
            $answer['note'] = 'There are more matches than these '.self::LIMIT.'. More of the name, or the whole code, narrows them.';
        }

        return $answer + ['results' => $results];
    }

    // ── Agents ──────────────────────────────────────────────────────────────

    /**
     * Agents whose first name, last name or account name has every word of the text, active or not (an inactive or
     * deactivated agent is the one an admin most often has to find). Not agents that were deleted, and not people who
     * have left Filipino Homes.
     *
     * @return list<array<string, mixed>>
     */
    private function agents(string $text): array
    {
        $columns = ['agents.first_name', 'agents.last_name', 'u.name'];
        $query = DB::table('agents')
            ->leftJoin('users as u', 'u.id', '=', 'agents.user_id')
            ->whereNull('agents.deleted_at');

        LeftCompany::excludeAgents($query, 'agents.id');

        $this->everyWord($query, $this->words($text), $columns);
        $this->closestFirst($query, $columns, $text);

        $ids = $query
            ->orderBy('agents.first_name')->orderBy('agents.last_name')->orderBy('agents.id')
            ->limit(self::LIMIT + 1)
            ->pluck('agents.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $results = [];

        // The drill lists' own agent rows: name, team, office region, status and when they were last online.
        foreach ($this->hydrator->agents($ids) as $row) {
            $agent = $row['agent'];
            // The public profile is only there for an active agent (the website shows a notice for anyone else).
            $public = RecordLinks::agentIsPublic($row['status']);

            $results[] = [
                'id' => $agent['id'],
                'name' => $agent['name'],
                'status' => $row['status'],
                'team' => $agent['team'],
                'office_region' => $row['office'],
                'last_seen_online' => $row['last_online'] !== null ? substr((string) $row['last_online'], 0, 10) : null,
                // Where the admin opens the agent: their page in the admin, whatever their status.
                'link' => RecordLinks::agent(McpRole::Admin, $agent['id'], $agent['slug'], $public),
                'links' => [
                    'public' => RecordLinks::agentProfile($agent['id'], $agent['slug'], $public),
                    'admin' => McpLinks::agentPage(McpRole::Admin, $agent['id']),
                ],
            ];
        }

        return $results;
    }

    // ── Listings ────────────────────────────────────────────────────────────

    /**
     * Listings by code (an exact code first), then by words in the title, the address of the page or the code.
     * Any category, so an Assume Balance listing is found too; not a deleted listing, and not a listing of someone who
     * has left Filipino Homes.
     *
     * @return list<array<string, mixed>>
     */
    private function listings(string $text): array
    {
        $query = DB::table('listings')
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->leftJoin('categories', 'categories.id', '=', 'listings.category_id')
            ->leftJoin('property_attributes as pa', 'pa.id', '=', 'properties.property_attribute_id')
            ->leftJoin('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
            ->leftJoin('property_types as pt', 'pt.id', '=', 'pst.property_type_id')
            ->leftJoin('agents as a', 'a.id', '=', 'listings.agent_id')
            ->leftJoin('users as au', 'au.id', '=', 'a.user_id')
            ->whereNull('listings.deleted_at')
            ->whereNull('properties.deleted_at')
            // A listing whose property was marked deleted (a status, not a soft delete) is gone for everyone.
            ->where('properties.status', '!=', 'deleted');

        LeftCompany::excludeAgents($query, 'listings.agent_id');

        $this->everyWord($query, $this->words($text), ['listings.code', 'listings.name', 'listings.slug']);
        // A code is the only exact thing a listing has; its name is only ever part of one.
        $this->closestFirst($query, ['listings.code'], $text);

        $rows = $query
            ->orderByDesc('listings.id')
            ->limit(self::LIMIT + 1)
            ->get([
                'listings.id', 'listings.name', 'listings.slug', 'listings.code', 'listings.price', 'listings.visibility',
                'listings.verification_status', 'listings.audited_at', 'listings.agent_id',
                'properties.status', 'properties.has_ats_files', 'properties.ats_status', 'properties.ats_expiration_date',
                'categories.name as category', 'pt.name as type',
                'a.first_name as agent_first_name', 'a.last_name as agent_last_name', 'au.name as agent_user_name',
                // Whether the website lists it is the agent's state as much as the listing's own.
                'a.status as agent_status', 'a.deleted_at as agent_deleted_at',
            ]);

        return $rows->map(fn (object $row): array => $this->listingResult($row))->all();
    }

    /** @return array<string, mixed> */
    private function listingResult(object $row): array
    {
        // The photos are left out (null): an answer names things, it does not show them.
        $agent = $this->hydrator->agentCell($row->agent_id, $row->agent_first_name, $row->agent_last_name, $row->agent_user_name, null, null);
        // The website's own rule: public, and its agent active and not deleted.
        $onWebsite = RecordLinks::onWebsite($row->visibility, $row->agent_status, $row->agent_deleted_at);

        return [
            'id' => (int) $row->id,
            'name' => $row->name,
            'code' => $row->code,
            'price' => $this->money($row->price),
        ] + ($row->category === AssumeDetail::CATEGORY_NAME ? ['price_note' => 'Only the cash-out the buyer pays up front.'] : []) + [
            'category' => $row->category,
            'type' => $row->type,
            'status' => $row->status,
            'visibility' => $row->visibility,
            'agent' => $agent === null ? null : [
                'id' => $agent['id'],
                'name' => $agent['name'],
                'team' => $agent['team'],
                'link' => RecordLinks::agent(McpRole::Admin, $agent['id'], $agent['slug'], RecordLinks::agentIsPublic($row->agent_status, $row->agent_deleted_at)),
            ],
            'audit' => [
                'status' => $row->verification_status ?? 'not audited',
                'audited_on' => $this->day($row->audited_at),
            ],
            'ats' => $this->ats($row),
            // Where the admin opens it: its public page while it is on the website, else the read view of it in the admin.
            'link' => RecordLinks::listing(McpRole::Admin, (int) $row->id, (string) $row->slug, $onWebsite),
            'links' => [
                // A listing that is not on the website (private, or its agent is not active) has no page to share.
                'public' => RecordLinks::listingPublicPage((string) $row->slug, $onWebsite),
                // The form that changes it.
                'admin' => McpLinks::listingEdit(McpRole::Admin, (int) $row->id),
            ],
        ];
    }

    /**
     * The Authority to Sell as the AI Report counts it: it only counts when a file was uploaded
     * (properties.has_ats_files), because every property starts with the status "approve".
     *
     * @return array{status: string, expires_on: string|null}
     */
    private function ats(object $row): array
    {
        if (! (bool) $row->has_ats_files) {
            return ['status' => 'none', 'expires_on' => null];
        }

        return [
            'status' => match ($row->ats_status) {
                'approve' => 'approved',
                null => 'unknown',
                default => (string) $row->ats_status,
            },
            'expires_on' => $row->ats_expiration_date !== null ? substr((string) $row->ats_expiration_date, 0, 10) : null,
        ];
    }

    // ── Teams ───────────────────────────────────────────────────────────────

    /**
     * Teams by name, active or not (the status is in the answer).
     *
     * @return list<array<string, mixed>>
     */
    private function teamsNamed(string $text): array
    {
        $query = DB::table('teams');

        $this->everyWord($query, $this->words($text), ['teams.name']);
        $this->closestFirst($query, ['teams.name'], $text);

        $rows = $query->orderBy('teams.name')->orderBy('teams.id')->limit(self::LIMIT + 1)->get(['teams.id', 'teams.name', 'teams.status']);

        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->pluck('id')->map(fn ($id): int => (int) $id)->all();

        // The roster is what the Teams page shows: active places in the team, of agents that still exist and are still
        // with Filipino Homes.
        $roster = LeftCompany::excludeAgents(DB::table('team_agents as ta')
            ->join('agents as a', 'a.id', '=', 'ta.agent_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->whereIn('ta.team_id', $ids)
            ->where('ta.status', 'active')
            ->whereNull('a.deleted_at'), 'ta.agent_id')
            ->orderBy('ta.id')
            ->get(['ta.team_id', 'ta.agent_id', 'ta.is_leader', 'a.first_name', 'a.last_name', 'u.name as user_name']);

        return $rows->map(function (object $row) use ($roster): array {
            $team = $roster->where('team_id', $row->id);
            $leaders = $team->where('is_leader', true)->map(
                fn (object $member): string => (string) ($this->hydrator->agentCell($member->agent_id, $member->first_name, $member->last_name, $member->user_name, null, null)['name'] ?? ''),
            )->filter()->unique()->values();

            return [
                'id' => (int) $row->id,
                'name' => $row->name,
                'status' => $row->status,
                'leader' => $leaders->isEmpty() ? null : $leaders->implode(', '),
                'members' => $team->pluck('agent_id')->unique()->count(),
                // The AI Report credits an agent who sits in two teams to the lower-numbered one only.
                'members_in_report_numbers' => count($this->teams->members((int) $row->id)),
                // A team has no page of its own: its people are on the Agents page, narrowed to it.
                'link' => RecordLinks::team(McpRole::Admin, (int) $row->id, $row->name === null ? null : (string) $row->name),
                // Where teams are made and changed.
                'links' => ['admin' => McpLinks::adminTeams()],
            ];
        })->values()->all();
    }

    // ── Events ──────────────────────────────────────────────────────────────

    /**
     * Company events by title, live ones only (a deleted event is gone from the admin's page too). Those still to
     * come first, the soonest first, then the ones that are over, the latest first: what an admin looking for
     * "the open house" most likely means. Not an event hosted by someone who has left Filipino Homes.
     *
     * @return list<array<string, mixed>>
     */
    private function events(string $text): array
    {
        $query = CompanyEvent::query()->live()->withHost();

        LeftCompany::excludeAgents($query, 'company_events.agent_id');

        $this->everyWord($query, $this->words($text), ['company_events.title']);

        $events = $query->orderByDesc('starts_at')->orderByDesc('id')->limit(self::EVENT_WINDOW)->get();
        $ahead = $events->reject(fn (CompanyEvent $event): bool => $event->isPast())->sortBy(fn (CompanyEvent $event): int => $event->starts_at->getTimestamp());
        $over = $events->filter(fn (CompanyEvent $event): bool => $event->isPast());

        return $ahead->values()->concat($over->values())
            ->take(self::LIMIT + 1)
            ->map(fn (CompanyEvent $event): array => $this->eventResult($event))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function eventResult(CompanyEvent $event): array
    {
        // Where an agent's event is shown now (a company event is on the events page, and reads no setting).
        $placement = app(AgentEventPlacement::class);
        $where = $placement->effective($event);

        return [
            'id' => (int) $event->id,
            'name' => $event->title,
            'starts_at' => EventClock::iso($event, $event->starts_at),
            'ends_at' => EventClock::iso($event, $event->ends_at),
            'when' => $event->isPast() ? 'over' : ($event->starts_at->lessThanOrEqualTo(Carbon::now()) ? 'happening now' : 'upcoming'),
            'place' => $event->place,
            // Live is every event found here; whether the public can see it is a switch of its own, and an agent's event also needs a page to show it.
            'shown_on_website' => (bool) $event->is_public && $placement->reachable($where),
            'registration_open' => (bool) $event->registration_open,
            'capacity' => $event->capacity,
            // Where the admin opens it: the event's own editor.
            'link' => RecordLinks::companyEvent(McpRole::Admin, (int) $event->id, $event->slug === null ? null : (string) $event->slug, (bool) $event->is_public),
            'links' => [
                // Nobody can open the address of an event that is not public yet; an agent's follows where it is shown.
                'public' => RecordLinks::eventPublicPage($event->slug === null ? null : (string) $event->slug, (bool) $event->is_public, $where),
                'admin' => McpLinks::adminEvents(),
            ],
        ];
    }

    // ── Matching ────────────────────────────────────────────────────────────

    /**
     * Every word of the text has to be in one of the columns (so "maria santos" finds Maria Santos, and
     * "santos maria" does too), and a word is part of a name, never a pattern: the % and _ a person types are
     * ordinary characters here.
     *
     * @param  list<string>  $words
     * @param  list<string>  $columns  names of columns of our own, never anything a caller sent
     */
    private function everyWord(Builder|EloquentBuilder $query, array $words, array $columns): void
    {
        foreach ($words as $word) {
            $like = $this->like($word);

            $query->where(function (Builder|EloquentBuilder $any) use ($columns, $like): void {
                foreach ($columns as $column) {
                    $any->orWhereRaw("{$column} like ? escape '!'", [$like]);
                }
            });
        }
    }

    /**
     * The closest match first: the text is a whole name or code (0), the start of one (1), or only part of one (2).
     * Written for both MySQL and SQLite (the tests), which is why it is plain comparisons and no string functions
     * beyond lower().
     *
     * @param  list<string>  $columns
     */
    private function closestFirst(Builder $query, array $columns, string $text): void
    {
        $exact = implode(' or ', array_map(fn (string $column): string => "lower({$column}) = ?", $columns));
        $start = implode(' or ', array_map(fn (string $column): string => "lower({$column}) like ? escape '!'", $columns));

        $query->orderByRaw(
            "case when {$exact} then 0 when {$start} then 1 else 2 end",
            [
                ...array_fill(0, count($columns), mb_strtolower($text)),
                ...array_fill(0, count($columns), $this->like($text, anywhere: false)),
            ],
        );
    }

    /** A LIKE pattern for a word, with `!` as the escape character (the one that is the same in MySQL and SQLite). */
    private function like(string $word, bool $anywhere = true): string
    {
        return ($anywhere ? '%' : '').str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($word)).'%';
    }

    /**
     * The first MAX_WORDS words of the text, which is at most MAX_CHARS long, so it cannot make an enormous query.
     *
     * @return list<string>
     */
    private function words(string $text): array
    {
        return array_slice(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, self::MAX_WORDS);
    }

    private function nothing(string $kind): string
    {
        return match ($kind) {
            'agent' => 'No agent has a first name, last name or account name that contains every word of that text.',
            'listing' => 'No listing has a code, title or page address that contains every word of that text.',
            'team' => 'No team has a name that contains every word of that text.',
            'event' => 'No company event has a title that contains every word of that text.',
        };
    }

    // ── Values ──────────────────────────────────────────────────────────────

    /** A price as a number, without the cents when there are none. */
    private function money(mixed $price): int|float|null
    {
        if ($price === null || ! is_numeric($price)) {
            return null;
        }

        $price = (float) $price;

        return $price === floor($price) ? (int) $price : round($price, 2);
    }

    /** A timestamp stored in UTC as the Manila day it falls on. */
    private function day(mixed $stamp): ?string
    {
        return $stamp === null || $stamp === '' ? null : Carbon::parse((string) $stamp, 'UTC')->setTimezone(ReportRange::TZ)->toDateString();
    }
}
