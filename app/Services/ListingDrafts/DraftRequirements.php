<?php

namespace App\Services\ListingDrafts;

use App\Services\Listing\ListingPriceRules;

/**
 * What a prepared listing still needs before the website's Create button will take it, as the person who
 * prepared it is told: what only the agent can answer (so Claude asks), and what is done on the website.
 *
 * This repeats the create form's own rules (validateStep in the website's src/utils/Form.ts, and the API's
 * StoreListingRequest) in PHP, so Claude can ask for the right things while the agent is still in the chat.
 * It only advises: the form stays the gate, and says the same again when the agent opens the listing.
 * When the form's rules change, change this too.
 */
final class DraftRequirements
{
    /** The photos a listing needs, which the website asks for and the API does not. */
    public const LEAST_PHOTOS = 5;

    /**
     * Below this a price is not a real price: the floors the form refuses outright ({@see ListingPriceRules}), which
     * differ by category. With no category yet the smallest stands, so a price is not asked for again only because
     * its category is not known.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function leastPrice(array $payload): float
    {
        $category = DraftCatalog::categoryName(self::int($payload['category_id'] ?? null));

        if ($category === null) {
            return (float) ListingPriceRules::RENT_HARD_FLOOR;
        }

        return (float) match (ListingPriceRules::kindOf($category)) {
            'rent' => ListingPriceRules::RENT_HARD_FLOOR,
            'assume' => ListingPriceRules::ASSUME_FLOOR,
            default => ListingPriceRules::SALE_HARD_FLOOR,
        };
    }

    /**
     * @param  array<string, mixed>  $payload  what was prepared (see DraftComposer)
     * @return array{ask_the_agent: list<string>, on_the_website: list<string>}
     */
    public static function missing(array $payload): array
    {
        $ask = [];
        $typeName = mb_strtolower((string) DraftCatalog::typeName(self::int($payload['property_type_id'] ?? null)));
        $subtypeName = (string) DraftCatalog::subtypeName(self::int($payload['property_subtype_id'] ?? null));
        $assume = DraftCatalog::isAssume(self::int($payload['category_id'] ?? null));

        if ($typeName === '') {
            $ask[] = 'Property type (condominium, house, land or commercial)';
        }

        if (! self::has($payload, 'property_subtype_id')) {
            $ask[] = 'Property subtype';
        }

        if (! self::has($payload, 'category_id')) {
            $ask[] = 'Category (for sale, for rent, foreclosed or assume balance)';
        }

        // The Authority to Sell is optional on the listing form (its date, its remarks, its file), so it is not
        // asked for here.

        if ($typeName === 'condominium' && ! self::has($payload, 'project_id')) {
            $ask[] = self::has($payload, 'project_name')
                ? 'Project: "'.$payload['project_name'].'" could not be matched to one of FH\'s projects, so the agent picks it, or adds it, on the website'
                : 'Project (the condominium\'s name)';
        }

        // Pricing and attributes.
        $price = $payload['price'] ?? null;

        if (! is_numeric($price) || (float) $price < self::leastPrice($payload)) {
            $ask[] = $assume ? 'Cash-out (the price the buyer pays up front)' : 'Price';
        }

        foreach (self::attributes($typeName, $subtypeName) as [$key, $label]) {
            if (! self::has($payload, $key)) {
                $ask[] = $label;
            }
        }

        if (! self::has($payload, 'barangay_id')) {
            $ask[] = self::has($payload, 'city_id') ? 'Barangay' : 'Barangay, city and province';
        }

        if ($assume) {
            array_push($ask, ...self::assume((array) ($payload['assume'] ?? [])));
        }

        if (! self::has($payload, 'name')) {
            $ask[] = 'Listing title';
        }

        if (! self::has($payload, 'description')) {
            $ask[] = 'Description';
        }

        // What a seller lead brought (its photos and its pin) is there to be checked, not to be added.
        $photos = count((array) ($payload['photo_keys'] ?? []));
        $pinned = isset($payload['geo_lat'], $payload['geo_lng']);

        return [
            'ask_the_agent' => $ask,
            'on_the_website' => [
                match (true) {
                    $photos >= self::LEAST_PHOTOS => 'Check the '.$photos.' photos copied from the lead, and which one is the featured photo',
                    $photos > 0 => 'At least '.self::LEAST_PHOTOS.' photos ('.$photos.' copied from the lead), and which one is the featured photo',
                    default => 'At least '.self::LEAST_PHOTOS.' photos, and which one is the featured photo',
                },
                'The ATS file and its expiration date, if the agent has them (optional)',
                $pinned ? 'Check the map pin copied from the lead, and run the nearby places scan' : 'The map pin, and the nearby places scan',
            ],
        ];
    }

