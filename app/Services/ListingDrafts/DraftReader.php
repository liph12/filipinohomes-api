<?php

namespace App\Services\ListingDrafts;

use App\Models\ListingDraft;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Finding a person's own prepared listings. Every question is asked of one owner: there is no way here to
 * ask for someone else's, an admin's included, so a draft is as private as its owner's own inbox.
 */
final class DraftReader
{
    /** The most one list gives back (the cap on how many may be open is lower, so this is never the limit). */
    private const LIST = 50;

    /** One of this person's, in whatever state it is in. */
    public static function find(User $user, string $publicId): ?ListingDraft
    {
        if (preg_match('/^[A-Za-z]{32}$/', $publicId) !== 1) {
            return null;
        }

        return ListingDraft::query()->where('user_id', $user->id)->where('public_id', $publicId)->first();
    }

    /** One of this person's that can still be finished. */
    public static function open(User $user, string $publicId): ?ListingDraft
    {
        $draft = self::find($user, $publicId);

        return $draft !== null && $draft->isOpen() ? $draft : null;
    }

    /**
     * This person's prepared listings that can still be finished, the one saved last first.
     *
     * @return Collection<int, ListingDraft>
     */
    public static function mine(User $user): Collection
    {
        return self::openQuery($user)->orderByDesc('updated_at')->orderByDesc('id')->limit(self::LIST)->get();
    }

    public static function count(User $user): int
    {
        return self::openQuery($user)->count();
    }

    /** Open, or claimed by a request that has been gone longer than a claim holds: the agent's again to finish. */
    private static function openQuery(User $user): \Illuminate\Database\Eloquent\Builder
    {
        return ListingDraft::query()->where('user_id', $user->id)->finishable();
    }
}
