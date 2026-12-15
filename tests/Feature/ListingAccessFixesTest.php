<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Listing;
use App\Models\User;
use App\Services\Listing\ListingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * Who may read and write what, on the listing side of the API: the site's own rates, a property's attributes,
 * a listing's form data, and the fields of a listing that are not an agent's to set.
 *
 * The shared fixture (seedExecutiveScenario()): a1 leads team Alpha with a2 in it; a3 is on Bravo alone. L1 is
 * a1's, L3 is a2's, L4 is a3's.
 */
class ListingAccessFixesTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila'));

        $this->createExecutiveReportTables();
        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);

        // What opening a listing's form data reads, beyond the report's tables.
        Schema::create('furnishings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('nearby_facilities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
        });
        Schema::create('assume_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('listing_id');
        });
        Schema::table('property_attributes', function (Blueprint $table) {
            $table->softDeletes();
        });
        // Changing a listing's address records the old one (so it can be redirected).
        (require database_path('migrations/2026_07_07_000002_create_listing_slug_histories_table.php'))->up();
        Schema::create('page_builder', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id');
            $table->string('slug')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::table('listings', function (Blueprint $table) {
            // What the model stamps and counts on an update.
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->unsignedInteger('clicks')->default(0);
            $table->boolean('is_featured')->default(false);
            // What an owner changing the price is put back in review with (Listing's updating hook).
            $table->json('agent_edited_fields')->nullable();
            $table->json('audit_edited_fields')->nullable();
            $table->timestamp('re_submitted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    // ── The site's own rates ────────────────────────────────────────────────

    public function test_only_an_admin_reads_or_changes_the_assume_rates_and_the_public_ones_stay_public(): void
    {
        $rates = ['bank_rate_pct' => 9.5, 'bank_term_years' => 20, 'pagibig_rate_pct' => 6.25, 'pagibig_term_years' => 30, 'pagibig_max_loan' => 6000000, 'dti_ratio' => 0.35];

        $this->as($this->id['u1']);
        $this->getJson('/api/admin/assume-settings')->assertForbidden();
        $this->putJson('/api/admin/assume-settings', $rates)->assertForbidden();
        $this->assertSame(0, DB::table('settings')->count(), 'nothing was set');

        $this->as($this->id['admin']);
        $this->getJson('/api/admin/assume-settings')->assertOk();
        $this->putJson('/api/admin/assume-settings', $rates)->assertOk();
        $this->assertSame(1, DB::table('settings')->count());

        // What the listing form's live preview reads is for everyone.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/assume-config')->assertOk();
    }

    public function test_the_pagibig_promotion_ends_by_itself_and_every_loan_figure_follows_the_settings(): void
    {
        $this->as($this->id['admin']);
        $this->putJson('/api/admin/assume-settings', [
            'bank_rate_pct' => 8, 'bank_term_years' => 25, 'pagibig_rate_pct' => 5.5, 'pagibig_term_years' => 30,
            'pagibig_promo_ends_on' => '2026-12-31', 'pagibig_regular_rate_pct' => 6.5, 'pagibig_max_loan' => 6000000, 'dti_ratio' => 0.35,
        ])->assertOk()->assertJson(['pagibig_rate_pct' => 5.5, 'pagibig_promo_ends_on' => '2026-12-31', 'pagibig_regular_rate_pct' => 6.5]);
        $this->app['auth']->forgetGuards();

        // The last day of the promotion (Manila) still has the promotional rate…
        Carbon::setTestNow(Carbon::parse('2026-12-31 23:30', 'Asia/Manila'));
        $this->getJson('/api/assume-config')->assertOk()->assertJson(['pagibig_rate_pct' => 5.5, 'pagibig_promo_active' => true]);
        $this->assertSame(
            [['label' => 'Pag-IBIG 5.5%', 'rate' => 5.5], ['label' => 'Bank 8%', 'rate' => 8.0], ['label' => 'Bank 9%', 'rate' => 9.0]],
            app(\App\Services\Listing\AssumeFinanceSettings::class)->comparison(),
        );

        // …and the next day everyone gets the regular one, with nobody touching the settings.
        Carbon::setTestNow(Carbon::parse('2027-01-01 00:05', 'Asia/Manila'));
        $this->getJson('/api/assume-config')->assertOk()->assertJson(['pagibig_rate_pct' => 6.5, 'pagibig_promo_rate_pct' => 5.5, 'pagibig_promo_active' => false]);
        $asa = app(\App\Services\OpenAI\CostCommandService::class)->insight(4_500_000, ['listing_id' => 0, 'price' => 4_500_000, 'down_pct' => 0, 'term_years' => 0, 'rate_pct' => 0, 'cash' => false], null, null);
        $this->assertSame([8.0, 25], [$asa['rate_pct'], $asa['term_years']], 'not asked: the bank rate and term from the settings');
        $this->assertSame('Pag-IBIG 6.5%', $asa['rates'][0]['label']);

        // The admin form still shows the promotional rate as entered, so saving it again does not lose it.
        $this->as($this->id['admin']);
        $this->getJson('/api/admin/assume-settings')->assertOk()->assertJson(['pagibig_rate_pct' => 5.5, 'pagibig_promo_active' => false]);

        // A promotion with no end date never ends; a date that does not exist is refused.
        $this->putJson('/api/admin/assume-settings', ['bank_rate_pct' => 8, 'bank_term_years' => 25, 'pagibig_rate_pct' => 5.5, 'pagibig_term_years' => 30, 'pagibig_promo_ends_on' => null, 'pagibig_max_loan' => 6000000, 'dti_ratio' => 0.35])->assertOk();
        $this->getJson('/api/assume-config')->assertJson(['pagibig_rate_pct' => 5.5, 'pagibig_promo_active' => true]);
        $this->putJson('/api/admin/assume-settings', ['bank_rate_pct' => 8, 'bank_term_years' => 25, 'pagibig_rate_pct' => 5.5, 'pagibig_term_years' => 30, 'pagibig_promo_ends_on' => '2027-02-30', 'pagibig_max_loan' => 6000000, 'dti_ratio' => 0.35])->assertUnprocessable();
        Carbon::setTestNow();
    }

    // ── A property's attributes ─────────────────────────────────────────────

    public function test_only_an_admin_writes_a_property_attribute_and_nobody_else_can_overwrite_one(): void
    {
        $listing = $this->id['L1'];
        $attributeId = (int) DB::table('properties')->where('id', DB::table('listings')->where('id', $listing)->value('property_id'))->value('property_attribute_id');
        $before = (array) DB::table('property_attributes')->where('id', $attributeId)->first();
        $rows = DB::table('property_attributes')->count();

        $change = ['id' => $attributeId, 'bedroom_count' => 9, 'bathroom_count' => 9, 'garage_count' => 9, 'lot_area' => 1, 'floor_area' => 1, 'property_subtype_id' => 11];

        // A signed-in agent, the owner included, cannot.
        foreach (['u1', 'u3'] as $who) {
            $this->as($this->id[$who]);
            $this->postJson('/api/property_attributes', $change)->assertForbidden();
        }

        $this->assertSame($before, (array) DB::table('property_attributes')->where('id', $attributeId)->first());
        $this->assertSame($rows, DB::table('property_attributes')->count());

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/property_attributes', $change)->assertUnauthorized();

        // The other verbs of that route never did anything, and no longer pretend to.
        $this->as($this->id['admin']);
        $this->putJson('/api/property_attributes/'.$attributeId, $change)->assertStatus(405);
        $this->deleteJson('/api/property_attributes/'.$attributeId)->assertStatus(405);
    }

    public function test_reading_every_property_with_its_ats_file_and_remarks_is_an_admins(): void
    {
        $property = (int) DB::table('listings')->where('id', $this->id['L1'])->value('property_id');

        foreach (['u1', 'u3'] as $who) {
            $this->as($this->id[$who]);
            $this->getJson('/api/properties')->assertForbidden();
            $this->getJson('/api/properties/'.$property)->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/properties')->assertUnauthorized();

        // An admin is let through (what the answer holds is not what is tested here).
        $this->as($this->id['admin']);
        $this->assertNotContains($this->getJson('/api/properties')->getStatusCode(), [401, 403]);
    }

    // ── A listing's form data ───────────────────────────────────────────────

    public function test_a_listings_form_data_is_for_its_owner_an_admin_and_the_leader_of_its_owner(): void
    {
        $mine = $this->id['L1'];   // a1's
        $a2s = $this->id['L3'];    // a2's, on a1's team
        $a3s = $this->id['L4'];    // a3's, on another team

        // The owner.
        $this->as($this->id['u1']);
        $this->getJson('/api/full-listing/'.$mine)->assertOk()->assertJsonPath('data.id', $mine);

        // The leader of the team the owner is on, but not someone on another team.
        $this->getJson('/api/full-listing/'.$a2s)->assertOk();
        $this->getJson('/api/full-listing/'.$a3s)->assertForbidden();

        // A plain agent: their own, and nobody else's.
        $this->as($this->id['u3']);
        $this->getJson('/api/full-listing/'.$a3s)->assertOk();
        $this->getJson('/api/full-listing/'.$mine)->assertForbidden();
        $this->getJson('/api/full-listing/'.$a2s)->assertForbidden();

        // An admin sees any.
        $this->as($this->id['admin']);
        $this->getJson('/api/full-listing/'.$mine)->assertOk();
        $this->getJson('/api/full-listing/'.$a3s)->assertOk();
    }

    // ── What is not an agent's to set ───────────────────────────────────────

    public function test_quick_edit_leaves_the_address_code_clicks_featured_flag_and_property_to_admins(): void
    {
        $listing = $this->id['L1'];
        $before = (array) DB::table('listings')->where('id', $listing)->first();

        $this->as($this->id['u1']);

        foreach ([['slug' => 'my-own-address'], ['code' => 'FH-MINE'], ['clicks' => 99999], ['is_featured' => true], ['property_id' => 2], ['price' => 1, 'slug' => 'x']] as $privileged) {
            $this->putJson('/api/listings/'.$listing, $privileged)->assertForbidden();
        }

        $this->assertSame($before, (array) DB::table('listings')->where('id', $listing)->first(), 'nothing was changed');

        // What an owner could always change through it still works, and so does it for an admin.
        $this->putJson('/api/listings/'.$listing, ['price' => 4900000])->assertSuccessful();
        $this->assertEquals(4900000, DB::table('listings')->where('id', $listing)->value('price'));

        $this->as($this->id['admin']);
        $this->putJson('/api/listings/'.$listing, ['slug' => 'a-better-address'])->assertSuccessful();
        $this->assertSame('a-better-address', DB::table('listings')->where('id', $listing)->value('slug'));
    }

    public function test_featuring_a_listing_through_the_listing_form_is_an_admins_call(): void
    {
        $service = new class extends ListingService
        {
            /** @var list<array<string, mixed>> */
            public array $given = [];

            public function __construct() {}

            public function createListing(array $data, Agent $agent, ?\Closure $within = null): Listing
            {
                $this->given[] = $data;

                return (new Listing)->forceFill(['id' => 777, 'name' => $data['name']]);
            }
        };
        $this->app->instance(ListingService::class, $service);

        DB::table('categories')->where('id', 1)->exists() || DB::table('categories')->insert(['id' => 1, 'name' => 'For Sale']);
        DB::table('furnishings')->insert(['id' => 1, 'name' => 'Unfurnished']);
        DB::table('projects')->insert(['id' => 900, 'name' => 'Nowhere', 'slug' => 'nowhere']);
        Schema::table('barangays', function (Blueprint $table) {
            // the fixture's own barangay ids are used below
        });

        $payload = [
            'property_type_id' => 1, 'property_subtype_id' => 11, 'name' => 'For Sale: a studio condo in Cebu City', 'address' => 'Cebu City, Cebu, Philippines',
            'price' => 3000000, 'category_id' => 1, 'ats_expiration_date' => '2027-03-01', 'agent_ats_remarks' => 'With the owner.', 'is_featured' => true,
            'ats_remarks' => 'Checked and cleared.',
        ];

        // An agent can send it, and it is not part of what is created.
        $this->as($this->id['u1']);
        $this->postJson('/api/full-listing', $payload)->assertCreated();
        $this->assertArrayNotHasKey('is_featured', $service->given[0]);
        $this->assertArrayNotHasKey('ats_remarks', $service->given[0], 'the auditor\'s remark is an admin\'s to write');
        $this->assertSame('With the owner.', $service->given[0]['agent_ats_remarks'], 'the agent\'s own remarks are theirs');
        $this->assertSame('For Sale: a studio condo in Cebu City', $service->given[0]['name'], 'the rest of it is created as ever');

        // An admin who is also an agent decides it.
        $this->as(DB::table('agents')->where('id', $this->id['s1'])->value('user_id'));
        $this->postJson('/api/full-listing', $payload)->assertCreated();
        $this->assertTrue($service->given[1]['is_featured']);
        $this->assertSame('Checked and cleared.', $service->given[1]['ats_remarks']);
    }
}
