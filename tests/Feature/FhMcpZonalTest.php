<?php

namespace Tests\Feature;

use App\Mcp\Apps\ZonalApp;
use App\Services\Listing\PriceGuideService;
use App\Services\OpenAI\PriceCommandService;
use App\Services\OpenAI\ZonalCommandService;
use App\Services\Zonal\PropertyTaxes;
use App\Services\Zonal\ZonalValueService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Concerns\CallsOwnMcpTools;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * zonal_value on FH's MCP server: the BIR zonal values ASA-GPT answers with (zonalvalue.ph), for every role, with
 * no switch. A place's records, a size valued at its rate with the sale taxes, a listing's own, and the mistakes
 * told plainly; it writes nothing but the call's record.
 */
final class FhMcpZonalTest extends TestCase
{
    use CallsOwnMcpTools;
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    private string $adminKey;

    private string $agentKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');

        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        $this->createExecutiveReportTables();
        foreach (['2026_11_24_000001_create_mcp_keys_and_calls_tables.php', '2026_11_24_000002_add_who_to_mcp_keys_table.php', '2026_11_24_000003_let_mcp_keys_be_permanent.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);

        $this->adminKey = $this->keyFor($this->id['admin']);
        $this->agentKey = $this->keyFor($this->id['u3']);

        config(['services.zonal.key' => 'zvp_test_key', 'services.zonal.base_url' => 'https://zonal.test/api']);
        $this->fakePartner();
        // Our own places (a name the BIR tables do not have, and the asking-price comparison) are ASA's tests', and read
        // tables this fixture does not build: here none matches.
        $this->mock(PriceCommandService::class, fn (MockInterface $mock) => $mock->shouldReceive('resolvePlace')->andReturn(null));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private static function row(string $barangay, string $street, string $code, float $value, ?string $vicinity = null, string $city = 'CEBU CITY'): array
    {
        return ['province' => 'CEBU', 'city_municipality' => $city, 'barangay' => $barangay, 'street_location' => $street, 'vicinity' => $vicinity, 'classification_code' => $code, 'value_per_sqm' => number_format($value, 2, '.', '')];
    }

    /** The partner API: the name index (with the two Quezons), Cebu City's and Quezon City's summaries, and street rows by "barangay|q". */
    private function fakePartner(): void
    {
        $rows = [
            'LAHUG|' => [
                self::row('LAHUG', 'AVIDA TOWERS RIALA', 'RC', 115000),
                self::row('LAHUG', 'GORORDO AVE', 'RR', 87000, 'SALINAS-PADGET CMPD'),
                self::row('LAHUG', 'ESCARIO ST', 'RR', 30000),
                self::row('LAHUG', 'ALL OTHER LOTS', 'RR', 24000),
            ],
            '|GORORDO' => [self::row('LAHUG', 'GORORDO AVE', 'RR', 40000, 'JY SQUARE')],
            '|AVIDA RIALA' => [self::row('APAS', 'AVIDA RIALA', 'RC', 173000, 'IT PARK')],
        ];
        Http::fake(function (HttpRequest $r) use ($rows) {
            $url = $r->url();
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if (str_contains($url, '/facets/city-province-index')) {
                return Http::response(['pairs' => [['CEBU', 'CEBU CITY'], ['BOHOL', 'TAGBILARAN CITY'], ['BOHOL', 'ALICIA'], ['BOHOL', 'PANGLAO'], ['NCR', 'QUEZON CITY'], ['QUEZON', 'QUEZON'], ['QUEZON', 'LUCENA CITY']]]);
            }
            if (str_contains($url, '/facets/barangays')) {
                return Http::response(['barangays' => ($q['city'] ?? '') === 'CEBU CITY' ? ['LAHUG', 'APAS'] : ['BAGUMBAYAN']]);
            }
            if (str_contains($url, '/partner/zonal-summary')) {
                $city = (string) ($q['city'] ?? '');

                return Http::response([
                    'ok' => true, 'province' => $q['province'] ?? '', 'city' => $city, 'count' => 100,
                    'city_stats' => ['min' => 1000, 'max' => 200000, 'median' => 40000],
                    'barangays' => $city === 'CEBU CITY'
                        ? [['barangay' => 'LAHUG', 'count' => 4, 'min' => 24000, 'max' => 115000, 'median' => 58500, 'classifications' => ['RR', 'RC']], ['barangay' => 'APAS', 'count' => 2, 'min' => 30000, 'max' => 90000, 'median' => 60000, 'classifications' => ['RC']]]
                        : [['barangay' => 'BAGUMBAYAN', 'count' => 3, 'min' => 20000, 'max' => 60000, 'median' => 35000, 'classifications' => ['RR']]],
                ]);
            }
            if (str_contains($url, '/partner/zonal-values')) {
                $all = $rows[($q['barangay'] ?? '').'|'.($q['q'] ?? '')] ?? [];
                if (isset($q['classification_code'])) {
                    // A city's records of one class, sorted as asked (what a budget reads, lowest first).
                    $all = array_values(array_filter([self::row('LAHUG', 'ESCARIO ST', 'RR', 30000), self::row('LAHUG', 'GORORDO AVE', 'RR', 87000), self::row('APAS', 'APAS ROAD', 'RR', 28000), self::row('LAHUG', 'AVIDA TOWERS RIALA', 'RC', 115000)], fn (array $r) => $r['classification_code'] === $q['classification_code']));
                    usort($all, fn (array $a, array $b) => ($q['sort'] ?? '') === 'value_asc' ? (float) $a['value_per_sqm'] <=> (float) $b['value_per_sqm'] : (float) $b['value_per_sqm'] <=> (float) $a['value_per_sqm']);
                }

                return Http::response(['current_page' => 1, 'data' => $all, 'last_page' => 1, 'per_page' => 100, 'total' => count($all)]);
            }

            return Http::response([], 404);
        });
    }

    public function test_every_role_is_offered_it_read_only_and_with_no_switch(): void
    {
        foreach ([$this->adminKey, $this->agentKey] as $key) {
            $tool = collect($this->rpc('tools/list', [], $key)->json('result.tools'))->firstWhere('name', 'zonal_value');
            $this->assertNotNull($tool);
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $this->assertFalse($tool['annotations']['destructiveHint']);
        }
        $this->assertStringContainsString('zonal_value', (string) $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']], $this->agentKey)->json('result.instructions'));
        $guide = $this->tool('my_guide', [], $this->agentKey)['data'];
        $this->assertContains('BIR zonal values', array_column($guide['sections'], 'title'));
    }

    public function test_a_barangay_values_a_size_at_the_class_median_and_works_out_the_taxes(): void
    {
        $answer = $this->tool('zonal_value', ['barangay' => 'Lahug', 'city' => 'Cebu City', 'area_sqm' => 300, 'land_class' => 'residential'], $this->agentKey);

        $this->assertFalse($answer['is_error'], $answer['text']);
        $d = $answer['data'];
        $this->assertSame('barangay', $d['scope']);
        $this->assertSame('Lahug, Cebu City', $d['place']);
        $this->assertSame(['Residential', 'Residential condominium'], array_column($d['classes'], 'class'));
        // The class's own records, highest first; the condo is not residential land.
        $this->assertSame(4, $d['records_total']);
        $this->assertSame(['GORORDO AVE', 'ESCARIO ST', 'ALL OTHER LOTS'], array_column($d['records'], 'street'));
        $e = $d['estimate'];
        $this->assertSame(['median', 'Residential', 'lot'], [$e['basis'], $e['class'], $e['area_kind']]);
        $this->assertNull($e['rate_per_sqm']);
        $this->assertEquals(['about' => 9000000, 'min' => 7200000, 'max' => 26100000], $e['zonal_value']); // 30,000 median × 300, and the class's 24,000 to 87,000
        $this->assertSame('zonal value (about)', $e['taxes']['computed_on']);
        $this->assertEquals(['cgt' => 540000, 'dst' => 135000, 'transfer' => 67500, 'registration' => 22500, 'notarial' => 90000], self::amounts($e['taxes']));
        $this->assertEquals(0.75, $e['taxes']['rates']['transfer_tax_up_to_percent'], 'Cebu City is a city.');
        $this->assertSame('https://zonalvalue.ph/zonal-value/cebu-city/lahug', $d['page']);
        $this->assertStringContainsString('may differ from market prices', $d['disclaimer']);
    }

    public function test_a_street_record_is_the_rate_and_the_taxes_are_on_the_higher_of_price_and_zonal_value(): void
    {
        $below = $this->tool('zonal_value', ['street' => 'Gorordo Avenue', 'city' => 'Cebu City', 'area_sqm' => 300, 'price' => 10000000], $this->adminKey)['data'];

        $this->assertSame('street', $below['scope']);
        $e = $below['estimate'];
        $this->assertSame('record', $e['basis']);
        $this->assertEquals(40000, $e['rate_per_sqm']);
        $this->assertEquals(12000000, $e['zonal_value']);
        $this->assertSame(['Lahug', 'GORORDO AVE', 'JY SQUARE'], [$e['records'][0]['barangay'], $e['records'][0]['street'], $e['records'][0]['vicinity']]);
        $this->assertSame('zonal value', $e['taxes']['computed_on']);
        $this->assertEquals(720000, self::amounts($e['taxes'])['cgt']);
        $this->assertEquals(100000, self::amounts($e['taxes'])['notarial'], 'The notary on the price, not the zonal value.');

        $above = $this->tool('zonal_value', ['street' => 'Gorordo Avenue', 'city' => 'Cebu City', 'area_sqm' => 300, 'price' => 15000000], $this->adminKey)['data']['estimate'];
        $this->assertSame('price', $above['taxes']['computed_on']);
        $this->assertEquals(['cgt' => 900000, 'dst' => 225000, 'transfer' => 112500, 'registration' => 37500, 'notarial' => 150000], self::amounts($above['taxes']));
        $this->assertEquals(900000, $above['taxes']['seller_total']);
        $this->assertEquals(1.25, $above['price_vs_zonal']);

        // A price and no size: the taxes are at least those on the price.
        $noSize = $this->tool('zonal_value', ['street' => 'Gorordo Avenue', 'city' => 'Cebu City', 'price' => 15000000], $this->adminKey)['data']['estimate'];
        $this->assertArrayNotHasKey('zonal_value', $noSize);
        $this->assertTrue($noSize['taxes']['at_least']);
        $this->assertEquals(900000, self::amounts($noSize['taxes'])['cgt']);
    }

    public function test_a_city_ranks_its_barangays_and_a_province_lists_its_cities(): void
    {
        $city = $this->tool('zonal_value', ['city' => 'Cebu City', 'area_sqm' => 200], $this->agentKey)['data'];
        $this->assertSame('city', $city['scope']);
        $this->assertSame(['Apas', 'Lahug'], array_column($city['barangays'], 'barangay'));
        $this->assertArrayNotHasKey('classes', $city);
        $this->assertStringContainsString('needs the barangay', implode(' ', $city['notes']));

        $province = $this->tool('zonal_value', ['province' => 'Bohol'], $this->agentKey)['data'];
        $this->assertSame('province', $province['scope']);
        $this->assertSame(['Tagbilaran City', 'Alicia', 'Panglao'], $province['cities']);
    }

    public function test_quezon_city_is_the_city_in_ncr_not_the_town_in_quezon_province(): void
    {
        $zonal = app(ZonalValueService::class);
        foreach (['', 'Metro Manila', 'NCR'] as $province) {
            $this->assertSame(['province' => 'NCR', 'city' => 'QUEZON CITY', 'barangay' => 'BAGUMBAYAN'], $zonal->resolve($province, 'Quezon City', 'Bagumbayan'), $province);
        }
        $this->assertSame(['province' => 'QUEZON', 'city' => 'QUEZON', 'barangay' => null], $zonal->resolve('Quezon', 'Quezon'));
        $this->assertSame(['province' => 'QUEZON', 'city' => 'LUCENA CITY', 'barangay' => null], $zonal->resolve('Quezon', 'Lucena City'));

        $d = $this->tool('zonal_value', ['city' => 'Quezon City'], $this->agentKey)['data'];
        $this->assertSame(['Quezon City', 'NCR'], [$d['place'], $d['province']]);
    }

    public function test_a_listing_answers_with_its_own_class_size_and_price(): void
    {
        $this->mock(ZonalCommandService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('listingZonal')->with(615)->once()->andReturn([
                'zonal' => ['province' => 'CAMARINES SUR', 'city' => 'NAGA CITY', 'barangay' => 'SAN FELIPE', 'barangay_stats' => ['count' => 20, 'min' => 1000, 'max' => 9600, 'median' => 6600], 'city_stats' => null, 'source' => 'zonalvalue.ph', 'source_url' => 'https://zonalvalue.ph/zonal-value/naga-city/san-felipe', 'disclaimer' => ZonalValueService::DISCLAIMER],
                'estimate' => [
                    'class' => 'residential', 'class_label' => 'Residential', 'area_sqm' => 189.0, 'area_kind' => 'lot', 'price' => 6500000.0, 'basis' => 'median', 'candidates' => [],
                    'min' => 4000, 'max' => 9600, 'median' => 6000, 'count' => 3,
                    'listing' => ['id' => 615, 'name' => 'Japanese-inspired 2-storey home', 'asking' => 6500000.0, 'kind' => 'house and lot'],
                    'land_only' => true, 'rental' => false, 'assume' => false, 'rates' => PropertyTaxes::rates(PropertyTaxes::TRANSFER_CITY),
                    'purpose' => 'sale', 'who_pays' => false, 'conjugal' => false, 'family_home' => false,
                    'streets' => [['s' => 'MAGSAYSAY AVE', 'c' => 'RR', 'p' => 9600], ['s' => 'SAN FELIPE ROAD', 'c' => 'RR', 'p' => 6000], ['s' => 'ALL OTHER LOTS', 'c' => 'RR', 'p' => 4000]],
                    'others' => ['s' => 'ALL OTHER LOTS', 'c' => 'RR', 'p' => 4000],
                ],
            ]);
        });

        $d = $this->tool('zonal_value', ['listing_id' => 615], $this->agentKey)['data'];

        $this->assertSame(['listing', 'San Felipe, Naga City'], [$d['scope'], $d['place']]);
        $this->assertSame(['id' => 615, 'name' => 'Japanese-inspired 2-storey home', 'kind' => 'house and lot', 'asking_price' => 6500000], $d['listing']);
        $e = $d['estimate'];
        $this->assertEquals(['about' => 1134000, 'min' => 756000, 'max' => 1814400], $e['zonal_value']);
        $this->assertSame('price', $e['taxes']['computed_on']);
        $this->assertEquals(390000, self::amounts($e['taxes'])['cgt']);
        $this->assertStringContainsString('land only', $e['land_only']);
        $this->assertSame(['MAGSAYSAY AVE', 'SAN FELIPE ROAD', 'ALL OTHER LOTS'], array_column($d['records'], 'street'));
        $this->assertEquals(4000, $d['all_other_lots']['per_sqm']);
    }

    /** @return array<string, float> each tax and fee by its key, the seller's and the buyer's */
    private static function amounts(array $taxes): array
    {
        return array_column([...$taxes['seller'], ...$taxes['buyer']], 'amount', 'key');
    }

    public function test_an_inheritance_and_a_donation_are_taxed_on_the_zonal_value(): void
    {
        // 300 sqm at Gorordo Avenue's ₱40,000 is ₱12,000,000.
        $estate = $this->tool('zonal_value', ['street' => 'Gorordo Avenue', 'city' => 'Cebu City', 'area_sqm' => 300, 'transfer_by' => 'inheritance'], $this->agentKey)['data']['estimate']['taxes'];
        $this->assertSame('inheritance (estate tax)', $estate['kind']);
        $this->assertEquals([12000000, 7000000, 420000], [$estate['value'], $estate['net_estate'], $estate['tax']], 'Less the ₱5M standard deduction, 6%.');
        $this->assertEquals(['tax' => 60000], array_intersect_key($estate['if_conjugal'], ['tax' => 1]), 'Half is the spouse\'s: ₱6M less ₱5M.');
        $this->assertEquals(90000, $estate['transfer_tax']);

        $home = $this->tool('zonal_value', ['street' => 'Gorordo Avenue', 'city' => 'Cebu City', 'area_sqm' => 300, 'transfer_by' => 'inheritance', 'family_home' => true], $this->agentKey)['data']['estimate']['taxes'];
        $this->assertEquals([10000000, 0, 0], [$home['family_home_deduction'], $home['net_estate'], $home['tax']]);

        $gift = $this->tool('zonal_value', ['street' => 'Gorordo Avenue', 'city' => 'Cebu City', 'area_sqm' => 300, 'transfer_by' => 'donation', 'conjugal' => true], $this->agentKey)['data']['estimate']['taxes'];
        $this->assertEquals([2, 11500000, 690000], [$gift['donors'], $gift['taxable'], $gift['tax']], 'Two donors of ₱6M, each less ₱250,000.');
    }

    public function test_the_taxes_alone_on_a_price_with_no_place(): void
    {
        $d = $this->tool('zonal_value', ['price' => 3000000, 'transfer_by' => 'sale'], $this->agentKey)['data'];

        $this->assertSame('taxes', $d['scope']);
        $this->assertEquals(['cgt' => 180000, 'dst' => 45000, 'transfer' => 22500, 'registration' => 7500, 'notarial' => 30000], self::amounts($d['taxes']));
        $this->assertEquals(105000, $d['taxes']['buyer_total']);
        $this->assertStringContainsString('zonal value', $d['notes'][0]);

        $estate = $this->tool('zonal_value', ['price' => 8000000, 'transfer_by' => 'inheritance'], $this->agentKey)['data']['taxes'];
        $this->assertEquals(180000, $estate['tax']);
    }

    public function test_a_budget_finds_where_the_zonal_value_fits(): void
    {
        $d = $this->tool('zonal_value', ['city' => 'Cebu City', 'budget' => 6000000, 'area_sqm' => 200], $this->agentKey)['data'];

        $this->assertSame('budget', $d['scope']);
        $b = $d['budget'];
        $this->assertEquals(30000, $b['max_per_sqm']);
        $this->assertSame([2, 3], [$b['records_within'], $b['records_of_the_class']], 'The two at ₱30,000 or less of three residential records.');
        $this->assertSame(['Lahug', 'Apas'], array_column($b['barangays'], 'barangay'));
        $this->assertSame('ESCARIO ST', $b['barangays'][0]['highest_records'][0]['street']);

        $needs = $this->tool('zonal_value', ['city' => 'Cebu City', 'budget' => 6000000], $this->agentKey);
        $this->assertTrue($needs['is_error']);
        $this->assertStringContainsString('area_sqm', $needs['text']);
    }

    public function test_bargains_carry_each_listings_photo_for_the_cards(): void
    {
        $listing = fn (string $name, ?string $photo): int => DB::table('listings')->insertGetId(['name' => $name, 'slug' => Str::slug($name), 'price' => 2184000, 'featured_photo' => $photo, 'category_id' => 1, 'property_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $lot = $listing('Lot in Talamban', json_encode(['https://photos.example.com/lot.jpg', 'https://photos.example.com/side.jpg']));
        $condo = $listing('Condo in Labangon', null);
        $item = fn (int $id, string $name, string $basis): array => ['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'kind' => 'residential lot', 'barangay' => 'Talamban', 'price' => 2184000.0, 'area_sqm' => 156.0, 'area_kind' => 'lot', 'ppsqm' => 14000.0, 'zonal' => 26375.0, 'zonal_class' => 'Residential', 'basis' => $basis, 'ratio' => 0.53];
        $this->mock(ZonalCommandService::class, fn (MockInterface $mock) => $mock->shouldReceive('lookup')->once()->andReturn(['reason' => null, 'insight' => ['data' => [
            'scope' => 'bargains', 'label' => 'Cebu City', 'place' => ['province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => null], 'class_focus' => null, 'note' => null, 'stats' => null,
            'bargains' => ['items' => [$item($lot, 'Lot in Talamban', 'typical'), $item($condo, 'Condo in Labangon', 'record')], 'checked' => 12, 'barangays' => 3, 'floor' => 0.5, 'to_check' => 0, 'to_check_items' => []],
        ]]]));

        $listings = $this->tool('zonal_value', ['city' => 'Cebu City', 'bargains' => true], $this->agentKey)['data']['bargains']['listings'];

        $this->assertSame(['https://photos.example.com/lot.jpg', null], array_column($listings, 'photo'), 'The first of each listing\'s photos, as its card on the website.');
        $this->assertSame(['the typical rate of its class in the barangay', 'its building or street'], array_column($listings, 'zonal_of'));
    }

    public function test_a_point_is_valued_where_it_is_with_how_it_was_found(): void
    {
        // The point's place: Google's address when the server has a key, else our nearest listing pins (ZonalCommandService).
        $zonal = \Mockery::mock(ZonalCommandService::class, [app(ZonalValueService::class), app(PriceCommandService::class), app(PriceGuideService::class)])->makePartial();
        $zonal->shouldReceive('placeAtPoint')->with(10.3304, 123.9066)->andReturn(['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => 'Lahug', 'street' => null, 'how' => 'listings']);
        $zonal->shouldReceive('placeAtPoint')->with(5.0, 120.0)->andReturn(null);
        $this->app->instance(ZonalCommandService::class, $zonal);

        $d = $this->tool('zonal_value', ['latitude' => 10.3304, 'longitude' => 123.9066, 'area_sqm' => 300, 'land_class' => 'residential'], $this->agentKey)['data'];

        $this->assertSame(['barangay', 'Lahug, Cebu City'], [$d['scope'], $d['place']]);
        $this->assertSame(['barangay' => 'Lahug', 'city' => 'Cebu City'], $d['located']['found']);
        $this->assertStringContainsString('nearest the point', $d['located']['how'], 'Said how it was found, so the person checks the barangay.');
        $this->assertEquals(['about' => 9000000, 'min' => 7200000, 'max' => 26100000], $d['estimate']['zonal_value']);

        $this->assertStringContainsString('not near any listing of ours', $this->tool('zonal_value', ['latitude' => 5.0, 'longitude' => 120.0], $this->agentKey)['text']);
        $this->assertTrue($this->tool('zonal_value', ['latitude' => 10.3], $this->agentKey)['is_error'], 'A latitude needs its longitude.');
        $this->assertTrue($this->tool('zonal_value', ['latitude' => 40.7, 'longitude' => -74.0], $this->agentKey)['is_error'], 'Only the Philippines.');
    }

    public function test_a_building_named_with_no_city_is_found_through_our_developments(): void
    {
        if (! Schema::hasColumn('projects', 'brgy_id')) {
            Schema::table('projects', fn (Blueprint $t) => $t->unsignedBigInteger('brgy_id')->nullable());
        }
        $province = DB::table('provinces')->insertGetId(['name' => 'Cebu']);
        $cebu = DB::table('cities')->insertGetId(['name' => 'Cebu City', 'province_id' => $province]);
        $cdo = DB::table('cities')->insertGetId(['name' => 'Cagayan de Oro City', 'province_id' => DB::table('provinces')->insertGetId(['name' => 'Misamis Oriental'])]);
        DB::table('projects')->insert([['name' => 'Avida Towers Riala', 'slug' => 'riala', 'city_id' => $cebu], ['name' => 'Avida Towers Aspira', 'slug' => 'aspira', 'city_id' => $cdo]]);

        $d = $this->tool('zonal_value', ['street' => 'Avida Towers Riala', 'area_sqm' => 36], $this->agentKey)['data'];

        $this->assertSame(['street', 'Cebu City'], [$d['scope'], $d['city']]);
        $this->assertEquals(173000, $d['estimate']['rate_per_sqm']);
        $this->assertEquals(6228000, $d['estimate']['zonal_value']);
        $this->assertStringContainsString('No city was given: Cebu City is where our developments list has Avida Towers Riala', implode(' ', $d['notes']));

        // "Avida" fits developments in two cities: asked for the city, not guessed.
        $this->assertTrue($this->tool('zonal_value', ['street' => 'Avida'], $this->agentKey)['is_error']);
    }

    public function test_a_listing_by_its_link(): void
    {
        $this->mock(ZonalCommandService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('listingIdBySlug')->with('one-bedroom-condo-for-sale')->andReturn(615);
            $mock->shouldReceive('listingIdBySlug')->with('gone')->andReturn(null);
            $mock->shouldReceive('listingZonal')->with(615)->andReturn(['zonal' => ['province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => 'LAHUG', 'barangay_stats' => ['count' => 4, 'min' => 24000, 'max' => 115000, 'median' => 58500], 'source_url' => 'https://zonalvalue.ph/zonal-value/cebu-city/lahug'], 'estimate' => null]);
        });

        $d = $this->tool('zonal_value', ['listing' => 'https://filipinohomes.com/one-bedroom-condo-for-sale?utm_source=fb'], $this->agentKey)['data'];
        $this->assertSame(['listing', 'Lahug, Cebu City'], [$d['scope'], $d['place']]);

        $gone = $this->tool('zonal_value', ['listing' => 'filipinohomes.com/gone'], $this->agentKey);
        $this->assertTrue($gone['is_error']);
        $this->assertStringContainsString('No Filipino Homes listing has that link', $gone['text']);
    }

    public function test_claude_shows_the_answer_as_a_box_like_the_websites_zonal_panel(): void
    {
        $tool = collect($this->rpc('tools/list', [], $this->agentKey)->json('result.tools'))->firstWhere('name', 'zonal_value');
        $this->assertSame('ui://filipinohomes/zonal', $tool['_meta']['ui']['resourceUri']);

        $page = $this->rpc('resources/read', ['uri' => 'ui://filipinohomes/zonal'], $this->agentKey);
        $this->assertSame('text/html;profile=mcp-app', $page->json('result.contents.0.mimeType'));
        $mine = Str::after((string) $page->json('result.contents.0.text'), '<script type="module">');
        $this->assertStringContainsString("callServerTool('zonal_value'", $mine, 'A tapped barangay or city opens in the box, through zonal_value.');
        $this->assertSame(1, substr_count($mine, 'callServerTool('), 'It calls nothing else.');
        $this->assertStringNotContainsString('innerHTML', $mine, 'Every value goes in as text.');
        $this->assertStringContainsString('img.src = it.photo', $mine, 'A bargain is a card with its listing photo.');
        config(['filesystems.disks.s3.url' => 'https://photos.example.com', 'filesystems.disks.s3.bucket' => 'fh', 'filesystems.disks.s3.region' => 'ap-southeast-1']);
        $meta = app(ZonalApp::class)->resolvedAppMeta();
        $this->assertArrayNotHasKey('domain', $meta);
        $this->assertSame(['https://photos.example.com', 'https://fh.s3.ap-southeast-1.amazonaws.com'], $meta['csp']['resourceDomains'], 'It loads the photos from our storage, and nothing else.');

        // The calculator's inputs ride on the estimate.
        $e = $this->tool('zonal_value', ['street' => 'Gorordo Avenue', 'city' => 'Cebu City', 'area_sqm' => 300], $this->agentKey)['data']['estimate'];
        $this->assertSame(['sale', false, false], [$e['purpose'], $e['conjugal'], $e['family_home']]);
        $this->assertEquals(0.75, $e['tax_rates']['transfer']);
    }

    public function test_mistakes_are_told_plainly_and_on_record(): void
    {
        $nothing = $this->tool('zonal_value', [], $this->agentKey);
        $this->assertTrue($nothing['is_error']);
        $this->assertStringContainsString('Name a place', $nothing['text']);

        $unknown = $this->tool('zonal_value', ['city' => 'Atlantis'], $this->agentKey);
        $this->assertTrue($unknown['is_error']);
        $this->assertStringContainsString('no place called Atlantis', $unknown['text']);

        $this->assertTrue($this->tool('zonal_value', ['city' => 'Cebu City', 'land_class' => 'castle'], $this->agentKey)['is_error']);

        config(['services.zonal.key' => null]);
        $this->app->forgetInstance(ZonalValueService::class);
        $off = $this->tool('zonal_value', ['city' => 'Cebu City'], $this->agentKey);
        $this->assertTrue($off['is_error']);
        $this->assertStringContainsString('not available right now', $off['text']);

        $this->assertSame(4, DB::table('mcp_calls')->where('tool', 'zonal_value')->where('outcome', 'error')->count());
    }

    public function test_it_writes_nothing_but_the_record_of_the_call(): void
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        foreach ([['barangay' => 'Lahug', 'city' => 'Cebu City', 'area_sqm' => 300], ['street' => 'Gorordo Avenue', 'city' => 'Cebu City'], ['city' => 'Cebu City', 'asking_prices' => true], ['province' => 'Bohol']] as $arguments) {
            $this->assertFalse($this->tool('zonal_value', $arguments, $this->agentKey)['is_error']);
        }

        $this->assertNotEmpty($writes);
        foreach ($writes as $sql) {
            $this->assertSame(1, preg_match('/^\s*(?:insert\s+into|update|delete\s+from)\s+[`"\[]?(\w+)/i', $sql, $target), $sql);
            $this->assertContains($target[1], ['mcp_calls', 'mcp_keys'], $sql);
        }
    }
}
