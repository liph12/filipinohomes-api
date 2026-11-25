<?php

namespace App\Services\ListingDrafts;

use RuntimeException;

/**
 * A request that was making a listing from a prepared one no longer holds it: another request took it over
 * while this one was still working, or it was changed or finished in the meantime. Thrown inside the
 * transaction that creates the listing, so the listing is not made: of two requests that both got as far as
 * making one, only the one that still holds the claim at the end keeps its listing.
 */
final class DraftClaimLost extends RuntimeException {}
