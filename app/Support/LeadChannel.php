<?php

namespace App\Support;

use App\Models\Chat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Where an inquiry came from: the marketing channel of the visit behind it, saved on the chat (chats.lead_channel).
 *
 * The visits log (POST /track/visit) already classifies every arrival with ChannelMatcher; this carries that answer onto
 * the inquiry, in two ways:
 *   - the BROWSER sends the visitor's first and last outside arrival with the inquiry (fromPayload), so the answer does
 *     not depend on a visit row having been written, or on an ad blocker leaving /track/visit alone;
 *   - when it sends nothing (an old cached copy of the website), the visits log is asked instead (fromVisits).
 *
 * The channel a report leads with is the LAST non-direct arrival: it is what actually brought them to this inquiry. The
 * FIRST arrival is kept beside it (lead_first_channel). A last touch more than LAST_TOUCH_MAX_DAYS old is not what brought
 * someone back today, so it reads as direct.
 *
 * Privacy: only the referrer HOST is kept, never a full address; landing paths lose their query string.
 */
final class LeadChannel
{
    /** A last touch older than this reads as a return visit from a bookmark or memory: direct. */
    public const LAST_TOUCH_MAX_DAYS = 30;

    /** Shown in reports and the chat panel. Unknown keys fall back to a capitalised key. */
    private const LABELS = [
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
        'tiktok' => 'TikTok',
        'twitter' => 'X / Twitter',
        'youtube' => 'YouTube',
        'google' => 'Google',
        'bing' => 'Bing',
        'chatgpt' => 'ChatGPT',
        'perplexity' => 'Perplexity',
        'gemini' => 'Gemini',
        'copilot' => 'Copilot',
        'claude' => 'Claude',
        'meta-ai' => 'Meta AI',
        'deepseek' => 'DeepSeek',
        'grok' => 'Grok',
        'mistral' => 'Mistral',
        'ai' => 'AI (other)',
        'email' => 'Email',
        'referral' => 'Other website',
        'direct' => 'Direct',
    ];

    private static bool $ready = false;

    /**
     * Whether this host has the columns. Remembered only when TRUE: php-fpm workers outlive the migration, and a
     * remembered "no" would keep every inquiry unrecorded until they were restarted.
     */
    public static function ready(): bool
    {
        if (self::$ready) {
            return true;
        }

        try {
            return self::$ready = Schema::hasColumn('chats', 'lead_channel');
        } catch (Throwable) {
            return false;
        }
    }

    /** For tests: forget a remembered "ready" so a table built or dropped in a test is seen. */
    public static function forget(): void
    {
        self::$ready = false;
    }

    public static function label(?string $channel): ?string
    {
        $channel = trim((string) $channel);

        if ($channel === '') {
            return null;
        }

        return self::LABELS[$channel] ?? ucfirst($channel);
    }

