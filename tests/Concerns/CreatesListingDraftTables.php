<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What prepared listings need on top of the Executive Report's tables (CreatesExecutiveReportTables): the
 * keys and the record of calls, the drafts table itself (their real migrations, so the schema is the shipped
 * one), the columns and tables a listing's words are read from, and those words as FH has them.
 *
 * Rows go in through DB::table, like the fixture's. The ids are chosen so they do not meet the fixture's.
 */
trait CreatesListingDraftTables
{
    /** @param  bool  $withMcpTables  false when the test has made the keys' and the sign-in tables itself */
    protected function createListingDraftTables(bool $withMcpTables = true): void
    {
        foreach ([
            ...($withMcpTables ? [
                '2026_11_24_000001_create_mcp_keys_and_calls_tables.php',
                '2026_11_24_000002_add_who_to_mcp_keys_table.php',
                '2026_11_24_000003_let_mcp_keys_be_permanent.php',
            ] : []),
            '2026_11_24_000005_create_listing_drafts_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        Schema::table('provinces', function (Blueprint $table) {
            $table->string('code')->nullable();
        });
        Schema::table('cities', function (Blueprint $table) {
            $table->string('postalcode')->nullable();
        });
        Schema::table('projects', function (Blueprint $table) {
            $table->unsignedBigInteger('brgy_id')->nullable();
            $table->unsignedInteger('views')->default(0);
            $table->string('complete_address')->nullable();
        });
        Schema::create('furnishings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('amenities', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
        });
    }

    /** FH's words for a listing, as the seeders have them (a few of each), and places and projects to put one in. */
    protected function seedListingWords(): void
    {
        DB::table('categories')->insert(['id' => 4, 'name' => 'Assume Balance']);
        DB::table('property_types')->insert(['id' => 4, 'name' => 'Commercial']);
        DB::table('property_subtypes')->insert([
            ['id' => 12, 'name' => 'Loft', 'property_type_id' => 1],
            ['id' => 13, 'name' => 'Penthouse', 'property_type_id' => 1],
            ['id' => 14, 'name' => '2 Bedrooms', 'property_type_id' => 1],
            ['id' => 22, 'name' => 'Townhouse', 'property_type_id' => 2],
            ['id' => 23, 'name' => 'House and Lot', 'property_type_id' => 2],
            ['id' => 24, 'name' => 'Beach House / Resort', 'property_type_id' => 2],
            ['id' => 32, 'name' => 'Commercial Lot', 'property_type_id' => 3],
            ['id' => 41, 'name' => 'Office', 'property_type_id' => 4],
        ]);
        DB::table('furnishings')->insert([
            ['id' => 1, 'name' => 'Fully Furnished'],
            ['id' => 2, 'name' => 'Semi Furnished'],
            ['id' => 3, 'name' => 'Unfurnished'],
        ]);
        DB::table('amenities')->insert([
            ['id' => 1, 'name' => 'Alarm System', 'slug' => 'alarm-system'],
            ['id' => 2, 'name' => 'Swimming Pool', 'slug' => 'swimming-pool'],
            ['id' => 3, 'name' => 'Fitness Gym', 'slug' => 'fitness-gym'],
        ]);

        DB::table('provinces')->where('id', 1)->update(['code' => 'CEB']);
        DB::table('cities')->where('id', 10)->update(['postalcode' => '6000']);

        // Lahug is only in Cebu City (and a "Lahug (Pob.)" far away in Davao City). San Isidro is in two cities.
        // The fixture's two "Carmen" rows are one town: the second is the one that has barangays.
        DB::table('barangays')->insert([
            ['id' => 5001, 'name' => 'Lahug', 'city_id' => 10],
            ['id' => 5002, 'name' => 'Banilad', 'city_id' => 10],
            ['id' => 5003, 'name' => 'San Isidro', 'city_id' => 10],
            ['id' => 5004, 'name' => 'San Isidro', 'city_id' => 11],
            ['id' => 5005, 'name' => 'Subangdaku', 'city_id' => 11],
            ['id' => 5006, 'name' => 'Lahug (Pob.)', 'city_id' => 20],
            ['id' => 5007, 'name' => 'Poblacion', 'city_id' => 13],
            ['id' => 5008, 'name' => 'Cogon', 'city_id' => 13],
        ]);

        // Projects: one that is plainly one place, two that share a name, and one that has no place yet.
        DB::table('projects')->insert([
            ['id' => 501, 'name' => 'Horizon 101', 'slug' => 'horizon-101', 'city_id' => 10, 'prov_id' => 1, 'brgy_id' => 5001, 'views' => 50, 'complete_address' => null],
            ['id' => 502, 'name' => 'Avida Riala Tower 1', 'slug' => 'avida-riala-1', 'city_id' => 10, 'prov_id' => 1, 'brgy_id' => 5002, 'views' => 40, 'complete_address' => null],
            ['id' => 503, 'name' => 'Avida Riala Tower 2', 'slug' => 'avida-riala-2', 'city_id' => 10, 'prov_id' => 1, 'brgy_id' => 5002, 'views' => 30, 'complete_address' => null],
            ['id' => 504, 'name' => 'Mivesa Garden Residences', 'slug' => 'mivesa', 'city_id' => null, 'prov_id' => null, 'brgy_id' => null, 'views' => 10, 'complete_address' => 'Hernan Cortes St, Subangdaku, Mandaue City, Cebu'],
        ]);
    }
}
