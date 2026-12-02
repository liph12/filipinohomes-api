<?php

namespace App\Services\ListingDrafts;

use App\Mcp\Support\Refusal;
use App\Models\Agent;
use App\Models\ListingDraft;
use App\Models\McpConnection;
use App\Models\McpKey;
use App\Models\User;
use App\Services\DraftLeads\LeadAccess;
use App\Services\DraftLeads\LeadListed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;

/**
 * The only code that writes a prepared listing. Everything that may change one, and every limit on how much
 * and how often, is here, so there is one place to read to know what Claude can do to the database: add or
 * revise a prepared listing of its own owner, and nothing else.
 *
 * Every refusal is a Refusal (an InvalidArgumentException) whose message is for the caller (Claude, and so the
 * agent): it says what to do. Whatever else goes wrong is not the caller's, and is not told.
 */
final class DraftWriter
{
    /**
     * What a prepared listing that is over (made into a listing, dropped, expired) no longer keeps: the text that came
     * from the flyer. The row stays for the counts and the audit trail, until it is deleted.
     */
    private const BLANK = ['payload' => '[]', 'notes' => null, 'missing' => null];

    private const GONE = 'That prepared listing is not open any more: it was finished, dropped or has expired. Save again without draft_id to start a new one.';

    /**
     * A new prepared listing. The same save sent again (a retry) is the one it already made.
     *
     * $briefId is the seller lead it starts from, when it does (LeadAccess has already said the person may): a lead has
     * one open prepared listing at a time, and a second is refused with where the first is.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, list<string>>  $missing
     * @return array{draft: ListingDraft, outcome: 'created'|'unchanged'}
     */
    public static function create(User $user, Agent $agent, array $payload, ?string $notes, array $missing, ?McpKey $key, ?McpConnection $connection, ?int $briefId = null): array
    {
        self::throttle($user->id);

        $hash = self::hash($payload, $notes);

        return DB::transaction(function () use ($user, $agent, $payload, $notes, $missing, $key, $connection, $hash, $briefId): array {
            // One save at a time for this person (the row is held until this commits), so that two at once
            // cannot both pass the checks below: the limits, and "the same save again".
            User::query()->whereKey($user->id)->lockForUpdate()->value('id');

            // And one at a time for a lead, whoever asks: an agent and an admin starting from the same lead at once
            // each hold their own row above, so the lead's is held too.
            if ($briefId !== null) {
                $lead = DB::table('client_briefs')->where('id', $briefId)->lockForUpdate()->first(['id', 'listing_id']);

                // Judged here, under the lock: the lead may have been made into a listing since LeadAccess looked.
                if ($lead === null || ($lead->listing_id !== null && LeadAccess::stillThere((int) $lead->listing_id))) {
                    throw new Refusal('That lead was already made into a listing.');
                }
            }

            $twin = ListingDraft::query()->where('user_id', $user->id)->where('status', ListingDraft::OPEN)
                ->where('content_hash', $hash)->where('created_at', '>', now()->subDay())
                ->when($briefId !== null, fn ($same) => $same->where('client_brief_id', $briefId))->first();

            if ($twin !== null) {
                return ['draft' => $twin, 'outcome' => 'unchanged'];
            }

            if ($briefId !== null) {
                // One open prepared listing for a lead (a partial unique index is not portable to MySQL, so the rule is
                // here, under the locks above). One that is being made into a listing right now is open too.
                $held = ListingDraft::query()->where('client_brief_id', $briefId)->whereIn('status', [ListingDraft::OPEN, ListingDraft::PUBLISHING])
                    ->where('expires_at', '>', now())->first();

                if ($held !== null) {
                    throw new Refusal((int) $held->user_id === (int) $user->id
                        ? 'This lead already has a prepared listing: draft_id '.$held->public_id.', which the agent opens at '.DraftPresenter::link($held).'. Change it with that draft_id instead of starting another.'
                        : 'Another prepared listing is already open for this lead.');
                }
            }

            $open = ListingDraft::query()->where('user_id', $user->id)->where('status', ListingDraft::OPEN)->where('expires_at', '>', now())->count();

            if ($open >= (int) config('fhmcp.drafts.open_max', 20)) {
                throw new Refusal("There are already {$open} prepared listings waiting for this agent. They have to finish or drop some on the Filipino Homes website before another can be saved.");
            }

            $today = ListingDraft::query()->where('user_id', $user->id)->where('created_at', '>', now()->subDay())->count();

            if ($today >= (int) config('fhmcp.drafts.new_per_day', 20)) {
                throw new Refusal("{$today} prepared listings were started for this agent in the last day, which is the most. Finish the ones already saved, or try again tomorrow.");
            }

            $draft = ListingDraft::query()->create([
                'public_id' => self::newId(),
                'user_id' => $user->id,
                'agent_id' => $agent->id,
                ...($briefId !== null ? ['client_brief_id' => $briefId] : []),
                'source' => $connection !== null ? 'connection' : 'key',
                'mcp_key_id' => $key?->id,
                'mcp_connection_id' => $connection?->id,
                'payload' => $payload,
                'title' => $payload['name'] ?? null,
                'notes' => $notes,
                'missing' => $missing,
                'content_hash' => $hash,
                'revisions' => 1,
                'status' => ListingDraft::OPEN,
                'expires_at' => self::end(),
            ]);

            return ['draft' => $draft, 'outcome' => 'created'];
        });
    }

