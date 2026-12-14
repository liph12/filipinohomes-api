<?php

namespace App\Services\Listing;

use App\Models\Listing;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "You replied 'sold na' on this listing. Is it sold?": the question My Listings asks an agent about their own
 * listings, from the replies the hourly scan already found (listing_sold_claims, see SoldClaimScanner).
 *
 * Asked only when it is the agent's own words about their own listing: a STRONG claim (sold, rented, taken; "reserved"
 * is medium and is not asked about), written by the agent themself (the scan also keeps what an admin or a team
 * leader answered for them), in the last 30 days, on a listing that is still active, in a message that is still there
 * and a chat that still exists (the same conditions the AI Report counts a claim under, ReportQueries::claims).
 *
 * The two answers: "Mark sold" is the ordinary status change (ListingStatusChanger), after which the claim stops
 * counting by itself. "Still available" is dismiss() here: it stamps the listing's open claims, so the question is
 * not asked again until a LATER reply says sold again. The stamp is kept, never deleted, so the admin's report can
 * still show what was said and that the agent answered.
 */
final class SoldClaimPrompts
{
    /** How far back a reply is still worth asking about. */
    public const DAYS = 30;

    /** The most listings asked about at once. */
    public const MAX = 5;

    private const LIVE = ['active', 'updated'];

    private const CLOSED = ['sold', 'rented', 'leased'];

    /**
     * Whether an answer can be kept: the two columns come with a migration that is run by hand after the code is
     * live. Asked each time, not remembered, so the first request after the migration already sees them.
     */
    public static function canDismiss(): bool
    {
        return Schema::hasTable('listing_sold_claims') && Schema::hasColumn('listing_sold_claims', 'dismissed_at');
    }

    /**
     * The listings to ask this person about, newest reply first, one row a listing.
     *
     * @return list<array{listing_id: int, name: ?string, code: ?string, slug: ?string, photo: ?string, category: ?string, phrase: string, snippet: string, said_at: string, chat_id: int, message_id: int}>
     */
    public function forUser(User $user): array
    {
        if (! Schema::hasTable('listing_sold_claims')) {
            return [];
        }

        $agentIds = DB::table('agents')->where('user_id', $user->id)->whereNull('deleted_at')->pluck('id')->all();

        if ($agentIds === []) {
            return [];
        }

        $query = DB::table('listing_sold_claims as sc')
            ->join('listings as l', 'l.id', '=', 'sc.listing_id')
            ->join('properties as p', 'p.id', '=', 'l.property_id')
            ->join('messages as m', function ($join) {
                $join->on('m.id', '=', 'sc.message_id')->whereIn('m.status', self::LIVE);
            })
            ->join('chats as ch', function ($join) {
                $join->on('ch.id', '=', 'sc.chat_id')->whereNull('ch.deleted_at');
            })
            ->leftJoin('categories as cat', 'cat.id', '=', 'l.category_id')
            ->whereIn('l.agent_id', $agentIds)
            ->whereNull('l.deleted_at')
            ->whereNull('p.deleted_at')
            ->where(fn ($w) => $w->whereNull('p.status')->orWhereNotIn('p.status', self::CLOSED))
            ->where('sc.tier', 'strong')
            ->where('sc.speaker_user_id', $user->id)
            ->where('sc.said_at', '>=', Carbon::now()->subDays(self::DAYS)->utc()->format('Y-m-d H:i:s'));

        // Before the migration there is no answer to respect: every claim is still a question.
        if (self::canDismiss()) {
            $query->whereNull('sc.dismissed_at');
        }

        $rows = $query
            ->orderByDesc('sc.said_at')
            ->orderByDesc('sc.id')
            // A listing can carry several replies; a few dozen rows always hold the five newest listings.
            ->limit(200)
            ->get([
                'sc.listing_id', 'sc.chat_id', 'sc.message_id', 'sc.phrase', 'sc.snippet', 'sc.said_at',
                'l.name', 'l.code', 'l.slug', 'l.featured_photo', 'cat.name as category',
            ]);

        $out = [];

        foreach ($rows as $row) {
            $id = (int) $row->listing_id;

            if (isset($out[$id])) {
                continue;
            }

            $out[$id] = [
                'listing_id' => $id,
                'name' => $row->name,
                'code' => $row->code,
                'slug' => $row->slug,
                'photo' => self::firstPhoto($row->featured_photo),
                'category' => $row->category,
                'phrase' => (string) $row->phrase,
                'snippet' => (string) $row->snippet,
                'said_at' => Carbon::parse((string) $row->said_at, 'UTC')->toIso8601String(),
                'chat_id' => (int) $row->chat_id,
                // The reply itself: "View conversation" opens the chat on it.
                'message_id' => (int) $row->message_id,
            ];

            if (count($out) === self::MAX) {
                break;
            }
        }

        return array_values($out);
    }

    /**
     * "Still available": every claim on the listing that has no answer yet gets this one. Returns how many rows.
     */
    public function dismiss(Listing $listing, User $by): int
    {
        return DB::table('listing_sold_claims')
            ->where('listing_id', $listing->id)
            ->whereNull('dismissed_at')
            ->update(['dismissed_at' => Carbon::now()->utc()->format('Y-m-d H:i:s'), 'dismissed_by' => $by->id]);
    }

    /** The first photo of a listing's featured_photo column, which holds one address or a JSON list of them. */
    private static function firstPhoto(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        $first = is_array($decoded) ? ($decoded[0] ?? null) : $raw;

        return is_string($first) && str_starts_with($first, 'http') ? $first : null;
    }
}
