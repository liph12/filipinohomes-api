<?php

namespace App\Services\Listing;

use App\Models\Listing;
use App\Models\Property;
use App\Models\PropertyAttribute;
use App\Models\PropertySubtype;
use App\Models\User;
use App\Rules\PlausibleListingPrice;
use Illuminate\Support\Facades\Validator;

/**
 * Changing a listing's price through the website's quick edit: the one place the save lives, so the endpoint
 * (ListingController::update) and a change Claude prepared and the agent confirmed
 * (AiActions\Kinds\ListingChangeAction) do exactly the same thing.
 *
 * The save is the listing's own update, audited as a quick edit by whoever made it. What a changed price does to a
 * Verified listing is the listing model's rule, not this class's: when the owning agent changes the price of a
 * Verified or Fully Verified listing it goes back to pending review in the same save (Listing::reopenReviewOnAgentPriceChange).
 *
 * The rule a price has to pass (PlausibleListingPrice) is run by the endpoint's own validation; refusal() is the same
 * rule for a caller that has no request, and refusalFor() the same for a listing that is only read.
 */
class ListingPriceChanger
{
    /** The audit's source of a quick edit. */
    public const SOURCE = 'quick_edit';

    /**
     * @param  array<string, mixed>  $fields  the quick edit's validated fields (a price, for what Claude prepares)
     */
    public function change(Listing $listing, array $fields, ?User $actor): void
    {
        $actorName = $actor?->name ?? 'Someone';
        $listing->auditSource = self::SOURCE;
        $listing->auditDescription = sprintf('%s edited %s', $actorName, $listing->name);
        $listing->update($fields);
    }

    /**
     * What the quick edit's price rule says about this price on this listing: its message, or null when it lets it through
     * (the rule's own switch decides whether an implausible price is only logged or refused).
     */
    public function refusal(Listing $listing, mixed $price): ?string
    {
        $validator = Validator::make(['price' => $price], ['price' => ['numeric', 'min:0', new PlausibleListingPrice($listing)]]);

        return $validator->fails() ? (string) $validator->errors()->first('price') : null;
    }

    /**
     * The same, for a listing known only by the columns the rule reads, so that nothing is loaded through the models whose
     * loading writes (an Authority to Sell that ran out is flipped and saved when a Property is read). The listing built
     * here is never read from the database and never saved: it only carries what the rule asks of it.
     *
     * `floor_area` is read when the row has it: the price per sqm is judged on it for everything but land.
     *
     * @param  object{id: mixed, category_id: mixed, price: mixed, lot_area: mixed, floor_area?: mixed, property_type_id: mixed}  $row
     */
    public function refusalFor(object $row, mixed $price): ?string
    {
        $subtype = (new PropertySubtype)->setRawAttributes(['property_type_id' => $row->property_type_id]);
        $attribute = (new PropertyAttribute)->setRawAttributes(['lot_area' => $row->lot_area, 'floor_area' => $row->floor_area ?? null])->setRelation('subtype', $subtype);
        $property = (new Property)->setRelation('propertyAttribute', $attribute);
        $listing = (new Listing)->setRawAttributes(['id' => $row->id, 'category_id' => $row->category_id, 'price' => $row->price])->setRelation('property', $property);

        return $this->refusal($listing, $price);
    }
}
