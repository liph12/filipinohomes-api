<?php

namespace App\Services\Dashboard;

use App\Support\LeadChannel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Counts the views of an agent's pages for their dashboard, per Philippine day:
 *
 *   - agent_view_days    : views of their public profile and of their website ("Profile views",
 *                          "Website views"), and the clicks on their profile (a count of its own, see
 *                          PROFILE_CLICK); a listing's daily views live in listing_view_days;
 *   - agent_view_sources : for all three — listings, profile, website — where each view's visitor
 *                          came from ("Traffic Source").
 *
 * A VIEW counts once per device per day and never for a crawler. A CLICK is its own count and is not limited: every
 * one a person makes is counted (a crawler's never). The visitor's channel is the one
 * an inquiry of theirs would carry (LeadChannel: the browser's last outside arrival, "direct" when
 * it has none or it is over 30 days old). Counting must not get in a visitor's way: a failed write
 * is swallowed, and so is a table not existing yet (deployed before the migration ran).
 */
class AgentViewDays
{
    public const LISTING = 'listing';

    public const PROFILE = 'profile';

    public const WEBSITE = 'website';

    /**
     * Not a view: a tap on the agent's card in the agents directory (Profile, WhatsApp, Message) or on a contact
     * button of their profile page. Kept in agent_view_days under its own surface, so it is never summed into the
     * profile's views, and never filed under a traffic source. The website's clicks are page_builder.clicks.
     */
    public const PROFILE_CLICK = 'profile_click';

    private const TZ = 'Asia/Manila';

    /** User agents that are a program, not a person looking at the page. */
    private const BOTS = '~bot[/\s;)]|bot$|crawl|spider|slurp|headlesschrome|lighthouse|pagespeed|facebookexternalhit|chatgpt-user|python-requests|curl/|wget~i';

    /** @var array<string, bool> */
    private array $ready = [];

    /**
     * Whether this is a person's first look at `$what` today — false for a crawler and for a visitor
     * who already looked. Remembers the look, so ask once per view.
     */
    public function firstToday(Request $request, string $what): bool
    {
        if ($this->isBot($request)) {
            return false;
        }

        $now = now(self::TZ);

        // add() is atomic: two tabs opening at once count once.
        return Cache::add($this->visitor($request)."_{$what}_{$now->toDateString()}", true, $now->copy()->endOfDay());
    }

    /** Counts a view of the agent's profile or website, unless this visitor already viewed it today. */
    public function recordOncePerDay(Request $request, int $agentId, string $surface): bool
    {
        return $this->firstToday($request, "agent_{$agentId}_{$surface}") && $this->record($request, $agentId, $surface);
    }

    /** A person, not a crawler: whose clicks count (every one of them; only views are limited to one a day). */
    public function isPerson(Request $request): bool
    {
        return ! $this->isBot($request);
    }

    /** Counts a click on the agent's profile card or contact buttons: every click of a person, never a crawler's. */
    public function recordClick(Request $request, int $agentId): bool
    {
        return $this->isPerson($request)
            && $this->bump('agent_view_days', ['date' => $this->today(), 'agent_id' => $agentId, 'surface' => self::PROFILE_CLICK]);
    }

    /**
     * Adds one view of the agent's profile or website to today's count, and to its visitor's channel.
     * The caller has already decided this visitor counts today.
     */
    public function record(Request $request, int $agentId, string $surface): bool
    {
        if ($this->isBot($request)) {
            return false;
        }

        $counted = $this->bump('agent_view_days', ['date' => $this->today(), 'agent_id' => $agentId, 'surface' => $surface]);
        $this->recordSource($request, $agentId, $surface);

        return $counted;
    }

    /**
     * Counts a view of a listing: the listing's running total, its day, and — for the agent's
     * dashboard — its visitor's channel. The caller has already decided this visitor counts today.
     */
    public function recordListing(Request $request, int $listingId, ?int $agentId): void
    {
        try {
            // The query builder, not the model: no updated_at, no audit row for a view.
            DB::table('listings')->where('id', $listingId)->increment('clicks');
        } catch (\Throwable $e) {
            report($e);
        }
        $this->bump('listing_view_days', ['date' => $this->today(), 'listing_id' => $listingId]);

        if ($agentId) {
            $this->recordSource($request, $agentId, self::LISTING);
        }
    }

    /** Adds one view to its visitor's channel for that agent's listings, profile or website today. */
    public function recordSource(Request $request, int $agentId, string $surface): void
    {
        $this->bump('agent_view_sources', [
            'date' => $this->today(), 'agent_id' => $agentId, 'surface' => $surface, 'channel' => $this->channel($request),
        ]);
    }

    /**
     * One agent's views per day between two dates (inclusive).
     *
     * @return array<string, array<string, int>> surface → date → views
     */
    public function perDay(int $agentId, string $from, string $to): array
    {
        $out = [];
        if (! $this->ready('agent_view_days')) {
            return $out;
        }

        $rows = DB::table('agent_view_days')->where('agent_id', $agentId)->whereBetween('date', [$from, $to])->get(['date', 'surface', 'views']);
        foreach ($rows as $r) {
            $out[$r->surface][substr((string) $r->date, 0, 10)] = (int) $r->views;
        }

        return $out;
    }

    /** Every view of one agent's profile or website counted so far. */
    public function total(int $agentId, string $surface): int
    {
        return $this->ready('agent_view_days')
            ? (int) DB::table('agent_view_days')->where('agent_id', $agentId)->where('surface', $surface)->sum('views')
            : 0;
    }

    /** The first day anything was counted for that surface — when its history starts. */
    public function since(string $surface): ?string
    {
        $date = $this->ready('agent_view_days') ? DB::table('agent_view_days')->where('surface', $surface)->min('date') : null;

        return $date !== null ? substr((string) $date, 0, 10) : null;
    }

    /**
     * One agent's views by channel between two dates (inclusive).
     *
     * @return array<string, array<string, int>> surface → channel → views
     */
    public function sources(int $agentId, string $from, string $to): array
    {
        $out = [];
        if (! $this->ready('agent_view_sources')) {
            return $out;
        }

        $rows = DB::table('agent_view_sources')->where('agent_id', $agentId)->whereBetween('date', [$from, $to])
            ->selectRaw('surface, channel, SUM(views) as views')->groupBy('surface', 'channel')->get();
        foreach ($rows as $r) {
            $out[$r->surface][$r->channel] = (int) $r->views;
        }

        return $out;
    }

    /** The first day any view's source was recorded — when "Traffic Source" starts. */
    public function sourcesSince(): ?string
    {
        $date = $this->ready('agent_view_sources') ? DB::table('agent_view_sources')->min('date') : null;

        return $date !== null ? substr((string) $date, 0, 10) : null;
    }

    /** Adds one to the row with this key, making the row when it is the day's first. */
    private function bump(string $table, array $key): bool
    {
        try {
            if (DB::table($table)->where($key)->increment('views') === 0) {
                try {
                    DB::table($table)->insert($key + ['views' => 1]);
                } catch (UniqueConstraintViolationException) {
                    // Someone else made the row in between.
                    DB::table($table)->where($key)->increment('views');
                }
            }
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    private function today(): string
    {
        return now(self::TZ)->toDateString();
    }

    private function ready(string $table): bool
    {
        return $this->ready[$table] ??= Schema::hasTable($table);
    }

    private function isBot(Request $request): bool
    {
        $ua = (string) $request->userAgent();

        return $ua === '' || preg_match(self::BOTS, $ua) === 1;
    }

    /**
     * Who is looking: the device, by the id its browser sends. The id alone, not the id and the address: a phone that
     * moves from Wi-Fi to mobile data is still the one device and counts once that day. Only a caller that sends no
     * id (an old page, an old app) falls back to its address and browser.
     */
    private function visitor(Request $request): string
    {
        $deviceId = $request->input('device_id') ?? $request->header('X-Device-Id') ?? $request->cookie('device_id');
        if ($deviceId) {
            return 'dev_'.substr((string) $deviceId, 0, 64);
        }

        return 'guest_'.substr(hash('sha256', $request->ip().'|'.$request->userAgent()), 0, 32);
    }

    /** Where this visitor came from, as the page reported it (`lead`, what an inquiry sends too). */
    private function channel(Request $request): string
    {
        $lead = $request->input('lead');
        $channel = is_array($lead) ? (LeadChannel::fromPayload($lead)['channel'] ?? null) : null;

        return substr(trim((string) $channel), 0, 32) ?: 'direct';
    }
}
