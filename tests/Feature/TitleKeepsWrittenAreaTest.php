<?php

namespace Tests\Feature;

use App\Services\AI\Claude;
use App\Services\OpenAI\ListingCommandService;
use App\Support\WrittenArea;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fakes\FakeClaude;
use Tests\TestCase;

/**
 * The title and description writers keep the area a listing's own title names when it is another barangay of the
 * same city than the saved one. The case it was built for: "Apple One Banawa Heights" is saved under Guadalupe,
 * and the suggested titles said "in Guadalupe, Cebu City" for a listing everyone calls Banawa.
 */
class TitleKeepsWrittenAreaTest extends TestCase
{
    private const CEBU = ['barangay' => 'Guadalupe', 'city' => 'Cebu City', 'province' => 'Cebu'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['barangays', 'cities', 'provinces'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('provinces', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('cities', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('province_id')->nullable();
        });
        Schema::create('barangays', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('city_id');
        });

        DB::table('provinces')->insert([
            ['id' => 1, 'name' => 'Cebu'],
            ['id' => 2, 'name' => 'Palawan'],
            ['id' => 3, 'name' => 'Bohol'],
        ]);
        DB::table('cities')->insert([
            ['id' => 10, 'name' => 'Cebu City', 'province_id' => 1],
            ['id' => 11, 'name' => 'Lapu-lapu City', 'province_id' => 1],
            ['id' => 20, 'name' => 'Puerto Princesa City', 'province_id' => 2],
            ['id' => 30, 'name' => 'Carmen', 'province_id' => 1],
            ['id' => 31, 'name' => 'Carmen', 'province_id' => 3],
        ]);
        DB::table('barangays')->insert([
            ['id' => 100, 'name' => 'Guadalupe', 'city_id' => 10],
            ['id' => 101, 'name' => 'Banawa', 'city_id' => 10],
            ['id' => 102, 'name' => 'Capitol Site', 'city_id' => 10],
            ['id' => 103, 'name' => 'Luz', 'city_id' => 10],
            ['id' => 104, 'name' => 'Basak San Nicolas', 'city_id' => 10],
            ['id' => 105, 'name' => 'Basak Pardo', 'city_id' => 10],
            ['id' => 106, 'name' => 'Tejero (Villa Gonzalo)', 'city_id' => 10],
            ['id' => 107, 'name' => 'Central', 'city_id' => 10],
            ['id' => 110, 'name' => 'Mactan', 'city_id' => 11],
            ['id' => 200, 'name' => 'Santa Monica', 'city_id' => 20],
            ['id' => 201, 'name' => 'Princesa', 'city_id' => 20],
            ['id' => 300, 'name' => 'Guadalupe', 'city_id' => 30],
            ['id' => 301, 'name' => 'Poblacion', 'city_id' => 30],
            ['id' => 310, 'name' => 'Guadalupe', 'city_id' => 31],
            ['id' => 311, 'name' => 'Poblacion', 'city_id' => 31],
        ]);
    }

    public function test_a_title_naming_another_barangay_of_the_city_wins_over_the_saved_one(): void
    {
        $this->assertSame(
            ['written' => 'Banawa', 'saved' => 'Guadalupe', 'source' => 'title'],
            WrittenArea::named('2 BR in Apple One Banawa Heights', self::CEBU),
        );
        // The saved barangay found by its id, as the listing form sends it.
        $this->assertSame(
            ['written' => 'Banawa', 'saved' => 'Capitol Site', 'source' => 'title'],
            WrittenArea::named('For Assume Studio in banawa', ['address_id' => 102]),
        );
        // A name with an alternate in brackets is matched by the name a title would write.
        $this->assertSame('Tejero', WrittenArea::named('Apartment for rent in Tejero', self::CEBU)['written'] ?? null);
    }

    public function test_the_saved_barangay_stays_when_the_title_names_it_or_names_no_barangay(): void
    {
        // Names the saved one: another barangay beside it is only a "near".
        $this->assertNull(WrittenArea::named('Condo in Guadalupe near Banawa', self::CEBU));
        $this->assertNull(WrittenArea::named('Fully furnished 1BR condo', self::CEBU));
        $this->assertNull(WrittenArea::named('', self::CEBU));
        // A barangay of ANOTHER city is not this listing's area.
        $this->assertNull(WrittenArea::named('Condo for sale near Mactan', self::CEBU));
        // Whole words only, and never a name too short to be told from an ordinary word.
        $this->assertNull(WrittenArea::named('Condo in Banawan with Luz view', self::CEBU));
        // "Central" in a building's name is a word, not Cebu City's barangay Central.
        $this->assertNull(WrittenArea::named('Studio Unit Near Seda Central Bloc IT Park', self::CEBU + ['project_name' => 'Vertex Central']));
        // "Princesa" here is the city being named, not the barangay.
        $this->assertNull(WrittenArea::named('House for sale in Puerto Princesa', ['barangay' => 'Santa Monica', 'city' => 'Puerto Princesa City']));
        // No city to look in.
        $this->assertNull(WrittenArea::named('Condo in Banawa', ['barangay' => 'Guadalupe']));
        $this->assertNull(WrittenArea::named('Condo in Banawa', ['barangay' => 'Nowhere', 'city' => 'Cebu City']));
    }

