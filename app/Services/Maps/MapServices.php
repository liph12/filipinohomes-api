<?php

namespace App\Services\Maps;

/**
 * The fixed vocabulary of the Google Maps usage record: which Google service, which part of the site, who used it.
 * Anything else a caller sends is stored as "other", so the table can never fill with made-up labels.
 */
final class MapServices
{
    /** Google service => label. Names follow what Google bills, not our code. */
    public const SERVICES = [
        'maps_js' => 'Maps (map loads)',
        'places_autocomplete' => 'Address search (Places Autocomplete)',
        'geocoding' => 'Geocoding (address / pin lookup)',
        'directions' => 'Directions',
        'places_nearby' => 'Nearby places search',
        'osm_geocoding' => 'Geocoding on OpenStreetMap (free)',
    ];

    public const FEATURES = [
        'home_map' => 'Homepage map',
        'contact_map' => 'Contact page map',
        'offices_map' => 'Offices map',
        'listing_page_map' => 'Listing page map',
        'seller_form' => 'Sell-with-us form',
        'asa_chat' => 'ASA chat',
        'listing_form' => 'Create / edit listing',
        'profile_map' => 'Profile and audit maps',
        'office_form' => 'Office form',
        'project_form' => 'Project form',
        'event_form' => 'Event form',
        'admin_maps' => 'Admin analytics maps',
        'seo_maps' => 'SEO manager maps',
        'nearby_scan' => 'Nearby facilities scan',
        'billing_check' => 'Billing check',
        'listing_save' => 'Listing saved (location lookup)',
        'zonal_chat' => 'Zonal value lookups',
        'pin_lookup' => 'Pin to barangay lookup',
        'facility_admin' => 'Facility geocoding',
        'backfill' => 'Backfills (command line)',
        'other' => 'Other',
    ];

    public const AUDIENCES = [
        'visitor' => 'Visitors (not signed in)',
        'client' => 'Clients',
        'agent' => 'Agents',
        'staff' => 'Editors and secretaries',
        'admin' => 'Admins',
        'system' => 'System (the server itself)',
    ];

    public const SIDES = ['browser', 'server'];

    public const OUTCOMES = ['ok', 'error'];

    /** Services we only count and never price: no Google bill comes from them. */
    public const FREE = ['osm_geocoding'];

    /**
     * Starting prices, per 1,000 calls, and the calls Google lets through free each month for that service. These are
     * ESTIMATES to be checked against Google's own price list and an invoice; an admin edits them on the page.
     */
    public const DEFAULT_PRICES = [
        'maps_js' => ['price_per_1000' => 7.0, 'free_per_month' => 10000],
        'places_autocomplete' => ['price_per_1000' => 2.83, 'free_per_month' => 10000],
        'geocoding' => ['price_per_1000' => 5.0, 'free_per_month' => 10000],
        'directions' => ['price_per_1000' => 5.0, 'free_per_month' => 10000],
        'places_nearby' => ['price_per_1000' => 32.0, 'free_per_month' => 5000],
        'osm_geocoding' => ['price_per_1000' => 0.0, 'free_per_month' => 0],
    ];

    public static function service(?string $value): ?string
    {
        return is_string($value) && isset(self::SERVICES[$value]) ? $value : null;
    }

    public static function feature(?string $value): string
    {
        return is_string($value) && isset(self::FEATURES[$value]) ? $value : 'other';
    }

    public static function audience(?string $value): string
    {
        return is_string($value) && isset(self::AUDIENCES[$value]) ? $value : 'visitor';
    }

    /** The audience of whoever made a call, from their role id (1 admin, 2 agent, 3 client, 4 editor, 5 secretary). */
    public static function audienceOfRole(?int $roleId): string
    {
        return match ($roleId) {
            1 => 'admin',
            2 => 'agent',
            3 => 'client',
            4, 5 => 'staff',
            default => 'visitor',
        };
    }
}