    /** Whether a referrer host is this website itself (or a subdomain of it): not an outside arrival. */
    public static function isOwnHost(?string $host): bool
    {
        $host = self::bareHost($host);

        if ($host === '') {
            return false;
        }

        foreach (self::ownDomains() as $own) {
            if ($host === $own || str_ends_with($host, '.'.$own)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function ownDomains(): array
    {
        $configured = self::bareHost((string) parse_url((string) config('services.frontend.url', 'https://filipinohomes.com'), PHP_URL_HOST));

        return array_values(array_unique(array_filter(['filipinohomes.com', $configured])));
    }

    private static function bareHost(?string $host): string
    {
        $host = strtolower(trim((string) $host));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    // ── From what the browser sent ──────────────────────────────────────────

    /**
     * The channels the browser's own record gives, or null when it carried no touch at all.
     *
     * @param  array<string, mixed>  $lead  {visitor_id, first: {...}, last: {...}} — each touch: utm_source, utm_medium,
     *                                      utm_campaign, click_id, referrer_host, landing_path, at
     * @return array{channel: string, first_channel: ?string, campaign: ?string, detail: array<string, mixed>}|null
     */
    public static function fromPayload(array $lead, ?Carbon $now = null): ?array
    {
        $now ??= now();
        $first = self::touch($lead['first'] ?? null);
        $last = self::touch($lead['last'] ?? null);

        if ($first === null && $last === null) {
            return null;
        }

        // A stale last touch is a return visit: direct. When the browser sent only one touch, that one is both.
        $lastChannel = $last === null ? null : (self::isStale($last['at'] ?? null, $now) ? 'direct' : self::channelOf($last));
        $firstChannel = $first === null ? null : self::channelOf($first);
        $channel = $lastChannel ?? $firstChannel;

        return [
            'channel' => $channel ?? 'direct',
            'first_channel' => $firstChannel ?? $channel,
            'campaign' => self::cut($last['utm_campaign'] ?? $first['utm_campaign'] ?? null, 191),
            'detail' => array_filter([
                'via' => 'browser',
                'visitor_id' => self::visitorId($lead['visitor_id'] ?? null),
                'last' => $last,
                'first' => $first,
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * One touch, cleaned: every field trimmed and length-capped, the referrer reduced to its host, the landing path to
     * its path. Null when nothing usable is left.
     *
     * @return array<string, string>|null
     */
    private static function touch(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $at = self::date($raw['at'] ?? null);
        $out = array_filter([
            'utm_source' => self::cut($raw['utm_source'] ?? null, 128),
            'utm_medium' => self::cut($raw['utm_medium'] ?? null, 128),
            'utm_campaign' => self::cut($raw['utm_campaign'] ?? null, 191),
            // The click-id's NAME (fbclid, gclid…), which is all the channel needs: never the id itself.
            'click_id' => self::clickId($raw['click_id'] ?? null),
            'referrer_host' => self::host($raw['referrer_host'] ?? null),
            'landing_path' => self::path($raw['landing_path'] ?? null),
        ], fn ($v) => $v !== null && $v !== '');

        // Our own pages are not an arrival: a referrer that is this site says nothing about where they came from.
        if (isset($out['referrer_host']) && self::isOwnHost($out['referrer_host'])) {
            unset($out['referrer_host']);
        }

        if ($out === []) {
            // No signal at all is still a touch when the browser dated it: a direct arrival.
            return $at !== null ? ['at' => $at] : null;
        }

        return $at !== null ? $out + ['at' => $at] : $out;
    }

    /** @param  array<string, string>  $touch */
    private static function channelOf(array $touch): string
    {
        $host = $touch['referrer_host'] ?? '';

        // ChannelMatcher reads the host out of a full address; a bare host parses as a path and reads as direct.
        return ChannelMatcher::resolve(
            $touch['utm_source'] ?? null,
            $touch['click_id'] ?? null,
            $host === '' ? null : 'https://'.$host,
        );
    }

    /** When a touch happened, as an ISO date; null when the browser sent something that is not a date. */
    private static function date(mixed $value): ?string
    {
        $text = self::cut($value, 40);

        if ($text === null) {
            return null;
        }

        try {
            return Carbon::parse($text)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    private static function isStale(?string $at, Carbon $now): bool
    {
        if ($at === null || $at === '') {
            return false;
        }

        try {
            return Carbon::parse($at)->lt($now->copy()->subDays(self::LAST_TOUCH_MAX_DAYS));
        } catch (Throwable) {
            return false;
        }
    }

    // ── From the visits log ─────────────────────────────────────────────────

    /**
     * The channels the visits log gives for a visitor and/or account, as of $before. Rows that say nothing are left out:
     * a plain direct arrival, and a "referral" whose referrer was this website (new tabs used to report our own pages).
     *
     * @return array{channel: string, first_channel: ?string, campaign: ?string, detail: array<string, mixed>}|null
     */
    public static function fromVisits(?string $visitorId, ?int $userId, ?Carbon $before = null): ?array
    {
        $visitorId = self::visitorId($visitorId);

        if ($visitorId === null && ! $userId) {
            return null;
        }

        $before ??= now();

        try {
            $query = fn () => DB::table('visits')
                ->where('created_at', '<=', $before->toDateTimeString())
                ->where(function ($w) use ($visitorId, $userId) {
                    if ($visitorId !== null) {
                        $w->orWhere('visitor_id', $visitorId);
                    }
                    if ($userId) {
                        $w->orWhere('user_id', $userId);
                    }
                })
                ->select(['id', 'channel', 'utm_source', 'utm_medium', 'utm_campaign', 'referrer', 'landing_path', 'created_at']);

            // A visitor has one row per channel per day; the first and last few dozen are all either end needs.
            $earliest = $query()->orderBy('id')->limit(50)->get();
            $latest = $query()->orderByDesc('id')->limit(50)->get()->reverse()->values();
        } catch (Throwable) {
            return null;
        }

        if ($earliest->isEmpty()) {
            return null;
        }

        $real = fn ($row) => self::visitSaysSomething($row);
        $firstReal = $earliest->first($real);
        $lastReal = $latest->last($real);

        if ($firstReal === null || $lastReal === null) {
            // They visited, and nothing about it says where from.
            return ['channel' => 'direct', 'first_channel' => 'direct', 'campaign' => null, 'detail' => ['via' => 'visits', 'visitor_id' => $visitorId]];
        }

        $stale = Carbon::parse($lastReal->created_at)->lt($before->copy()->subDays(self::LAST_TOUCH_MAX_DAYS));

        return [
            'channel' => $stale ? 'direct' : (string) $lastReal->channel,
            'first_channel' => (string) $firstReal->channel,
            'campaign' => self::cut($lastReal->utm_campaign, 191),
            'detail' => array_filter([
                'via' => 'visits',
                'visitor_id' => $visitorId,
                'last' => self::visitTouch($lastReal),
                'first' => self::visitTouch($firstReal),
            ], fn ($v) => $v !== null),
        ];
    }

    private static function visitSaysSomething(object $row): bool
    {
        $channel = (string) $row->channel;

        if ($channel === '' || $channel === 'direct') {
            return false;
        }

        // The own-site "referral" rows: a new tab opened from one of our pages reported that page as the referrer.
        if ($channel === 'referral' && trim((string) $row->utm_source) === '' && self::isOwnHost((string) parse_url((string) $row->referrer, PHP_URL_HOST))) {
            return false;
        }

        return true;
    }

    /** @return array<string, string> */
    private static function visitTouch(object $row): array
    {
        return array_filter([
            'utm_source' => self::cut($row->utm_source, 128),
            'utm_medium' => self::cut($row->utm_medium, 128),
            'utm_campaign' => self::cut($row->utm_campaign, 191),
            'referrer_host' => self::host($row->referrer),
            'landing_path' => self::path($row->landing_path),
            'at' => $row->created_at ? Carbon::parse($row->created_at)->toIso8601String() : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    // ── Saving it ───────────────────────────────────────────────────────────

    /**
     * Save the channels on an inquiry, from the browser's record or, failing that, the visits log. Writes nothing when the
     * chat already has a channel (a re-inquiry keeps its first one) and NEVER throws: an inquiry must not fail over where it
     * came from, so a missing column, a malformed payload and any database error all end here.
     */
    public static function stamp(Chat $chat, mixed $lead, ?int $userId = null): void
    {
        try {
            if (! self::ready() || ! empty($chat->getAttribute('lead_channel'))) {
                return;
            }

            $lead = is_array($lead) ? $lead : [];
            $found = self::fromPayload($lead);

            if ($found === null) {
                $visitorId = self::visitorId($lead['visitor_id'] ?? null) ?? self::userVisitorId($userId ?? (int) $chat->user_id);
                $found = self::fromVisits($visitorId, $userId ?? (int) $chat->user_id, now());
            }

            if ($found === null) {
                return;
            }

            self::write($chat, $found);
        } catch (Throwable $e) {
            Log::warning('Inquiry lead channel not recorded', ['chat_id' => $chat->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Write the lead columns of one chat, only while it has none (atomic: two writers cannot both win). Returns whether this
     * call wrote them. Used by the inquiry itself and by the backfill.
     *
     * @param  array{channel: string, first_channel: ?string, campaign: ?string, detail: array<string, mixed>}  $found
     */
    public static function write(Chat $chat, array $found): bool
    {
        $columns = [
            'lead_channel' => $found['channel'],
            'lead_first_channel' => $found['first_channel'],
            'lead_campaign' => $found['campaign'],
            'lead_detail' => json_encode($found['detail'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];

        $written = DB::table('chats')->where('id', $chat->id)->whereNull('lead_channel')->update($columns) > 0;

        if ($written) {
            // So the response of this very request carries it, without a second read.
            $chat->forceFill(['lead_channel' => $found['channel'], 'lead_first_channel' => $found['first_channel'], 'lead_campaign' => $found['campaign'], 'lead_detail' => $found['detail']])->syncOriginal();
        }

        return $written;
    }

    /** The visitor id stamped on an account at signup (users.visitor_id), when the column exists. */
    public static function userVisitorId(?int $userId): ?string
    {
        if (! $userId) {
            return null;
        }

        try {
            if (! Schema::hasColumn('users', 'visitor_id')) {
                return null;
            }

            return self::visitorId(DB::table('users')->where('id', $userId)->value('visitor_id'));
        } catch (Throwable) {
            return null;
        }
    }

    // ── Cleaning ────────────────────────────────────────────────────────────

    private static function visitorId(mixed $value): ?string
    {
        $id = self::cut($value, 64);

        return $id !== null && preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1 ? $id : null;
    }

    private static function clickId(mixed $value): ?string
    {
        $name = strtolower(trim((string) (is_scalar($value) ? $value : '')));

        return preg_match('/^[a-z]{3,12}$/', $name) === 1 ? $name : null;
    }

    /** A referrer reduced to its host: a full address loses its path and query, a bare host is kept. */
    private static function host(mixed $value): ?string
    {
        $value = self::cut($value, 253);

        if ($value === null) {
            return null;
        }

        $host = str_contains($value, '/') ? (string) parse_url($value, PHP_URL_HOST) : $value;
        $host = strtolower(trim($host));

        return $host !== '' && preg_match('/^[a-z0-9._-]+$/', $host) === 1 ? $host : null;
    }

    /** A landing page as its path alone: no query string, no fragment, no host. */
    private static function path(mixed $value): ?string
    {
        $value = self::cut($value, 512);

        if ($value === null) {
            return null;
        }

        $path = (string) parse_url($value, PHP_URL_PATH);

        return $path === '' ? null : substr('/'.ltrim($path, '/'), 0, 191);
    }

    private static function cut(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
