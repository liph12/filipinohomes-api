<?php

namespace App\Services\Listing;

use App\Models\Listing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Whether a listing may be FEATURED: no featuring without a valid Authority to Sell.
 *
 * Every path that turns `is_featured` on asks here first (an agent spending a token, the admin's star, the quick edit and
 * the listing form), so the rule cannot be true on one screen and false on another. Turning featuring OFF is never refused.
 *
 * The rule: the property is available (not sold / rented / leased), the listing is public and fully verified, and its
 * Authority to Sell is approved and not past its expiry date. It is the STATUS that counts, not whether a file was
 * uploaded (that stricter test, Property::scopeWithValidAts, is still what "ats_valid" means everywhere else).
 *
 * What the public sees is decided when it is read (isBoostedNow here, ListingFeed::boostedSql in SQL), so a listing
 * whose ATS lapses, or that is sold, drops off the homepage and the front of the results by itself, with no write.
 *
 * Read with a plain query on purpose: loading a Property model writes (it flips an expired ATS and saves it), and a check
 * must stay a check.
 */
class ListingFeaturing
{
    public const NO_ATS = 'Upload an Authority to Sell and wait for it to be approved before featuring this listing.';

    public const ATS_PENDING = 'The Authority to Sell of this listing is still waiting for approval. It can be featured once it is approved.';

    public const ATS_REJECTED = 'The Authority to Sell of this listing was not approved. Upload a valid one before featuring this listing.';

    public const ATS_EXPIRED = 'The Authority to Sell of this listing has expired. Upload a new one and wait for it to be approved before featuring this listing.';

    public const NOT_PUBLIC = 'Only a public listing can be featured. Make this listing public first.';

    public const NOT_FULLY_VERIFIED = 'Only a fully verified listing can be boosted. This one has to pass its audit first.';

    /** A listing being created has no approved Authority to Sell yet: its ATS always starts as pending. */
    public const NEW_LISTING = 'A new listing cannot be featured yet. Its Authority to Sell has to be approved first.';

    /** Why this listing cannot be featured, as a sentence for the person asking; null when it can. */
    public static function refusal(Listing $listing): ?string
    {
        $property = DB::table('properties')
            ->where('id', $listing->property_id)
            ->whereNull('deleted_at')
            ->first(['status', 'has_ats_files', 'ats_status', 'ats_expiration_date']);

        if ($property === null) {
            return self::NO_ATS;
        }

        $status = strtolower(trim((string) $property->status));
        if ($status !== 'active') {
            return $status === ''
                ? 'Only an available listing can be featured.'
                : "Only an available listing can be featured. This one is marked {$status}.";
        }

        if ($listing->visibility !== 'public') {
            return self::NOT_PUBLIC;
        }

        // Boosting puts a listing in front of every buyer, so it is for listings the audit team has passed in full.
        // Asked when featuring is turned ON only: a listing featured before this rule keeps its place (the public
        // rail does not ask), and one that is edited back to pending review is not thrown off mid-boost.
        if ($listing->verification_status !== 'fully_verified') {
            return self::NOT_FULLY_VERIFIED;
        }

        // The Authority to Sell is judged by its STATUS (approved, and not past its date), not by whether a file was
        // uploaded: a fully verified listing has been through the audit, and its approval is what counts here.

        // The date first: the "expired" status is written lazily, so an approved ATS whose date has come is expired too.
        $expires = $property->ats_expiration_date;
        if ($property->ats_status === 'expired' || (! empty($expires) && ! Carbon::parse($expires)->startOfDay()->gt(Carbon::today()))) {
            return self::ATS_EXPIRED;
        }

        return match ($property->ats_status) {
            'approve' => null,
            'rejected' => self::ATS_REJECTED,
            default => self::ATS_PENDING,
        };
    }

    /**
     * Whether this listing is boosted right now, for a listing loaded with its property: featured, its end date not
     * come, its property still available, and its Authority to Sell approved and not past its date. The same test as
     * ListingFeed::boostedSql(), which is how the homepage's Featured section and the result pages find them.
     *
     * A listing with no ATS file on record counts only if it is fully verified. Every boost made now is of a fully
     * verified listing, so this changes nothing for them; it keeps a listing that was featured long ago with no file
     * and no audit, and has been off the homepage since, from coming back on its own.
     */
    public static function isBoostedNow(Listing $listing): bool
    {
        if (! $listing->is_featured || ($listing->featured_until !== null && $listing->featured_until->isPast())) {
            return false;
        }

        $property = $listing->relationLoaded('property') ? $listing->property : null;
        if ($property === null) {
            // Not loaded: the flag and its date are all there is to go by.
            return true;
        }

        $expires = $property->ats_expiration_date;

        return $property->status === 'active'
            && $property->ats_status === 'approve'
            && (empty($expires) || Carbon::parse($expires)->startOfDay()->gt(Carbon::today()))
            && ((bool) $property->has_ats_files || $listing->verification_status === 'fully_verified');
    }

    public static function allowed(Listing $listing): bool
    {
        return self::refusal($listing) === null;
    }
}
