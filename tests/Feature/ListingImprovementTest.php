<?php

namespace Tests\Feature;

use App\Http\Controllers\ListingImprovementController;
use App\Models\Listing;
use App\Models\User;
use App\Services\Listing\ListingImprovementService;
use App\Services\Listing\ListingPriceRules;
use App\Services\OpenAI\CacheService;
use App\Services\OpenAI\ListingCommandService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * "Needs improvement" (GET /listing-improvements, POST /listing-improvements/{listing}/suggest): listings that
 * fall short on quality or SEO, found from their own data, and an AI-suggested title and description.
 *
 * The people: Lead (cebu) leads Alpha with Mia (cebu); Dana (davao) is in no team; an admin with their own agent
 * profile; a secretary of the Cebu office. "Today" is Nov 10, 2026.
 */
class ListingImprovementTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const CEBU_PIN = '{"lat": 10.3157, "lng": 123.8854}';

    /** @var array<string, int> */
    private array $id = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        ListingPriceRules::flush();
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila'));
        $this->createExecutiveReportTables();

        // The columns the checks read that the shared, trimmed schema leaves out.
        Schema::table('properties', function (Blueprint $table) {
            $table->text('photos')->nullable();
            $table->text('description')->nullable();
            $table->text('amenities')->nullable();
            $table->string('address')->nullable();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('geo_city_id')->nullable();
            $table->unsignedBigInteger('furnishing_id')->nullable();
        });
        Schema::table('property_attributes', function (Blueprint $table) {
            $table->unsignedInteger('bedroom_count')->nullable();
            $table->unsignedInteger('bathroom_count')->nullable();
            $table->unsignedInteger('garage_count')->nullable();
            $table->softDeletes();
        });
        Schema::create('nearby_facilities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->text('mall')->nullable();
            $table->timestamps();
        });

        DB::table('property_types')->insert(['id' => 4, 'name' => 'Commercial']);
        DB::table('property_subtypes')->insert(['id' => 41, 'name' => 'Warehouse', 'property_type_id' => 4]);

        [$this->id['lead'], $this->id['leadUser']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Lead', 'last_name' => 'Er']);
        [$this->id['mia'], $this->id['miaUser']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Mia', 'last_name' => 'Member']);
        [$this->id['dana'], $this->id['danaUser']] = $this->makeAgent(['region' => 'davao', 'first_name' => 'Dana', 'last_name' => 'Davao']);
        [$this->id['adminAgent'], $this->id['adminUser']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Ada', 'last_name' => 'Admin'], [], self::ADMIN);
        [, $this->id['secretaryUser']] = $this->makeAgent(['region' => 'cebu'], [], self::SECRETARY);
        $this->id['clientUser'] = $this->makeUser(self::CLIENT);
        $this->makeTeam('Alpha', [$this->id['lead'], $this->id['mia']], leader: $this->id['lead']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ListingPriceRules::flush();

        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * A listing with nothing to improve, unless $o says otherwise. Options on top of makeListing's: photos (a
     * count), desc (the text), pin (JSON), beds, ats (status, with files), ats_until, no_place, agent_status.
     */
    private function listing(int $agentId, array $o = []): int
    {
        $this->n++;
        $id = $this->makeListing($agentId, $o + [
            'name' => "For Sale: Studio Condo in Barangay 10, Cebu City Unit {$this->n}",
            'city' => 10,
            'pin' => self::CEBU_PIN,
        ]);

        $propertyId = (int) DB::table('listings')->where('id', $id)->value('property_id');
        $property = [
            'photos' => json_encode(array_fill(0, $o['photos'] ?? 5, 'https://example.test/p.jpg')),
            'description' => $o['desc'] ?? "Unit {$this->n}: ".str_repeat('a well kept home ', 10),
            'address' => 'Barangay 10, Cebu City, Cebu',
        ];
        DB::table('listings')->where('id', $id)->update([
            'featured_photo' => empty($o['no_featured']) ? json_encode(['https://example.test/p.jpg']) : json_encode([]),
        ]);
        if (isset($o['ats'])) {
            $property += ['ats_status' => $o['ats'], 'has_ats_files' => true];
        }
        if (isset($o['ats_until'])) {
            $property += ['ats_expiration_date' => $o['ats_until'], 'has_ats_files' => true];
        }
        if (! empty($o['no_place'])) {
            $property += ['address_id' => null, 'geo_city_id' => null];
        }
        DB::table('properties')->where('id', $propertyId)->update($property);

        if (isset($o['beds'])) {
            $attributeId = DB::table('properties')->where('id', $propertyId)->value('property_attribute_id');
            DB::table('property_attributes')->where('id', $attributeId)->update(['bedroom_count' => $o['beds']]);
        }

        return $id;
    }

    /** @return array<int, list<string>> listing id => its reasons, for everyone's listings */
    private function reasons(array $filters = []): array
    {
        $rows = app(ListingImprovementService::class)->list([], $filters + ['per_page' => 100])['listings']['rows'];

        return array_column($rows, 'reasons', 'id');
    }

    private function request(int $userId, array $query = [], string $method = 'GET'): Request
    {
        $request = Request::create('/api/listing-improvements', $method, $query);
        $request->setUserResolver(fn () => User::query()->findOrFail($userId));

        return $request;
    }

    /** @return array<string, mixed> */
    private function index(int $userId, array $query = []): array
    {
        return app(ListingImprovementController::class)->index($this->request($userId, $query))->getData(true);
    }

    private function suggest(int $userId, int $listingId, array $body = []): JsonResponse
    {
        return app()->call([app(ListingImprovementController::class), 'suggest'], [
            'request' => $this->request($userId, $body, 'POST'),
            'listing' => Listing::query()->findOrFail($listingId),
        ]);
    }

    /** The AI is never called for real: these are the answers it gives, and what it was asked is kept. */
    private function fakeAi(?array $title = null, ?array $description = null): \stdClass
    {
        $asked = new \stdClass;
        $asked->title = null;
        $asked->description = null;

        $ai = Mockery::mock(ListingCommandService::class);
        $ai->shouldReceive('improveTitle')->andReturnUsing(function ($current, $context) use ($asked, $title) {
            $asked->title = [$current, $context];

            return $title;
        });
        $ai->shouldReceive('generateDescription')->andReturnUsing(function ($forTitle, $context) use ($asked, $description) {
            $asked->description = [$forTitle, $context];

            return $description;
        });
        $this->app->instance(ListingCommandService::class, $ai);

        $limits = Mockery::mock(CacheService::class);
        $limits->shouldReceive('updateDailyLimit')->andReturn(response()->json(['status' => 'ok']));
        $this->app->instance(CacheService::class, $limits);

        return $asked;
    }

    // ── What is listed ──────────────────────────────────────────────────────

    public function test_a_complete_listing_is_not_listed_and_each_shortfall_is_its_own_reason(): void
    {
        $a = $this->id['dana'];
        $fine = $this->listing($a);
        $expected = [
            $this->listing($a, ['photos' => 4]) => ['few_photos'],
            $this->listing($a, ['desc' => str_repeat('a', 119)]) => ['short_description'],
            $this->listing($a, ['pin' => '{"lat": null, "lng": null}']) => ['no_pin'],
            $this->listing($a, ['pin' => '{"lat": 48.85, "lng": 2.35}']) => ['no_pin'],          // a pin in Paris
            $this->listing($a, ['floor' => 5]) => ['no_floor_area'],
            $this->listing($a, ['subtype' => 31, 'floor' => 300, 'lot' => 0]) => ['no_lot_area'], // land is sized by its lot: the form has no floor field for it
            $this->listing($a, ['subtype' => 41, 'floor' => 0, 'lot' => 0]) => ['no_floor_area', 'no_lot_area'], // commercial with neither
            $this->listing($a, ['no_featured' => true]) => ['no_featured_photo'],
            $this->listing($a, ['price' => 990]) => ['price'],
            $this->listing($a, ['no_place' => true]) => ['no_location'],                           // and not "title does not name the place": there is no place to name
            $this->listing($a, ['ats' => 'expired']) => ['ats_expired'],
            $this->listing($a, ['ats_until' => '2026-11-10']) => ['ats_expired'],                 // expires today
            $this->listing($a, ['name' => 'Condo in Cebu']) => ['title_short'],
            $this->listing($a, ['name' => 'For Sale: Studio Condo in Cebu City with a very long title that keeps going on and on and on']) => ['title_long'],
            $this->listing($a, ['name' => 'FOR SALE STUDIO CONDO IN CEBU CITY']) => ['title_caps'],
            $this->listing($a, ['name' => 'For Sale: Studio Condo With Sea View']) => ['title_no_location'],
        ];
        // Not listed: a house with no bedrooms (0 is an answer the form accepts, and a condo's are in its subtype),
        // land sized by its lot, an ATS that expires tomorrow, a title that names the barangay only.
        $this->listing($a, ['subtype' => 21, 'beds' => 0]);
        $this->listing($a, ['subtype' => 11, 'beds' => 0]);
        $this->listing($a, ['subtype' => 31, 'floor' => 0, 'lot' => 300]);
        $this->listing($a, ['subtype' => 41, 'floor' => 0, 'lot' => 300]);   // commercial needs one of the two
        $this->listing($a, ['subtype' => 41, 'floor' => 300, 'lot' => 0]);
        $this->listing($a, ['ats_until' => '2026-11-11']);
        $this->listing($a, ['name' => 'For Sale: Studio Condo in Barangay 10']);

        $reasons = $this->reasons();

        $this->assertArrayNotHasKey($fine, $reasons);
        ksort($reasons);
        $this->assertSame($expected, $reasons);
        $this->assertCount(count($expected), $reasons);
    }

    public function test_the_same_title_or_description_twice_is_listed(): void
    {
        $title = 'For Sale: Studio Condo in Barangay 10, Cebu City';
        $text = str_repeat('the very same words ', 10);

        $t1 = $this->listing($this->id['dana'], ['name' => $title]);
        $t2 = $this->listing($this->id['dana'], ['name' => strtoupper($title[0]).substr($title, 1).' ']); // same but for a trailing space
        $other = $this->listing($this->id['mia'], ['name' => $title]);                                      // another agent's: not a copy of Dana's
        $d1 = $this->listing($this->id['lead'], ['desc' => $text]);
        $d2 = $this->listing($this->id['mia'], ['desc' => $text]);
        // A sold copy does not count: only what the public is shown is compared.
        $this->listing($this->id['lead'], ['name' => 'For Sale: A One Bedroom Condo in Cebu City', 'status' => 'sold']);
        $alone = $this->listing($this->id['lead'], ['name' => 'For Sale: A One Bedroom Condo in Cebu City']);

        $reasons = $this->reasons();

        $this->assertSame(['duplicate_title'], $reasons[$t1]);
        $this->assertSame(['duplicate_title'], $reasons[$t2]);
        $this->assertSame(['duplicate_description'], $reasons[$d1]);
        $this->assertSame(['duplicate_description'], $reasons[$d2]);
        $this->assertArrayNotHasKey($other, $reasons);
        $this->assertArrayNotHasKey($alone, $reasons);
    }

    public function test_only_listings_the_public_is_shown_are_checked(): void
    {
        $bad = ['photos' => 1];
        [$gone] = $this->makeAgent(['status' => 'deactivated']);

        $shown = $this->listing($this->id['dana'], $bad);
        $this->listing($this->id['dana'], $bad + ['status' => 'sold']);
        $this->listing($this->id['dana'], $bad + ['visibility' => 'private']);
        $this->listing($this->id['dana'], $bad + ['flagged' => true]);
        $this->listing($gone, $bad);
        $deleted = $this->listing($this->id['dana'], $bad);
        DB::table('listings')->where('id', $deleted)->update(['deleted_at' => now()]);

        $data = app(ListingImprovementService::class)->list([]);

        $this->assertSame([$shown], array_column($data['listings']['rows'], 'id'));
        $this->assertSame(1, $data['totals']['checked']);
        $this->assertSame(1, $data['totals']['affected']);
    }

    public function test_counts_filters_and_order(): void
    {
        $a = $this->id['dana'];
        $this->listing($a);                                                                     // fine
        $photos = $this->listing($a, ['photos' => 2, 'added' => '2026-11-01 10:00']);
        $title = $this->listing($a, ['name' => 'Condo in Cebu', 'added' => '2026-11-03 10:00']);
        $worst = $this->listing($this->id['mia'], ['name' => 'CONDO', 'photos' => 0, 'price' => 5, 'added' => '2026-10-01 10:00']);

        $data = app(ListingImprovementService::class)->list([]);

        $this->assertSame(4, $data['totals']['checked']);
        $this->assertSame(3, $data['totals']['affected']);
        $this->assertSame(2, $data['totals']['quality']);
        $this->assertSame(2, $data['totals']['seo']);
        $this->assertSame(2, $data['totals']['by_reason']['few_photos']);
        $this->assertSame(2, $data['totals']['by_reason']['title_short']);
        $this->assertSame(1, $data['totals']['by_reason']['title_caps']);
        $this->assertSame(0, $data['totals']['by_reason']['no_pin']);
        // The most to fix first, then the newest.
        $this->assertSame([$worst, $title, $photos], array_column($data['listings']['rows'], 'id'));
        $this->assertSame(['few_photos', 'price', 'title_short', 'title_caps', 'title_no_location'], $data['listings']['rows'][0]['reasons']);
        $this->assertSame(0, $data['listings']['rows'][0]['photo_count']);
        $this->assertSame(['id' => $this->id['mia'], 'name' => 'Mia Member'], $data['listings']['rows'][0]['agent']);

        $this->assertSame([$worst, $photos], array_keys($this->reasons(['reason' => 'few_photos'])));
        $this->assertSame([$worst, $title], array_keys($this->reasons(['group' => 'seo'])));
        $this->assertSame([$worst, $photos], array_keys($this->reasons(['group' => 'quality'])));
        $this->assertSame([$worst], array_keys($this->reasons(['agent' => 'mia'])));
        $this->assertSame([$worst], array_keys($this->reasons(['agent' => (string) $this->id['mia']])));
        $this->assertSame([$title], array_keys($this->reasons(['q' => 'in Cebu'])));
        // An unknown reason is no filter, never an error.
        $this->assertCount(3, $this->reasons(['reason' => 'nonsense']));

        $paged = app(ListingImprovementService::class)->list([], ['per_page' => 5, 'page' => 2]);
        $this->assertSame(3, $paged['listings']['total']);
        $this->assertSame([], $paged['listings']['rows']);
        // The totals are of everything in view, whatever the filter.
        $filtered = app(ListingImprovementService::class)->list([], ['reason' => 'title_caps']);
        $this->assertSame(3, $filtered['totals']['affected']);
        $this->assertSame(1, $filtered['listings']['total']);
    }

    // ── Who sees which listings ─────────────────────────────────────────────

    public function test_each_person_is_shown_the_listings_they_look_after(): void
    {
        $bad = ['photos' => 1];
        $lead = $this->listing($this->id['lead'], $bad);
        $mia = $this->listing($this->id['mia'], $bad);
        $dana = $this->listing($this->id['dana'], $bad);
        $admins = $this->listing($this->id['adminAgent'], $bad);
        $ids = fn (array $data) => collect($data['listings']['rows'])->pluck('id')->sort()->values()->all();

        // An admin: everything, and their own on request. They may edit any of them.
        $all = $this->index($this->id['adminUser']);
        $this->assertSame('all', $all['scope']['key']);
        $this->assertSame([$lead, $mia, $dana, $admins], $ids($all));
        $this->assertSame(['all', 'mine'], array_column($all['scope']['available'], 'key'));
        $this->assertSame([true, true, true, true], array_column($all['listings']['rows'], 'can_edit'));
        $this->assertSame([$admins], $ids($this->index($this->id['adminUser'], ['scope' => 'mine'])));

        // A secretary: the agents of their office region, to read.
        $region = $this->index($this->id['secretaryUser']);
        $this->assertSame('region', $region['scope']['key']);
        $this->assertSame('Agents under Cebu', $region['scope']['label']);
        $this->assertSame([$lead, $mia, $admins], $ids($region));
        $this->assertSame([false, false, false], array_column($region['listings']['rows'], 'can_edit'));
        $this->assertSame([$lead, $mia, $admins], $ids($this->index($this->id['secretaryUser'], ['scope' => 'all'])));

        // A team leader: their own first, their team on request. Only their own are theirs to edit.
        $mine = $this->index($this->id['leadUser']);
        $this->assertSame('mine', $mine['scope']['key']);
        $this->assertSame([$lead], $ids($mine));
        $this->assertSame(['team', 'mine'], array_column($mine['scope']['available'], 'key'));
        $team = $this->index($this->id['leadUser'], ['scope' => 'team']);
        $this->assertSame([$lead, $mia], $ids($team));
        $this->assertEquals([$lead => true, $mia => false], array_column($team['listings']['rows'], 'can_edit', 'id'));

        // An agent who leads nobody: their own, whatever they ask for.
        $this->assertSame([$dana], $ids($this->index($this->id['danaUser'], ['scope' => 'all'])));
        $this->assertSame([$mia], $ids($this->index($this->id['miaUser'], ['scope' => 'team'])));
        $this->assertSame(['mine'], array_column($this->index($this->id['miaUser'])['scope']['available'], 'key'));
    }

    public function test_a_secretary_given_more_regions_sees_the_agents_of_all_of_them(): void
    {
        (require database_path('migrations/2026_12_12_000001_create_secretary_regions_table.php'))->up();

        $bad = ['photos' => 1];
        $lead = $this->listing($this->id['lead'], $bad);
        $dana = $this->listing($this->id['dana'], $bad);
        $ids = fn (array $data) => collect($data['listings']['rows'])->pluck('id')->sort()->values()->all();

        // Cebu only, as Leuterio Realty has it: Dana (Davao) is not theirs.
        $this->assertSame([$lead], array_values(array_diff($ids($this->index($this->id['secretaryUser'])), [$this->listing($this->id['adminAgent'], $bad)])));

        // An admin adds Davao.
        DB::table('secretary_regions')->insert(['user_id' => $this->id['secretaryUser'], 'region' => 'davao', 'created_at' => now(), 'updated_at' => now()]);

        $both = $this->index($this->id['secretaryUser']);
        $this->assertSame('Agents under Cebu and Davao', $both['scope']['label']);
        $this->assertContains($lead, $ids($both));
        $this->assertContains($dana, $ids($both));
    }

    public function test_someone_with_no_listings_to_look_after_is_turned_away(): void
    {
        try {
            $this->index($this->id['clientUser']);
            $this->fail('A client was shown the list.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        [, $noRegion] = $this->makeAgent(['region' => null], [], self::SECRETARY);
        try {
            $this->index($noRegion);
            $this->fail('A secretary with no region was shown the list.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    // ── The suggestion ──────────────────────────────────────────────────────

    public function test_the_agent_is_given_a_title_and_a_description_written_from_the_listing(): void
    {
        $listing = $this->listing($this->id['mia'], ['name' => 'CONDO', 'desc' => 'Nice.', 'beds' => 2, 'price' => 4_500_000]);
        DB::table('nearby_facilities')->insert([
            'property_id' => DB::table('listings')->where('id', $listing)->value('property_id'),
            'mall' => json_encode([['name' => 'Ayala Center Cebu']]),
        ]);
        $asked = $this->fakeAi(
            ['mode' => 'analyze', 'score' => 21, 'feedback' => 'Say where it is.', 'suggestions' => [
                ['title' => ' For Sale: Studio Condo in Barangay 10, Cebu City ', 'score' => 88],
                ['title' => ''],
                ['title' => 'For Sale: Studio Condo Near Ayala Center Cebu', 'score' => 80],
            ]],
            ['description' => ' A studio condo for sale in Barangay 10, Cebu City. '],
        );

        $response = $this->suggest($this->id['miaUser'], $listing);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame('CONDO', $data['title']['current']);
        $this->assertSame(21, $data['title']['score']);
        $this->assertSame('Say where it is.', $data['title']['feedback']);
        $this->assertSame([
            ['title' => 'For Sale: Studio Condo in Barangay 10, Cebu City', 'score' => 88],
            ['title' => 'For Sale: Studio Condo Near Ayala Center Cebu', 'score' => 80],
        ], $data['title']['suggestions']);
        $this->assertSame(['current' => 'Nice.', 'draft' => 'A studio condo for sale in Barangay 10, Cebu City.'], $data['description']);

        // What the AI was told is what is saved on the listing, nothing else.
        [$title, $context] = $asked->title;
        $this->assertSame('CONDO', $title);
        $this->assertSame('For Sale', $context['category']);
        $this->assertSame('Condominium', $context['property_type']);
        $this->assertSame('Studio', $context['property_subtype']);
        $this->assertSame('Barangay 10', $context['barangay']);
        $this->assertSame('Cebu City', $context['city']);
        $this->assertSame('Cebu', $context['province']);
        $this->assertEquals(2, $context['bedrooms']);
        $this->assertEquals(50, $context['floor_area']);
        $this->assertEquals(4_500_000, $context['price']);
        $this->assertSame(['mall' => [['name' => 'Ayala Center Cebu']]], $context['nearby_facilities']);
        $this->assertArrayNotHasKey('lot_area', $context);          // 0 is not a fact
        $this->assertArrayNotHasKey('project_name', $context);
        $this->assertArrayNotHasKey('preferred_intent', $context);  // "CONDO" leads with no phrase of its own
        $this->assertSame('Nice.', $context['description']);
        // The description is written fresh: it is never shown the one being replaced.
        $this->assertSame('CONDO', $asked->description[0]);
        $this->assertArrayNotHasKey('description', $asked->description[1]);

        // Nothing was saved.
        $this->assertSame('CONDO', DB::table('listings')->where('id', $listing)->value('name'));
    }

    public function test_only_what_the_listing_is_listed_for_is_written_unless_asked(): void
    {
        $titleOnly = $this->listing($this->id['mia'], ['name' => 'CONDO']);
        $asked = $this->fakeAi(['suggestions' => [['title' => 'A better title', 'score' => 70]]], ['description' => 'A better description.']);

        $data = $this->suggest($this->id['miaUser'], $titleOnly)->getData(true);
        $this->assertNotNull($data['title']);
        $this->assertNull($data['description']);
        $this->assertNull($asked->description);

        // Asked for the description only, written for the title the person picked.
        $asked = $this->fakeAi(null, ['description' => 'A better description.']);
        $data = $this->suggest($this->id['miaUser'], $titleOnly, ['fields' => ['description'], 'title' => 'A better title'])->getData(true);
        $this->assertNull($data['title']);
        $this->assertSame('A better description.', $data['description']['draft']);
        $this->assertSame('A better title', $asked->description[0]);
        $this->assertNull($asked->title);

        // The title in the person's box, not yet saved, is the one reviewed; its leading phrase is theirs to keep.
        $asked = $this->fakeAi(['score' => 80, 'suggestions' => [['title' => 'Another title', 'score' => 90]]]);
        $data = $this->suggest($this->id['miaUser'], $titleOnly, ['fields' => ['title'], 'title' => 'Rush Sale: Studio Condo in Cebu City'])->getData(true);
        $this->assertSame('Rush Sale: Studio Condo in Cebu City', $asked->title[0]);
        $this->assertSame('Rush Sale', $asked->title[1]['preferred_intent']);
        $this->assertSame('Rush Sale: Studio Condo in Cebu City', $data['title']['current']);
        $this->assertSame('CONDO', DB::table('listings')->where('id', $titleOnly)->value('name'));
    }

    public function test_the_phrase_the_agent_led_the_title_with_is_kept(): void
    {
        // "Resale" is an allowed way to say For Sale: the writers are told it is the agent's choice, so they
        // lead with it and do not report it as a mistake.
        $listing = $this->listing($this->id['mia'], ['name' => 'Resale: Studio Condo Near Ayala, Cebu City RFO']);
        $asked = $this->fakeAi(['suggestions' => [['title' => 'A better title', 'score' => 70]]]);

        $this->suggest($this->id['miaUser'], $listing, ['fields' => ['title']]);

        $this->assertSame('Resale', $asked->title[1]['preferred_intent']);
        $this->assertSame(['RFO'], $asked->title[1]['preferred_keywords']);
    }

    public function test_a_suggestion_is_for_the_listings_agent_or_an_admin(): void
    {
        $listing = $this->listing($this->id['mia'], ['name' => 'CONDO']);
        $this->fakeAi(['suggestions' => [['title' => 'A better title', 'score' => 70]]], ['description' => 'A better description.']);

        $this->assertSame(200, $this->suggest($this->id['adminUser'], $listing)->getStatusCode());
        // Her team leader and the region's secretary can read the list, not rewrite her listing.
        $this->assertSame(403, $this->suggest($this->id['leadUser'], $listing)->getStatusCode());
        $this->assertSame(403, $this->suggest($this->id['secretaryUser'], $listing)->getStatusCode());
        $this->assertSame(403, $this->suggest($this->id['danaUser'], $listing)->getStatusCode());
        $this->assertSame(403, $this->suggest($this->id['clientUser'], $listing)->getStatusCode());
    }

    public function test_an_answer_with_nothing_in_it_is_an_error_not_an_empty_suggestion(): void
    {
        $listing = $this->listing($this->id['mia'], ['name' => 'CONDO', 'desc' => 'Nice.']);

        $this->fakeAi(null, ['description' => 'A better description.']);
        $this->assertSame(502, $this->suggest($this->id['miaUser'], $listing)->getStatusCode());

        $this->fakeAi(['suggestions' => [['title' => 'A better title', 'score' => 70]]], ['description' => '  ']);
        $this->assertSame(502, $this->suggest($this->id['miaUser'], $listing)->getStatusCode());

        $ai = Mockery::mock(ListingCommandService::class);
        $ai->shouldReceive('improveTitle')->andThrow(new \RuntimeException('down'));
        $this->app->instance(ListingCommandService::class, $ai);
        $this->assertSame(500, $this->suggest($this->id['miaUser'], $listing)->getStatusCode());
    }
}