    /**
     * The numbers and choices a type of property is asked for.
     *
     * @return list<array{0: string, 1: string}> [payload key, what to call it]
     */
    private static function attributes(string $type, string $subtype): array
    {
        return match ($type) {
            'condominium' => [
                // The bedroom counter only shows for a loft or a penthouse; the other subtypes say it in their name.
                ...(self::hasBedroom($subtype) ? [['bedroom_count', 'Bedrooms']] : []),
                ['bathroom_count', 'Bathrooms'],
                ['garage_count', 'Garage'],
                ['furnishing_id', 'Furnishing'],
                ['floor_area', 'Floor area'],
            ],
            'house' => [
                ['bedroom_count', 'Bedrooms'],
                ['bathroom_count', 'Bathrooms'],
                ['garage_count', 'Garage'],
                ['lot_area', 'Lot area'],
                ['floor_area', 'Floor area'],
                ['furnishing_id', 'Furnishing'],
            ],
            'commercial' => [
                ['lot_area', 'Lot area'],
                ['floor_area', 'Floor area'],
            ],
            'land' => [
                ['lot_area', 'Lot area'],
            ],
            default => [],
        };
    }

    /**
     * What a pasalo listing has to say: the stage, and the balance the buyer takes over, or what is left of
     * the equity (StoreListingRequest::withValidator).
     *
     * @param  array<string, mixed>  $assume
     * @return list<string>
     */
    private static function assume(array $assume): array
    {
        $ask = [];
        $stage = $assume['stage'] ?? null;

        if (! in_array($stage, ['equity', 'loan'], true)) {
            $ask[] = 'Stage of the pasalo (still paying equity, or already on a loan)';
        } elseif ($stage === 'loan') {
            if (! self::positive($assume['loan_balance'] ?? null)) {
                $ask[] = 'Loan balance the buyer will take over';
            }
        } elseif (! self::positive($assume['remaining_equity_monthly'] ?? null) || ! self::positive($assume['remaining_equity_months'] ?? null)) {
            $ask[] = 'Remaining equity: the monthly payment and how many months are left';
        }

        $contract = $assume['total_contract_price'] ?? null;
        $paid = $assume['amount_paid_to_date'] ?? null;

        if (is_numeric($contract) && is_numeric($paid) && (float) $paid > (float) $contract) {
            $ask[] = 'Amount paid so far (it cannot be more than the total contract price)';
        }

        return $ask;
    }

    /** The form's rule for when a condominium is asked its bedrooms: a loft or a penthouse. */
    private static function hasBedroom(string $subtype): bool
    {
        $name = mb_strtolower($subtype);

        return str_contains($name, 'loft') || str_contains($name, 'penthouse');
    }

    private static function positive(mixed $value): bool
    {
        return is_numeric($value) && (float) $value > 0;
    }

    /** Whether a prepared value is there: a zero is an answer (no garage), an empty string or nothing is not. */
    private static function has(array $payload, string $key): bool
    {
        $value = $payload[$key] ?? null;

        return $value !== null && $value !== '';
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
