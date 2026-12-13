<?php

namespace App\Rules;

use App\Models\Category;
use App\Models\Listing;
use App\Services\Listing\ListingFeedSwitch;
use App\Services\Listing\ListingPriceRules;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Stops a price that cannot be an asking price from being saved: a rent typed as 25 for ₱25,000, a house typed as
 * 3 for ₱3,000,000, a lot's price per sqm entered as its price, a condo with three zeros too many. Used on the three
 * places a listing's price is written (create, the full edit, the quick edit) and on what Claude prepares; the
 * judgement is {@see ListingPriceRules::entryVerdict()}, which is also what the listing form asks while the agent types
 * (POST /listings/price/check).
 *
 * What it does depends on the `listings.price_validation` switch:
 *   off      nothing
 *   log      records what it WOULD refuse and lets the save through (the default: see the numbers before enforcing)
 *   enforce  refuses a price that can never be right (under ₱1,000 a month, under ₱10,000 for a sale, a home above
 *            ₱5B), with the likely figure in the message where there is one; refuses an unusual-but-possible price
 *            (a ₱50,000 lot, a rent over ₱10M, a ₱4.5B condo, a price per sqm far outside its type's) unless the
 *            request carries `price_confirmed`
 *
 * `price_confirmed` is a word on the request only: it is never a column and never saved. A confirmed price that the
 * result pages would still not show is remembered as confirmed for that figure ({@see rememberConfirmed()}).
 *
 * On an edit it only speaks when the price (or the category) actually changed, so an agent fixing a typo in the
 * title is never held up by a price they did not touch.
 */
class PlausibleListingPrice implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    /** @var array{type_id: mixed, lot_area: mixed, floor_area: mixed}|null what the listing being edited already has */
    private ?array $existingFacts = null;

    public function __construct(private readonly ?Listing $existing = null) {}

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $mode = ListingFeedSwitch::priceValidation();
        if ($mode === 'off' || ! is_numeric($value) || $this->unchanged((float) $value)) {
            return;
        }

        $categoryName = $this->categoryName();
        $verdict = ListingPriceRules::entryVerdict($value, $categoryName, $this->typeName(), $this->floorArea(), $this->lotArea());
        if ($verdict['verdict'] === ListingPriceRules::VERDICT_OK) {
            return;
        }

        $confirmable = $verdict['verdict'] === ListingPriceRules::VERDICT_UNUSUAL;
        $confirmed = self::confirmed($this->data);
        try {
            Log::info('listing.price.implausible', [
                'mode' => $mode,
                'listing_id' => $this->existing?->id,
                'price' => (float) $value,
                'category' => $categoryName,
                'verdict' => $verdict['verdict'],
                'reason' => $verdict['reason'],
                'suggested' => $verdict['suggested_price'],
                'confirmable' => $confirmable,
                'confirmed' => $confirmed,
            ]);
        } catch (\Throwable) {
            // Recording is a courtesy: a log that cannot be written must never stop a save, least of all in log mode.
        }

        if ($mode === 'log') {
            return;
        }

        if (! $confirmable) {
            $fail((string) $verdict['message']);

            return;
        }
        if (! $confirmed) {
            $fail($verdict['message'].' If it is correct, confirm it and save again.');
        }
    }

    /** Did the request say "this price is right"? */
    public static function confirmed(array $data): bool
    {
        return filter_var($data['price_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * After a save whose request confirmed its price: when the result pages would still read that price as "Price on
     * request" (it is outside the band they show, e.g. an ₱85,000 lot), record the confirmation for this exact figure,
     * so the agent is not asked the same question a second time by the price prompt. A price the pages show anyway
     * needs nothing, and one nobody can confirm is left alone. Never throws: the listing is already saved.
     */
    public static function rememberConfirmed(?Listing $listing, array $data): void
    {
        if ($listing === null || ! $listing->exists || ! self::confirmed($data)) {
            return;
        }

        try {
            // Read plainly, by id: loading relations onto the listing here would put them into the answer the
            // controller is about to send, and reading a Property is not free of side effects.
            $facts = DB::table('listings')
                ->leftJoin('categories', 'categories.id', '=', 'listings.category_id')
                ->leftJoin('properties', 'properties.id', '=', 'listings.property_id')
                ->leftJoin('property_attributes as pa', 'pa.id', '=', 'properties.property_attribute_id')
                ->leftJoin('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
                ->leftJoin('property_types as pt', 'pt.id', '=', 'pst.property_type_id')
                ->where('listings.id', $listing->id)
                ->first(['listings.price', 'categories.name as category', 'pt.name as type', 'pa.lot_area']);

            if ($facts === null) {
                return;
            }

            $shown = ListingPriceRules::classify($facts->price, $facts->category, $facts->type, $facts->lot_area);

            if ($shown['status'] !== 'ok' && $shown['confirmable']) {
                ListingFeedSwitch::approve((int) $listing->id, (float) $facts->price);
            }
        } catch (\Throwable) {
            // The save stands; the agent can still confirm the price from the price prompt.
        }
    }

    /** On an edit: is this the price (and category) the listing already has? */
    private function unchanged(float $price): bool
    {
        if ($this->existing === null) {
            return false;
        }
        $categoryChanged = isset($this->data['category_id'])
            && (int) $this->data['category_id'] !== (int) $this->existing->category_id;

        return ! $categoryChanged && abs((float) $this->existing->price - $price) < 0.005;
    }

    private function categoryName(): ?string
    {
        $id = $this->data['category_id'] ?? $this->existing?->category_id;

        return $id ? Category::query()->whereKey($id)->value('name') : null;
    }

    private function typeName(): ?string
    {
        $typeId = $this->data['property_type_id'] ?? null;

        // A request that names only the subtype (the type follows from it).
        if (! $typeId && ! empty($this->data['property_subtype_id'])) {
            $typeId = DB::table('property_subtypes')->where('id', $this->data['property_subtype_id'])->value('property_type_id');
        }

        $typeId = $typeId ?: $this->existingFacts()['type_id'];

        return $typeId ? DB::table('property_types')->where('id', $typeId)->value('name') : null;
    }

    private function lotArea(): mixed
    {
        return $this->data['lot_area'] ?? $this->existingFacts()['lot_area'];
    }

    private function floorArea(): mixed
    {
        return $this->data['floor_area'] ?? $this->existingFacts()['floor_area'];
    }

    /**
     * The type and areas of the listing being edited, for whatever the request leaves out (a quick edit sends the price
     * alone). Every changed price asks for these now, so they are read without the models unless the caller already
     * loaded them (or built the listing by hand, as ListingPriceChanger::refusalFor does): reading a Property flips and
     * saves an Authority to Sell that has run out, which a price check has no business doing.
     *
     * @return array{type_id: mixed, lot_area: mixed, floor_area: mixed}
     */
    private function existingFacts(): array
    {
        if ($this->existingFacts !== null) {
            return $this->existingFacts;
        }

        $listing = $this->existing;
        if ($listing === null) {
            return $this->existingFacts = ['type_id' => null, 'lot_area' => null, 'floor_area' => null];
        }

        if ($listing->relationLoaded('property')) {
            $attributes = $listing->property?->propertyAttribute;

            return $this->existingFacts = [
                'type_id' => $attributes?->subtype?->property_type_id,
                'lot_area' => $attributes?->lot_area,
                'floor_area' => $attributes?->floor_area,
            ];
        }

        $row = DB::table('properties')
            ->leftJoin('property_attributes as pa', 'pa.id', '=', 'properties.property_attribute_id')
            ->leftJoin('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
            ->where('properties.id', $listing->property_id)
            ->first(['pst.property_type_id', 'pa.lot_area', 'pa.floor_area']);

        return $this->existingFacts = [
            'type_id' => $row?->property_type_id,
            'lot_area' => $row?->lot_area,
            'floor_area' => $row?->floor_area,
        ];
    }
}