    /**
     * A new version of an open prepared listing. $seen is the number of versions it had when the caller read it
     * and made the new one from it: if it has changed since, this is refused rather than laid over the change.
     *
     * @param  array<string, mixed>  $payload  the whole of it, as it should now be
     * @param  array<string, list<string>>  $missing
     * @return array{draft: ListingDraft, outcome: 'revised'|'unchanged'}
     */
    public static function revise(ListingDraft $draft, int $seen, array $payload, ?string $notes, array $missing): array
    {
        self::throttle($draft->user_id);

        return DB::transaction(function () use ($draft, $seen, $payload, $notes, $missing): array {
            $row = ListingDraft::query()->whereKey($draft->id)->lockForUpdate()->first();

            if ($row === null || ! $row->isOpen()) {
                throw new Refusal(self::GONE);
            }

            if ($row->revisions !== $seen) {
                throw new Refusal('This prepared listing was changed while this save was being made. Read it again with my_listing_drafts, then save once more.');
            }

            $hash = self::hash($payload, $notes);

            // Saved again as it is: nothing to change, but somebody is still working on it, so it stays open.
            if ($row->content_hash === $hash) {
                $row->update(['expires_at' => self::end()]);

                return ['draft' => $row, 'outcome' => 'unchanged'];
            }

            $most = (int) config('fhmcp.drafts.revisions_max', 30);

            if ($row->revisions >= $most) {
                throw new Refusal("This prepared listing has been saved {$row->revisions} times, which is the most. The agent can finish it on the website, or a new one can be started.");
            }

            // A new version also ends a claim that had lapsed, so a request that was too slow to be waited for cannot
            // later make a listing from the old one.
            $row->update([
                'payload' => $payload,
                'title' => $payload['name'] ?? null,
                'notes' => $notes,
                'missing' => $missing,
                'content_hash' => $hash,
                'revisions' => $row->revisions + 1,
                'status' => ListingDraft::OPEN,
                'claimed_at' => null,
                'claim_token' => null,
                'expires_at' => self::end(),
            ]);

            return ['draft' => $row, 'outcome' => 'revised'];
        });
    }

    /** The agent dropped it. Only one that can still be finished can be. */
    public static function discard(ListingDraft $draft): bool
    {
        return ListingDraft::query()->whereKey($draft->id)->finishable()
            ->update(['status' => ListingDraft::DISCARDED, 'discarded_at' => now(), 'claimed_at' => null, 'claim_token' => null] + self::BLANK) === 1;
    }

    /**
     * The website is about to create a listing from it. One request at a time may: the first takes it
     * (open to publishing, under a token only that request knows), and a second is told it is taken, or
     * already done. A claim that was never finished (the request died) lapses after CLAIM_SECONDS and the
     * draft can be taken again; an expired one cannot be taken.
     *
     * @return array{state: 'claimed'|'published'|'busy'|'gone', draft: ListingDraft|null, token: string|null}
     */
    public static function claim(User $user, string $publicId): array
    {
        $draft = DraftReader::find($user, $publicId);

        if ($draft === null) {
            return ['state' => 'gone', 'draft' => null, 'token' => null];
        }

        if ($draft->status === ListingDraft::PUBLISHED) {
            return ['state' => 'published', 'draft' => $draft, 'token' => null];
        }

        $token = bin2hex(random_bytes(16));

        $taken = ListingDraft::query()->whereKey($draft->id)->finishable()
            ->update(['status' => ListingDraft::PUBLISHING, 'claimed_at' => now(), 'claim_token' => $token]);

        $draft = $draft->fresh();

        if ($taken === 1) {
            return ['state' => 'claimed', 'draft' => $draft, 'token' => $token];
        }

        return match ($draft?->status) {
            ListingDraft::PUBLISHED => ['state' => 'published', 'draft' => $draft, 'token' => null],
            ListingDraft::PUBLISHING => ['state' => 'busy', 'draft' => $draft, 'token' => null],
            default => ['state' => 'gone', 'draft' => $draft, 'token' => null],
        };
    }