    public function test_two_cities_of_one_name_are_told_apart_by_province_or_left_alone(): void
    {
        $carmen = ['barangay' => 'Guadalupe', 'city' => 'Carmen'];

        $this->assertNull(WrittenArea::named('Lot for sale in Poblacion', $carmen));
        $this->assertSame('Poblacion', WrittenArea::named('Lot for sale in Poblacion', $carmen + ['province' => 'Bohol'])['written'] ?? null);
    }

    public function test_the_longest_name_is_the_one_meant_and_the_project_name_is_read_after_the_title(): void
    {
        $this->assertSame('Basak San Nicolas', WrittenArea::pick('House in Basak San Nicolas', 'Guadalupe', ['Basak', 'Basak San Nicolas', 'Basak Pardo']));

        // The title names no place: the project's name does.
        $this->assertSame(
            ['written' => 'Banawa', 'saved' => 'Guadalupe', 'source' => 'project name'],
            WrittenArea::named('Fully furnished 1BR condo', self::CEBU + ['project_name' => 'Apple One Banawa Heights']),
        );
        // The title names the saved barangay: the project's name does not overrule it.
        $this->assertNull(WrittenArea::named('1BR condo in Guadalupe', self::CEBU + ['project_name' => 'Apple One Banawa Heights']));
    }

    public function test_the_title_writer_is_told_the_titles_area_scores_it_and_says_so_first(): void
    {
        $this->app->instance(Claude::class, $fake = new FakeClaude([FakeClaude::answer([
            'feedback' => 'Add the bedroom count.',
            'suggestions' => [
                ['title' => 'For Sale: 2BR Condo in Banawa, Cebu City'],
                ['title' => 'For Sale: 2BR Condo in Guadalupe, Cebu City'],
            ],
        ])]));

        $context = self::CEBU + ['category' => 'For Sale', 'property_type' => 'Condominium', 'property_subtype' => '2 Bedrooms', 'bedrooms' => 2];
        $result = (new ListingCommandService)->improveTitle('For Sale 2BR Condo in Apple One Banawa Heights', $context);

        $system = $fake->calls[0]['system'];
        $this->assertStringContainsString('Location: Banawa, Cebu City, Cebu', $system);
        $this->assertStringContainsString('NEVER write "Guadalupe" as the location', $system);

        $this->assertStringStartsWith('The title says Banawa, while the barangay saved on this listing is Guadalupe.', $result['feedback']);
        $this->assertStringEndsWith('Add the bedroom count.', $result['feedback']);
        $this->assertSame($result['location_note'].' Add the bedroom count.', $result['feedback']);

        // The suggestion that keeps the title's area is the one the scorer rates higher.
        $this->assertGreaterThan($result['suggestions'][1]['score'], $result['suggestions'][0]['score']);
    }

    public function test_a_title_that_agrees_with_the_saved_barangay_is_written_as_before(): void
    {
        $this->app->instance(Claude::class, $fake = new FakeClaude([
            FakeClaude::answer(['feedback' => 'Good.', 'suggestions' => [['title' => 'For Sale: 2BR Condo in Guadalupe, Cebu City']]]),
            FakeClaude::answer(['description' => 'A condo.']),
            FakeClaude::answer(['description' => 'A condo.']),
        ]));
        $service = new ListingCommandService;

        $result = $service->improveTitle('For Sale 2BR Condo in Guadalupe Cebu City', self::CEBU);

        $this->assertStringContainsString('Location: Guadalupe, Cebu City, Cebu', $fake->calls[0]['system']);
        $this->assertStringNotContainsString('Area name:', $fake->calls[0]['system']);
        $this->assertSame('Good.', $result['feedback']);
        $this->assertArrayNotHasKey('location_note', $result);

        // The description writer follows the same rule.
        $service->generateDescription('For Sale 2BR Condo in Guadalupe Cebu City', self::CEBU);
        $this->assertStringContainsString('Location: Guadalupe, Cebu City, Cebu', $fake->calls[1]['system']);
        $service->generateDescription('For Sale 2BR Condo in Banawa', self::CEBU);
        $this->assertStringContainsString('Location: Banawa, Cebu City, Cebu', $fake->calls[2]['system']);
    }
}
