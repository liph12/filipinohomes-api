<?php

namespace App\Services\Listing;

use App\Models\Listing;
use App\Models\User;

/**
 * Making a listing public or private: the one place the change lives, so the website's own endpoint
 * (ListingController::updateVisibility) and a change Claude prepared and the agent confirmed
 * (AiActions\Kinds\ListingChangeAction) do exactly the same thing.
 *
 * The change is on the listing itself, audited as a visibility toggle by whoever made it. What follows (the agent's
 * cached pages, the search engines' ping) is the listing model's own, and waits for the commit.
 */
class ListingVisibilityChanger
{
    public const VISIBILITIES = ['public', 'private'];

    /** The audit's source of a visibility change. */
    public const SOURCE = 'visibility_toggle';

    public function change(Listing $listing, string $visibility, ?User $actor): void
    {
        $actorName = $actor?->name ?? 'Someone';
        $listing->auditSource = self::SOURCE;
        $listing->auditDescription = sprintf(
            '%s changed %s visibility to %s',
            $actorName,
            $listing->name,
            $visibility,
        );
        $listing->update(['visibility' => $visibility]);
    }
}