    /**
     * The listing was made. Called inside the transaction that makes it, so the listing and this commit together
     * or not at all; if the claim is no longer this request's, that transaction is undone.
     *
     * @throws DraftClaimLost
     */
    public static function published(ListingDraft $draft, string $token, int $listingId): void
    {
        $done = ListingDraft::query()->whereKey($draft->id)->where('status', ListingDraft::PUBLISHING)->where('claim_token', $token)
            ->update(['status' => ListingDraft::PUBLISHED, 'listing_id' => $listingId, 'published_at' => now(), 'claimed_at' => null, 'claim_token' => null] + self::BLANK);

        if ($done !== 1) {
            throw new DraftClaimLost('The claim on the prepared listing is not this request\'s any more.');
        }

        // One that started from a seller's lead marks the lead as listed, in this same transaction: a listing that is not
        // made marks nothing. One that did not start from a lead (or from before the column was there) changes nothing.
        $briefId = $draft->getAttributes()['client_brief_id'] ?? null;

        if ($briefId !== null) {
            LeadListed::mark((int) $briefId, $listingId, (int) $draft->user_id);
        }
    }

    /** The listing was not made: it is open again, for another try. Only the request that holds the claim can. */
    public static function release(ListingDraft $draft, string $token): void
    {
        ListingDraft::query()->whereKey($draft->id)->where('status', ListingDraft::PUBLISHING)->where('claim_token', $token)
            ->update(['status' => ListingDraft::OPEN, 'claimed_at' => null, 'claim_token' => null]);
    }

    /**
     * Housekeeping: an open one past its end is expired, a claim that was never finished is let go, and a
     * dead one is deleted once it has been dead a while.
     *
     * @return array{expired: int, released: int, deleted: int}
     */
    public static function prune(): array
    {
        $expired = ListingDraft::query()->where('status', ListingDraft::OPEN)->where('expires_at', '<=', now())
            ->update(['status' => ListingDraft::EXPIRED] + self::BLANK);

        $released = ListingDraft::query()->where('status', ListingDraft::PUBLISHING)->where('claimed_at', '<=', now()->subHour())
            ->update(['status' => ListingDraft::OPEN, 'claimed_at' => null, 'claim_token' => null]);

        $deleted = ListingDraft::query()->whereIn('status', [ListingDraft::PUBLISHED, ListingDraft::DISCARDED, ListingDraft::EXPIRED])
            ->where('updated_at', '<', now()->subDays((int) config('fhmcp.drafts.keep_days', 90)))->delete();

        return ['expired' => $expired, 'released' => $released, 'deleted' => $deleted];
    }

    private static function throttle(int $userId): void
    {
        // The attempt is counted first and the count it returns is the one compared, so two saves at once each see
        // their own number.
        if (RateLimiter::hit('fhmcp:draft-save:'.$userId, 60) > (int) config('fhmcp.drafts.saves_per_minute', 10)) {
            throw new Refusal('That is a lot of saves in a minute. Wait a little, then save again.');
        }
    }

    private static function end(): Carbon
    {
        return now()->addDays((int) config('fhmcp.drafts.days', 14));
    }

    /** Letters only, so what Claude is told cannot be mangled by the filter that blanks numbers, and unguessable. */
    private static function newId(): string
    {
        $letters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $id = '';

        for ($i = 0; $i < 32; $i++) {
            $id .= $letters[random_int(0, 51)];
        }

        return $id;
    }

    /**
     * What a prepared listing says, in a fixed order, to tell a retry from a change.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function hash(array $payload, ?string $notes): string
    {
        $sort = function (array $value) use (&$sort): array {
            ksort($value);

            return array_map(fn (mixed $item): mixed => is_array($item) ? $sort($item) : $item, $value);
        };

        return hash('sha256', (string) json_encode([$sort($payload), $notes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
