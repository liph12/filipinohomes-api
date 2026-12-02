<?php

namespace Tests\Feature;

use App\Services\ListingDrafts\BriefDraftBuilder;
use App\Services\ListingDrafts\DraftCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesListingDraftTables;
use Tests\TestCase;

/**
 * The server's port of the website's "Create listing from this brief" (BriefDraftBuilder) against what the website's own
 * builder makes. tests/Fixtures/brief-listing-parity.json holds a set of seller briefs and, for each, what the real
 * src/lib/briefListing.ts made of it (scripts/emit-brief-listing-fixture.mjs in the website writes it): the title, the
 * description and every field it maps. Each case here runs through the PHP builder and has to come out the same.
 *
 * Two things are held back on purpose, and the test says which: a title with no property type in it ("for Sale") and a
 * description that is only a full stop are not kept (a prepared listing without a title asks for one).
 */
class BriefDraftBuilderTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesListingDraftTables;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->createExecutiveReportTables();
        $this->createListingDraftTables();
        $this->seedExecutiveScenario();
        $this->seedListingWords();
    }

    // ── The fixture ─────────────────────────────────────────────────────────

    /** @return array{references: array<string, array<string, mixed>>, cases: list<array<string, mixed>>} */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/brief-listing-parity.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}> */
    public static function cases(): array
    {
        $fixture = self::fixture();
        $cases = [];

        foreach ($fixture['cases'] as $case) {
            $cases[$case['name']] = [$fixture['references'][$case['reference']], $case];
        }

        return $cases;
    }

    /**
     * The names the site's lists held when the case was made, as FH's tables: what the seeders give, or a sparse set.
     *
     * @param  array<string, mixed>  $reference
     */
    private function holdTheWords(array $reference): void
    {
        foreach (['categories', 'property_subtypes', 'property_types', 'furnishings', 'amenities', 'projects'] as $table) {
            DB::table($table)->delete();
        }

        DB::table('categories')->insert($reference['categories']);

        foreach ($reference['types'] as $type) {
            DB::table('property_types')->insert(['id' => $type['id'], 'name' => $type['name']]);

            foreach ($type['subtypes'] as $subtype) {
                DB::table('property_subtypes')->insert(['id' => $subtype['id'], 'name' => $subtype['name'], 'property_type_id' => $type['id']]);
            }
        }

        DB::table('furnishings')->insert($reference['furnishings']);
        DB::table('amenities')->insert(array_map(fn (array $row): array => $row + ['slug' => null], $reference['amenities']));

        foreach ($reference['projects'] as $project) {
            DB::table('projects')->insert($project + ['slug' => null, 'city_id' => null, 'prov_id' => null, 'brgy_id' => null, 'views' => 0]);
        }

        DraftCatalog::flush();
    }

    /** @return list<string> the keys of the photos a case sent, as the API holds them */
    private function keys(int $count): array
    {
        return array_map(fn (int $n): string => "/filipinohomes-new/briefs/abc23456/photo-{$n}.webp", $count === 0 ? [] : range(1, $count));
    }

    // ── Parity ──────────────────────────────────────────────────────────────

    #[DataProvider('cases')]
    public function test_the_port_makes_what_the_websites_builder_makes(array $reference, array $case): void
    {
        $this->holdTheWords($reference);
        $expected = $case['expected'];
        $profile = $case['brief']['profile'];

        $built = BriefDraftBuilder::build($profile, $this->keys($case['brief']['photo_count']));
        $payload = $built['payload'];

        // A title with no type in it, and a description that is only a full stop, are not kept.
        if (mb_strlen($expected['title']) >= 10) {
            $this->assertSame($expected['title'], $payload['name'] ?? null, 'title');
        } else {
            $this->assertArrayNotHasKey('name', $payload, 'a title too short to keep');
        }

        if (trim($expected['description'], ' .') !== '') {
            $this->assertSame($expected['description'], $payload['description'] ?? null, 'description');
        } else {
            $this->assertArrayNotHasKey('description', $payload, 'a description with nothing in it');
        }

        $this->assertSame($expected['category'], DraftCatalog::categoryName($payload['category_id'] ?? null), 'category');
        $this->assertSame($expected['type'], DraftCatalog::typeName($payload['property_type_id'] ?? null), 'type');
        $this->assertSame($expected['subtype'], DraftCatalog::subtypeName($payload['property_subtype_id'] ?? null), 'subtype');
        $this->assertSame($expected['furnishing'], DraftCatalog::furnishingName($payload['furnishing_id'] ?? null), 'furnishing');
        $this->assertSame($expected['turnover_status'], $payload['turnover_status'] ?? null, 'turnover');

        foreach (['bedroom_count', 'bathroom_count', 'garage_count'] as $count) {
            $this->assertSame($expected[$count] === null ? null : (int) $expected[$count], $payload[$count] ?? null, $count);
        }

        foreach (['lot_area', 'floor_area', 'price'] as $number) {
            $this->assertSame($expected[$number] === null ? null : (float) $expected[$number], isset($payload[$number]) ? (float) $payload[$number] : null, $number);
        }

        $this->assertSame($expected['amenities'], $payload['amenities'] ?? [], 'amenities');
        $this->assertSame($expected['project']['id'] ?? null, $payload['project_id'] ?? null, 'project');
        $this->assertSame($expected['geo_lat'] === null ? null : (float) $expected['geo_lat'], $payload['geo_lat'] ?? null, 'pin latitude');
        $this->assertSame($expected['geo_lng'] === null ? null : (float) $expected['geo_lng'], $payload['geo_lng'] ?? null, 'pin longitude');
        $this->assertSame($expected['photo_count'], count($payload['photo_keys'] ?? []), 'photos');
        $this->assertSame($built['photos'], $expected['photo_count']);

        // The place: the brief's own barangay when it names one (the website's address_id), with its city and province.
        if ($expected['barangay_id'] !== null) {
            $this->assertSame((int) $expected['barangay_id'], $payload['barangay_id'] ?? null, 'barangay');
            $this->assertNotNull($payload['city_id'] ?? null);
            $this->assertNotNull($payload['province_id'] ?? null);
        }

        // The street is the first piece of the address the website writes, kept as written.
        $this->assertSame($profile['street'] ?? null, $payload['street'] ?? null, 'street');
    }

    public function test_the_fixture_has_every_answer_the_brief_can_give_to_the_questions_the_title_and_description_are_made_from(): void
    {
        $fixture = self::fixture();
        $names = array_column($fixture['cases'], 'name');

        $this->assertGreaterThanOrEqual(60, count($names));
        $this->assertSame($names, array_values(array_unique($names)), 'a case is named twice');

        // Every answer the brief has for these questions is in some case.
        $used = [];

        foreach ($fixture['cases'] as $case) {
            foreach (['completion', 'title', 'occupancy', 'ownership', 'property_type', 'furnishing'] as $question) {
                if (isset($case['brief']['profile'][$question])) {
                    $used[$question][$case['brief']['profile'][$question]] = true;
                }
            }

            foreach ($case['brief']['profile']['features'] ?? [] as $feature) {
                $used['features'][$feature] = true;
            }
        }

        foreach (['completion', 'title', 'occupancy', 'ownership', 'property_type', 'furnishing', 'features'] as $question) {
            $all = array_column(config("briefs.seller.questions.{$question}.options"), 0);
            $this->assertSame([], array_values(array_diff($all, array_keys($used[$question] ?? []))), "{$question}: an answer no case has");
        }
    }

    // ── What the port does on its own ───────────────────────────────────────

    public function test_the_place_is_found_by_the_names_when_the_brief_has_no_ids_and_only_when_they_mean_one_place(): void
    {
        $this->holdTheWords(self::fixture()['references']['real']);

        $one = BriefDraftBuilder::build(['property_type' => 'house_lot', 'city' => 'Cebu City', 'barangay' => 'Lahug'], [])['payload'];
        $this->assertSame(5001, $one['barangay_id']);
        $this->assertSame(10, $one['city_id']);
        $this->assertSame(1, $one['province_id']);

        // The same name in two provinces is not guessed, and what the client typed is not repeated in what is told.
        DB::table('cities')->insert(['id' => 99, 'name' => 'Oroquieta', 'province_id' => 1]);
        DB::table('cities')->insert(['id' => 98, 'name' => 'Oroquieta', 'province_id' => 2]);
        $two = BriefDraftBuilder::build(['property_type' => 'house_lot', 'city' => 'Oroquieta'], []);
        $this->assertArrayNotHasKey('city_id', $two['payload']);
        $this->assertNotEmpty($two['check']);
        $this->assertStringNotContainsString('Oroquieta', implode(' ', $two['check']));

        // Nothing typed, nothing to find.
        $this->assertSame([], BriefDraftBuilder::build(['property_type' => 'house_lot'], [])['check']);
    }

    public function test_the_ids_in_the_brief_are_trusted_only_as_far_as_they_are_fhs_rows(): void
    {
        $this->holdTheWords(self::fixture()['references']['real']);

        // A barangay that is not one: the city id is used instead; neither: nothing.
        $city = BriefDraftBuilder::build(['property_type' => 'house_lot', 'barangay_id' => '999999', 'city_id' => '11'], [])['payload'];
        $this->assertArrayNotHasKey('barangay_id', $city);
        $this->assertSame(11, $city['city_id']);
        $this->assertSame(1, $city['province_id']);

        $none = BriefDraftBuilder::build(['property_type' => 'house_lot', 'barangay_id' => '999999', 'city_id' => '999999'], [])['payload'];
        $this->assertArrayNotHasKey('barangay_id', $none);
        $this->assertArrayNotHasKey('city_id', $none);
    }

    public function test_a_project_with_a_place_gives_it_when_the_brief_has_none_and_never_over_the_briefs_own(): void
    {
        $this->holdTheWords(self::fixture()['references']['real']);
        DB::table('projects')->where('id', 501)->update(['city_id' => 10, 'prov_id' => 1, 'brgy_id' => 5002]);

        $without = BriefDraftBuilder::build(['property_type' => 'condo', 'building' => 'Horizon 101'], []);
        $this->assertSame(501, $without['payload']['project_id']);
        $this->assertSame(5002, $without['payload']['barangay_id']);
        $this->assertSame(1, $without['payload']['province_id']);
        $this->assertNotEmpty($without['check']);

        $with = BriefDraftBuilder::build(['property_type' => 'condo', 'building' => 'Horizon 101', 'barangay_id' => '5001'], []);
        $this->assertSame(501, $with['payload']['project_id']);
        $this->assertSame(5001, $with['payload']['barangay_id']);
        $this->assertSame([], $with['check']);
    }

    public function test_a_project_that_was_deleted_or_only_looks_like_the_building_is_not_joined(): void
    {
        $this->holdTheWords(self::fixture()['references']['real']);
        DB::table('projects')->where('id', 501)->update(['deleted_at' => now()]);

        $this->assertArrayNotHasKey('project_id', BriefDraftBuilder::build(['property_type' => 'condo', 'building' => 'Horizon 101'], [])['payload']);
        $this->assertArrayNotHasKey('project_id', BriefDraftBuilder::build(['property_type' => 'condo', 'building' => 'Avida Riala'], [])['payload']);
        $this->assertSame(503, BriefDraftBuilder::build(['property_type' => 'condo', 'building' => 'avida-riala  tower 2'], [])['payload']['project_id']);
    }

    public function test_what_the_client_typed_is_kept_as_a_prepared_listing_keeps_text(): void
    {
        $this->holdTheWords(self::fixture()['references']['real']);

        $built = BriefDraftBuilder::build([
            'property_type' => 'house_lot',
            'city' => 'Cebu City',
            'building' => "<b>Sunrise</b>\u{200B} Village  [number removed]",
            'street' => "Mabini\u{200B}  <i>Street</i>",
            'barangay' => 'Lahug',
        ], []);

        // A building that holds the privacy filter's placeholder is not used; markup and hidden characters are gone.
        $this->assertSame('Mabini Street', $built['payload']['street']);
        $this->assertStringNotContainsString('Sunrise', $built['payload']['description']);
        $this->assertStringNotContainsString('removed', $built['payload']['description']);
        $this->assertStringNotContainsString('<', $built['payload']['description']);
        $this->assertStringNotContainsString("\u{200B}", $built['payload']['description']);

        $tidy = BriefDraftBuilder::build(['property_type' => 'house_lot', 'city' => 'Cebu City', 'building' => "<b>Sunrise</b>\u{200B}  Village"], []);
        $this->assertStringContainsString('in Sunrise Village, Cebu City.', $tidy['payload']['description']);
    }

    public function test_a_pin_outside_the_philippines_and_a_price_beyond_what_is_kept_are_left_out_and_the_photos_are_capped(): void
    {
        $this->holdTheWords(self::fixture()['references']['real']);

        $built = BriefDraftBuilder::build([
            'property_type' => 'house_lot', 'geo_lat' => '48.858400', 'geo_lng' => '2.294500', 'asking_price' => '999999999999', 'lot_area_sqm' => '250',
        ], [...$this->keys(14), '', 'not-a-key-but-a-string']);

        $this->assertArrayNotHasKey('geo_lat', $built['payload']);
        $this->assertArrayNotHasKey('geo_lng', $built['payload']);
        $this->assertArrayNotHasKey('price', $built['payload']);
        $this->assertNotEmpty($built['check']);
        $this->assertNotContains('map pin', $built['copied']);
        $this->assertNotContains('price', $built['copied']);
        // The site lets a brief hold ten.
        $this->assertCount(10, $built['payload']['photo_keys']);
        $this->assertSame(10, $built['photos']);
    }

    public function test_the_list_of_what_was_copied_names_fields_and_never_what_they_said(): void
    {
        $this->holdTheWords(self::fixture()['references']['real']);

        $profile = [
            'property_type' => 'condo', 'bedrooms' => '2', 'street' => 'Quimpo Boulevard', 'building' => 'Horizon 101', 'barangay_id' => '5001',
            'geo_lat' => '10.331200', 'geo_lng' => '123.907500', 'asking_price' => '4200000',
        ];
        $built = BriefDraftBuilder::build($profile, $this->keys(5));

        $this->assertContains('street', $built['copied']);
        $this->assertContains('map pin', $built['copied']);
        $this->assertContains('project', $built['copied']);
        $this->assertSame(5, $built['photos']);

        $told = json_encode([$built['copied'], $built['check'], $built['photos']]);

        foreach (['Quimpo', 'Horizon', '10.33', '123.90', '4200000', 'photo-1'] as $value) {
            $this->assertStringNotContainsString($value, (string) $told);
        }
    }

    public function test_a_brief_with_nothing_answered_keeps_nothing_it_would_have_to_make_up(): void
    {
        $this->holdTheWords(self::fixture()['references']['real']);

        $built = BriefDraftBuilder::build([], []);

        // The category is always one (the lead is a sale): nothing else is.
        $this->assertSame(['category_id'], array_keys($built['payload']));
        $this->assertSame(['category'], $built['copied']);
        $this->assertSame(0, $built['photos']);
    }
}
