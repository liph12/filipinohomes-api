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
 * The rule: the property is available (not sold / rented / leased), the listing is public, and its Authority to Sell is
 * valid (Property::scopeWithValidAts — a file on record, approved, not past its expiry date). The public featured rail
 * applies the same rule when it is read, so a listing whose ATS lapses drops off the rail by itself, with no write.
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

        if (! (bool) $property->has_ats_files) {
            return self::NO_ATS;
        }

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

    public static function allowed(Listing $listing): bool
    {
        return self::refusal($listing) === null;
    }
}
