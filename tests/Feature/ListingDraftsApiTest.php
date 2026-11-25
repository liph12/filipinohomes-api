<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Listing;
use App\Models\ListingDraft;
use App\Models\User;
use App\Services\Listing\ListingService;
use App\Services\ListingDrafts\DraftClaimLost;
use App\Services\ListingDrafts\DraftComposer;
use App\Services\ListingDrafts\DraftSwitch;
use App\Services\ListingDrafts\DraftWriter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesListingDraftTables;
use Tests\TestCase;

/**
 * What the website does with a prepared listing (docs/mcp.md, "Prepared listings"): the endpoints behind the
 * list, the create form and the admin switch, and that creating a listing from one takes it exactly once.
 *
 * Runs on the Executive Report's fixture with FH's words for a listing on top. a1 and a3 are agents, "admin"
 * is an admin. The listing service is replaced by one that only notes what it was asked, so creating is the
 * controller's own logic and not the whole listing schema.
 */
class ListingDraftsApiTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesListingDraftTables;

    /** @var array<string, int> */
    private array $id = [];

    private object $service;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // 14:00 in Manila, held in UTC like the app's own clock: a model reads its dates back in the clock's zone, so a
        // clock pinned in another zone would make every stored time look hours off.
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());

        $this->createExecutiveReportTables();
        $this->createListingDraftTables();
        $this->id = $this->seedExecutiveScenario();
        DB::table('team_agents')->where('agent_id', $this->id['a1'])->update(['is_leader' => false]);
        $this->seedListingWords();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);

        Schema::create('made_listings', function ($table) {
            $table->id();
            $table->string('name');
        });

        // Creating a listing is the listing service's, and not what is tested here: it notes what it was given, and
        // writes a row of its own inside a transaction like the real one, which is how the tests see whether that
        // transaction (the listing, and the prepared listing marked as used) was kept or undone.
        $this->service = new class extends ListingService
        {
            /** @var list<array<string, mixed>> */
            public array $given = [];

            public ?\Throwable $fail = null;

            /**
             * Runs while the listing is being made, before its transaction is opened, for a test to have another
             * request act at that moment (a request has a connection of its own, so what it does is already kept).
             */
            public ?\Closure $during = null;

            public function __construct() {}

            public function createListing(array $data, Agent $agent, ?\Closure $within = null): Listing
            {
                $this->given[] = $data;

                if ($this->fail !== null) {
                    throw $this->fail;
                }

                if ($this->during !== null) {
                    ($this->during)();
                }

                return DB::transaction(function () use ($data, $within): Listing {
                    DB::table('made_listings')->insert(['name' => $data['name']]);

                    $listing = (new Listing)->forceFill(['id' => 777, 'name' => $data['name']]);

                    if ($within !== null) {
                        $within($listing);
                    }

                    return $listing;
                });
            }
        };
        $this->app->instance(ListingService::class, $this->service);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    /** A prepared listing, made the way Claude makes one. */
    private function prepare(int $userId, array $input = []): ListingDraft
    {
        $answer = DraftComposer::save(User::query()->findOrFail($userId), $input + [
            'category' => 'For Sale',
            'property_type' => 'House',
            'property_subtype' => 'Townhouse',
            'title' => 'For Sale: 3BR Townhouse in Lahug, Cebu City',
            'description' => 'Three bedrooms in Lahug.',
            'price' => 6500000,
            'bedroom_count' => 3,
            'barangay' => 'Lahug',
            'city' => 'Cebu City',
            'amenities' => ['Swimming Pool'],
            'ats_expiration_date' => '2027-03-01',
        ], null, null);

        return ListingDraft::query()->where('public_id', $answer['draft_id'])->firstOrFail();
    }

    /** What the create form posts, as far as the request's own rules need. */
    private function createPayload(array $over = []): array
    {
        return $over + [
            'property_type_id' => 2,
            'property_subtype_id' => 22,
            'name' => 'For Sale: 3BR Townhouse in Lahug, Cebu City',
            'address' => 'Lahug, Cebu City, Cebu, 6000, Philippines',
            'address_id' => 5001,
            'price' => 6500000,
            'category_id' => 1,
            'visibility' => 'public',
            'ats_expiration_date' => '2027-03-01',
            'agent_ats_remarks' => 'The ATS is with the owner.',
        ];
    }

    private function noPrepared(): bool
    {
        return ListingDraft::query()->count() === 0;
    }

    // ── The list, one, and dropping one ─────────────────────────────────────

    public function test_an_agent_lists_only_their_own_open_prepared_listings(): void
    {
        $one = $this->prepare($this->id['u1']);
        $two = $this->prepare($this->id['u1'], ['title' => 'For Sale: second townhouse in Lahug', 'price' => 5000000]);
        $dropped = $this->prepare($this->id['u1'], ['title' => 'For Sale: dropped townhouse in Lahug']);
        $dropped->update(['status' => ListingDraft::DISCARDED]);
        $ran = $this->prepare($this->id['u1'], ['title' => 'For Sale: old townhouse in Lahug']);
        $ran->update(['expires_at' => now()->subDay()]);
        $theirs = $this->prepare($this->id['u3'], ['title' => 'For Sale: a townhouse in Davao City', 'barangay' => null, 'city' => 'Davao City']);

        $this->as($this->id['u1']);
        $rows = collect($this->getJson('/api/listing-drafts')->assertOk()->json('data'))->keyBy('id');

        $this->assertEqualsCanonicalizing([$one->public_id, $two->public_id], $rows->keys()->all());
        $this->assertNotContains($theirs->public_id, $rows->keys()->all());

        $row = $rows[$two->public_id];
        $this->assertSame('For Sale: second townhouse in Lahug', $row['title']);
        $this->assertSame('For Sale', $row['category']);
        $this->assertSame('House · Townhouse', $row['type']);
        $this->assertEquals(5000000, $row['price']);
        $this->assertSame('Lahug, Cebu City, Cebu', $row['location']);
        $this->assertIsArray($row['needs']);
        $this->assertNotNull($row['expires_at']);
    }

    public function test_one_is_given_in_the_shape_of_a_listing_for_the_form_to_open(): void
    {
        $draft = $this->prepare($this->id['u1'], ['notes' => 'Price read from a handwritten flyer']);

        $this->as($this->id['u1']);
        $response = $this->getJson('/api/listing-drafts/'.$draft->public_id)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $data = $response->json('data');

        // The same places the create form reads on a listing it opens to edit.
        $this->assertSame(1, $data['category_id']);
        $this->assertSame('For Sale: 3BR Townhouse in Lahug, Cebu City', $data['name']);
        $this->assertEquals(6500000, $data['price']);
        $this->assertSame('public', $data['visibility']);
        $this->assertNull($data['featured_photo']);
        $this->assertSame(22, $data['property']['property_attribute']['property_subtype_id']);
        $this->assertSame(2, $data['property']['property_attribute']['subtype']['type']['id']);
        $this->assertSame(3, $data['property']['property_attribute']['bedroom_count']);
        $this->assertSame(['Swimming Pool'], $data['property']['amenities']);
        $this->assertSame('2027-03-01', $data['property']['ats_expiration_date']);
        $this->assertSame('Lahug, Cebu City, Cebu, 6000, Philippines', $data['property']['address']);
        $this->assertSame(5001, $data['property']['address_id']['id']);
        $this->assertSame('Lahug', $data['property']['address_id']['name']);
        $this->assertSame(['id' => 10, 'name' => 'Cebu City', 'postalcode' => '6000'], $data['property']['address_id']['city']);
        $this->assertSame(['id' => 1, 'name' => 'Cebu', 'code' => 'CEB'], $data['property']['address_id']['province']);
        $this->assertSame([], $data['property']['photos']);
        $this->assertNull($data['property']['geo_coordinates'], 'the pin is the agent\'s to set');
        $this->assertNull($data['assume_detail']);

        $meta = $response->json('draft');
        $this->assertSame($draft->public_id, $meta['id']);
        $this->assertSame('open', $meta['status']);
        $this->assertSame('Price read from a handwritten flyer', $meta['notes']);
        $this->assertSame('Lahug', $meta['location']['barangay']['name']);
        $this->assertArrayHasKey('ask_the_agent', $meta['missing']);
        $this->assertNotEmpty($meta['expires_at']);
    }

    public function test_what_is_not_known_is_empty_and_never_a_zero_the_agent_did_not_give(): void
    {
        $draft = $this->prepare($this->id['u1'], [
            'category' => null, 'property_type' => null, 'property_subtype' => null, 'description' => null, 'price' => null,
            'bedroom_count' => null, 'barangay' => null, 'city' => null, 'amenities' => null, 'ats_expiration_date' => null,
        ]);

        $this->as($this->id['u1']);
        $data = $this->getJson('/api/listing-drafts/'.$draft->public_id)->assertOk()->json('data');

        foreach (['bedroom_count', 'bathroom_count', 'garage_count', 'lot_area', 'floor_area'] as $number) {
            $this->assertNull($data['property']['property_attribute'][$number], $number);
        }

        $this->assertNull($data['price']);
        $this->assertNull($data['category_id']);
        $this->assertNull($data['property']['property_attribute']['subtype']);
        $this->assertNull($data['property']['address_id']);
        $this->assertSame('', $data['property']['address']);
        $this->assertNull($data['property']['ats_expiration_date']);
        $this->assertNull($data['property']['furnishing_id']);
        $this->assertSame([], $data['property']['amenities']);
    }

    public function test_a_type_without_a_subtype_and_a_pasalo_with_its_terms_are_given_as_the_form_reads_them(): void
    {
        $house = $this->prepare($this->id['u1'], ['property_subtype' => null]);
        $this->as($this->id['u1']);
        $data = $this->getJson('/api/listing-drafts/'.$house->public_id)->assertOk()->json('data');
        $this->assertNull($data['property']['property_attribute']['property_subtype_id']);
        $this->assertSame(2, $data['property']['property_attribute']['subtype']['type']['id'], 'the type stands without a subtype');

        $pasalo = $this->prepare($this->id['u1'], ['category' => 'Assume Balance', 'property_type' => 'Condominium', 'property_subtype' => 'Studio', 'assume' => ['stage' => 'loan', 'loan_balance' => 2400000, 'turnover_date' => '2027-01-01']]);
        $data = $this->getJson('/api/listing-drafts/'.$pasalo->public_id)->assertOk()->json('data');
        $this->assertSame(4, $data['category_id']);
        $this->assertSame('loan', $data['assume_detail']['stage']);
        $this->assertEquals(2400000, $data['assume_detail']['loan_balance']);
    }

    public function test_someone_elses_and_a_missing_one_are_both_404_and_never_401(): void
    {
        $draft = $this->prepare($this->id['u1']);

        $this->as($this->id['u3']);
        $theirs = $this->getJson('/api/listing-drafts/'.$draft->public_id)->assertNotFound();
        $none = $this->getJson('/api/listing-drafts/'.str_repeat('a', 32))->assertNotFound();
        $this->assertSame($none->json(), $theirs->json());

        $this->deleteJson('/api/listing-drafts/'.$draft->public_id)->assertNotFound();
        $this->assertSame('open', $draft->fresh()->status);

        // An admin is nobody's reader either.
        $this->as($this->id['admin']);
        $this->getJson('/api/listing-drafts/'.$draft->public_id)->assertNotFound();
        $this->assertSame([], $this->getJson('/api/listing-drafts')->assertOk()->json('data'));
    }

    public function test_one_that_is_over_is_gone_and_says_how(): void
    {
        $published = $this->prepare($this->id['u1']);
        $published->update(['status' => ListingDraft::PUBLISHED, 'listing_id' => 4321]);
        $dropped = $this->prepare($this->id['u1'], ['title' => 'For Sale: dropped townhouse in Lahug']);
        $dropped->update(['status' => ListingDraft::DISCARDED]);
        $ran = $this->prepare($this->id['u1'], ['title' => 'For Sale: stale townhouse in Lahug']);
        $ran->update(['expires_at' => now()->subHour()]);
        $marked = $this->prepare($this->id['u1'], ['title' => 'For Sale: marked townhouse in Lahug']);
        $marked->update(['status' => ListingDraft::EXPIRED]);
        $busy = $this->prepare($this->id['u1'], ['title' => 'For Sale: busy townhouse in Lahug']);
        $busy->update(['status' => ListingDraft::PUBLISHING, 'claimed_at' => now()]);

        $this->as($this->id['u1']);

        $answer = $this->getJson('/api/listing-drafts/'.$published->public_id)->assertStatus(410);
        $this->assertSame('published', $answer->json('status'));
        $this->assertSame(4321, $answer->json('listing_id'));

        $this->assertSame('discarded', $this->getJson('/api/listing-drafts/'.$dropped->public_id)->assertStatus(410)->json('status'));
        $this->assertSame('expired', $this->getJson('/api/listing-drafts/'.$ran->public_id)->assertStatus(410)->json('status'));
        $this->assertSame('expired', $this->getJson('/api/listing-drafts/'.$marked->public_id)->assertStatus(410)->json('status'));
        $this->assertSame('publishing', $this->getJson('/api/listing-drafts/'.$busy->public_id)->assertStatus(410)->json('status'));
    }

    public function test_an_agent_drops_one_of_their_own_once(): void
    {
        $draft = $this->prepare($this->id['u1']);

        $this->as($this->id['u1']);
        $this->deleteJson('/api/listing-drafts/'.$draft->public_id)->assertOk()->assertJsonPath('data.status', 'discarded');

        $draft->refresh();
        $this->assertSame(ListingDraft::DISCARDED, $draft->status);
        $this->assertNotNull($draft->discarded_at);

        $this->deleteJson('/api/listing-drafts/'.$draft->public_id)->assertStatus(410)->assertJsonPath('status', 'discarded');
        $this->assertSame([], $this->getJson('/api/listing-drafts')->json('data'));
    }

    public function test_an_id_that_is_not_32_letters_is_not_a_route(): void
    {
        $this->as($this->id['u1']);

        foreach (['abc', str_repeat('1', 32), str_repeat('a', 31), str_repeat('a', 33)] as $id) {
            $this->getJson('/api/listing-drafts/'.$id)->assertNotFound();
        }
    }

    // ── The menu and the admin's switch ─────────────────────────────────────

    public function test_the_status_says_whether_claude_may_prepare_for_this_person_and_how_many_are_waiting(): void
    {
        $this->prepare($this->id['u1']);
        $this->prepare($this->id['u1'], ['title' => 'For Sale: second townhouse in Lahug']);

        $this->as($this->id['u1']);
        $off = $this->getJson('/api/mcp/connect/status')->assertOk()->json('drafts');
        $this->assertSame(['available' => false, 'open' => 2], $off, 'two are waiting even though it is off: they are still theirs to finish');

        DraftSwitch::set(DraftSwitch::ON);
        $this->assertSame(['available' => true, 'open' => 2], $this->getJson('/api/mcp/connect/status')->json('drafts'));

        DraftSwitch::set(DraftSwitch::ADMINS);
        $this->assertSame(['available' => false, 'open' => 2], $this->getJson('/api/mcp/connect/status')->json('drafts'));

        // An admin with no agent row has nowhere to keep one.
        $this->as($this->id['admin']);
        $this->assertSame(['available' => false, 'open' => 0], $this->getJson('/api/mcp/connect/status')->json('drafts'));
    }

    public function test_the_status_still_answers_before_the_migration_has_run(): void
    {
        Schema::drop('listing_drafts');

        $this->as($this->id['u1']);
        $this->getJson('/api/mcp/connect/status')->assertOk()->assertJsonPath('drafts', ['available' => false, 'open' => 0]);
    }

    public function test_only_an_admin_can_see_and_set_the_drafts_switch_and_it_says_how_it_is_used(): void
    {
        $this->prepare($this->id['u1']);
        $published = $this->prepare($this->id['u1'], ['title' => 'For Sale: finished townhouse in Lahug']);
        $published->update(['status' => ListingDraft::PUBLISHED, 'listing_id' => 9, 'published_at' => now()->subDays(2)]);

        $this->as($this->id['u1']);
        $this->getJson('/api/admin/mcp-drafts')->assertForbidden();
        $this->putJson('/api/admin/mcp-drafts', ['mode' => 'on'])->assertForbidden();
        $this->assertSame('off', DraftSwitch::mode());

        $this->as($this->id['admin']);
        $this->getJson('/api/admin/mcp-drafts')->assertOk()->assertJsonPath('mode', 'off')
            ->assertJsonPath('counts.open', 1)->assertJsonPath('counts.made_7d', 2)->assertJsonPath('counts.published_30d', 1);

        $this->putJson('/api/admin/mcp-drafts', ['mode' => 'admins'])->assertOk()->assertJsonPath('mode', 'admins');
        $this->assertSame('admins', DraftSwitch::mode());
        $this->putJson('/api/admin/mcp-drafts', ['mode' => 'everyone'])->assertStatus(422);
        $this->putJson('/api/admin/mcp-drafts', [])->assertStatus(422);
        $this->assertSame('admins', DraftSwitch::mode());
    }

    public function test_the_switch_is_not_there_to_set_before_the_migration_has_run(): void
    {
        Schema::drop('listing_drafts');

        $this->as($this->id['admin']);
        $this->getJson('/api/admin/mcp-drafts')->assertNotFound();
        $this->putJson('/api/admin/mcp-drafts', ['mode' => 'on'])->assertNotFound();
        $this->assertSame('off', DraftSwitch::mode(), 'there would be nowhere to keep one');
    }

    // ── Creating a listing from one ─────────────────────────────────────────

    public function test_creating_a_listing_from_a_prepared_one_takes_it_exactly_once(): void
    {
        $draft = $this->prepare($this->id['u1']);

        $this->as($this->id['u1']);
        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertCreated();

        $draft->refresh();
        $this->assertSame(ListingDraft::PUBLISHED, $draft->status);
        $this->assertSame(777, (int) $draft->listing_id);
        $this->assertNotNull($draft->published_at);
        $this->assertNull($draft->claimed_at);
        $this->assertCount(1, $this->service->given);

        // The same thing again (a second press, a retry after the answer was lost) is told, and makes nothing.
        $again = $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertStatus(409);
        $this->assertSame('draft_published', $again->json('code'));
        $this->assertSame(777, $again->json('listing_id'));
        $this->assertCount(1, $this->service->given, 'no second listing');
    }

    public function test_the_id_of_a_prepared_listing_is_not_part_of_what_is_created(): void
    {
        $draft = $this->prepare($this->id['u1']);

        $this->as($this->id['u1']);
        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertCreated();

        $this->assertArrayNotHasKey('draft_id', $this->service->given[0]);
        $this->assertSame('For Sale: 3BR Townhouse in Lahug, Cebu City', $this->service->given[0]['name']);
    }

    public function test_a_create_that_fails_leaves_the_prepared_listing_the_agents_to_try_again(): void
    {
        $draft = $this->prepare($this->id['u1']);
        $this->as($this->id['u1']);

        $this->service->fail = new InvalidArgumentException('Property subtype does not belong to the selected property type');
        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertStatus(422);
        $this->assertSame(ListingDraft::OPEN, $draft->fresh()->status);
        $this->assertNull($draft->fresh()->claimed_at);

        $this->service->fail = new \RuntimeException('database is on fire');
        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertStatus(500);
        $this->assertSame(ListingDraft::OPEN, $draft->fresh()->status);

        $this->service->fail = null;
        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertCreated();
        $this->assertSame(ListingDraft::PUBLISHED, $draft->fresh()->status);
    }

    public function test_a_request_that_fails_its_own_rules_does_not_touch_the_prepared_listing(): void
    {
        $draft = $this->prepare($this->id['u1']);

        $this->as($this->id['u1']);
        $this->postJson('/api/full-listing', ['draft_id' => $draft->public_id, 'name' => 'Only a name'])->assertStatus(422);

        $this->assertSame(ListingDraft::OPEN, $draft->fresh()->status);
        $this->assertSame([], $this->service->given);
    }

    public function test_one_that_another_request_is_making_a_listing_from_is_told_so_and_a_forgotten_claim_is_taken_over(): void
    {
        $draft = $this->prepare($this->id['u1']);
        $draft->update(['status' => ListingDraft::PUBLISHING, 'claimed_at' => now()]);

        $this->as($this->id['u1']);
        $busy = $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertStatus(409);
        $this->assertSame('draft_busy', $busy->json('code'));
        $this->assertSame([], $this->service->given);

        // A request that died after taking it does not hold it for ever.
        $draft->update(['claimed_at' => now()->subMinutes(5)]);
        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertCreated();
        $this->assertSame(ListingDraft::PUBLISHED, $draft->fresh()->status);
    }

    // ── Taking it exactly once, when requests are slow or die ───────────────

    public function test_a_listing_and_the_prepared_one_it_came_from_are_kept_together(): void
    {
        $draft = $this->prepare($this->id['u1']);

        $this->as($this->id['u1']);
        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertCreated();

        $this->assertSame(1, DB::table('made_listings')->count());
        $this->assertSame(ListingDraft::PUBLISHED, $draft->fresh()->status);

        // Noting it on the prepared listing is part of making the listing: if that cannot be done, there is no listing.
        $other = $this->prepare($this->id['u1'], ['title' => 'For Sale: another townhouse in Lahug']);
        $this->service->during = fn () => ListingDraft::query()->whereKey($other->id)->update(['claim_token' => str_repeat('z', 32)]);

        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $other->public_id]))->assertStatus(409);

        $this->assertSame(1, DB::table('made_listings')->count(), 'the second listing was undone with its transaction');
    }

    public function test_a_request_that_lost_its_claim_makes_no_listing_and_cannot_undo_the_one_that_took_over(): void
    {
        $draft = $this->prepare($this->id['u1']);
        $user = User::query()->findOrFail($this->id['u1']);
        $second = null;

        // The first request is so slow that its claim lapses, and a second request takes the prepared listing over.
        $this->service->during = function () use ($draft, $user, &$second): void {
            ListingDraft::query()->whereKey($draft->id)->update(['claimed_at' => now()->subMinutes(5)]);
            $second = DraftWriter::claim($user, $draft->public_id);
        };

        $this->as($this->id['u1']);
        $lost = $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertStatus(409);

        $this->assertSame('draft_busy', $lost->json('code'));
        $this->assertSame('claimed', $second['state']);
        $this->assertSame(0, DB::table('made_listings')->count(), 'the first request\'s listing was undone with its transaction');

        // Its release did not reopen the prepared listing the second request holds.
        $held = $draft->fresh();
        $this->assertSame(ListingDraft::PUBLISHING, $held->status);
        $this->assertSame($second['token'], $held->claim_token);

        // The second request finishes: its listing is the one.
        DB::transaction(function () use ($draft, $second): void {
            DB::table('made_listings')->insert(['name' => 'second']);
            DraftWriter::published($draft, $second['token'], 888);
        });

        $this->assertSame(1, DB::table('made_listings')->count());
        $this->assertSame(ListingDraft::PUBLISHED, $draft->fresh()->status);
        $this->assertSame(888, (int) $draft->fresh()->listing_id);
    }

    public function test_only_the_request_that_holds_the_claim_can_release_or_finish_it(): void
    {
        $draft = $this->prepare($this->id['u1']);
        $claim = DraftWriter::claim(User::query()->findOrFail($this->id['u1']), $draft->public_id);

        DraftWriter::release($draft, str_repeat('x', 32));
        $this->assertSame(ListingDraft::PUBLISHING, $draft->fresh()->status, 'not its token, not its claim to give up');

        try {
            DraftWriter::published($draft, str_repeat('x', 32), 5);
            $this->fail('A request that does not hold the claim must not finish it.');
        } catch (DraftClaimLost) {
            $this->assertSame(ListingDraft::PUBLISHING, $draft->fresh()->status);
        }

        DraftWriter::release($draft, $claim['token']);
        $this->assertSame(ListingDraft::OPEN, $draft->fresh()->status);
        $this->assertNull($draft->fresh()->claim_token);
    }

    public function test_a_claim_that_lapsed_makes_the_prepared_listing_the_agents_again_everywhere(): void
    {
        $fresh = $this->prepare($this->id['u1'], ['title' => 'For Sale: being made townhouse in Lahug']);
        $fresh->update(['status' => ListingDraft::PUBLISHING, 'claimed_at' => now()->subSeconds(30), 'claim_token' => str_repeat('a', 32)]);
        $lapsed = $this->prepare($this->id['u1']);
        $lapsed->update(['status' => ListingDraft::PUBLISHING, 'claimed_at' => now()->subMinutes(5), 'claim_token' => str_repeat('b', 32)]);

        $this->as($this->id['u1']);

        $this->assertSame([$lapsed->public_id], collect($this->getJson('/api/listing-drafts')->json('data'))->pluck('id')->all());
        $this->assertSame(1, $this->getJson('/api/mcp/connect/status')->json('drafts.open'));
        $this->getJson('/api/listing-drafts/'.$lapsed->public_id)->assertOk()->assertJsonPath('draft.status', 'open');
        $this->getJson('/api/listing-drafts/'.$fresh->public_id)->assertStatus(410)->assertJsonPath('status', 'publishing');

        // The agent can drop it, which ends the old claim; one that is being made right now cannot be dropped.
        $this->deleteJson('/api/listing-drafts/'.$lapsed->public_id)->assertOk();
        $this->assertNull($lapsed->fresh()->claim_token);
        $this->deleteJson('/api/listing-drafts/'.$fresh->public_id)->assertStatus(410);
        $this->assertSame(ListingDraft::PUBLISHING, $fresh->fresh()->status);
    }

    public function test_saving_a_prepared_listing_whose_claim_lapsed_ends_that_claim(): void
    {
        $draft = $this->prepare($this->id['u1']);
        $draft->update(['status' => ListingDraft::PUBLISHING, 'claimed_at' => now()->subMinutes(5), 'claim_token' => str_repeat('a', 32)]);

        $this->prepare($this->id['u1'], ['draft_id' => $draft->public_id, 'price' => 7000000]);

        $draft->refresh();
        $this->assertSame(ListingDraft::OPEN, $draft->status);
        $this->assertNull($draft->claim_token);
        $this->assertSame(2, $draft->revisions);

        // The request that was too slow to be waited for comes back: it cannot make a listing from the old version.
        $this->expectException(DraftClaimLost::class);
        DraftWriter::published($draft, str_repeat('a', 32), 5);
    }

    public function test_a_prepared_listing_past_its_end_is_not_taken_before_it_is_marked_expired(): void
    {
        $draft = $this->prepare($this->id['u1']);
        $draft->update(['expires_at' => now()->subHour()]);

        $this->as($this->id['u1']);
        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $draft->public_id]))->assertCreated();

        $this->assertSame(ListingDraft::OPEN, $draft->fresh()->status, 'neither taken nor used up');
        $this->assertCount(1, $this->service->given);
    }

    public function test_a_draft_id_that_is_not_text_is_ignored_and_the_listing_is_made(): void
    {
        $this->as($this->id['u1']);

        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => ['a', 'b']]))->assertCreated();
        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => ['x' => 'y']]))->assertCreated();

        $this->assertCount(2, $this->service->given);
    }

    public function test_a_prepared_listing_that_is_over_keeps_none_of_the_text_from_the_flyer(): void
    {
        $made = $this->prepare($this->id['u1'], ['notes' => 'Price read from a handwritten flyer']);
        $dropped = $this->prepare($this->id['u1'], ['title' => 'For Sale: dropped townhouse in Lahug', 'notes' => 'The flyer was torn']);
        $ran = $this->prepare($this->id['u1'], ['title' => 'For Sale: old townhouse in Lahug', 'notes' => 'The flyer was faded']);

        $this->assertNotSame([], $made->payload);

        $this->as($this->id['u1']);
        $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $made->public_id]))->assertCreated();
        $this->deleteJson('/api/listing-drafts/'.$dropped->public_id)->assertOk();
        $ran->update(['expires_at' => now()->subHour()]);
        DraftWriter::prune();

        foreach ([$made, $dropped, $ran] as $draft) {
            $draft->refresh();
            $this->assertSame([], $draft->payload, $draft->status);
            $this->assertNull($draft->notes, $draft->status);
            $this->assertNull($draft->missing, $draft->status);
        }

        $this->assertSame(
            [ListingDraft::PUBLISHED, ListingDraft::DISCARDED, ListingDraft::EXPIRED],
            [$made->status, $dropped->status, $ran->status],
        );
    }

    public function test_a_draft_id_that_is_unknown_gone_or_someone_elses_does_not_stop_the_listing_and_touches_nothing(): void
    {
        $theirs = $this->prepare($this->id['u3'], ['title' => 'For Sale: a townhouse in Davao City', 'barangay' => null, 'city' => 'Davao City']);
        $dropped = $this->prepare($this->id['u1']);
        $dropped->update(['status' => ListingDraft::DISCARDED]);
        $ran = $this->prepare($this->id['u1'], ['title' => 'For Sale: stale townhouse in Lahug']);
        $ran->update(['status' => ListingDraft::EXPIRED]);

        $this->as($this->id['u1']);

        foreach ([str_repeat('z', 32), 'not an id', $theirs->public_id, $dropped->public_id, $ran->public_id, ''] as $given) {
            $this->postJson('/api/full-listing', $this->createPayload(['draft_id' => $given]))->assertCreated();
        }

        $this->assertCount(6, $this->service->given);
        $this->assertSame(ListingDraft::OPEN, $theirs->fresh()->status, 'someone else\'s is not theirs to take');
        $this->assertSame(ListingDraft::DISCARDED, $dropped->fresh()->status);
        $this->assertSame(ListingDraft::EXPIRED, $ran->fresh()->status);
    }

    public function test_a_listing_made_without_a_prepared_one_is_made_as_ever(): void
    {
        $this->as($this->id['u1']);

        $this->postJson('/api/full-listing', $this->createPayload())->assertCreated()->assertJsonPath('data.id', 777);

        $this->assertTrue($this->noPrepared());
    }
}
