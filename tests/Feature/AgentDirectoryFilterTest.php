<?php

namespace Tests\Feature;

use App\Http\Controllers\AgentController;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAuthTables;
use Tests\TestCase;

/**
 * The public agents directory's "City" and "Buy | Rent" filters (`city_id`, `listing_type`) and the cities list that
 * feeds the City menu. An agent matches when they have a live public listing in that city and/or of that kind, and
 * when both are asked for, on the SAME listing.
 */
class AgentDirectoryFilterTest extends TestCase
{
    use CreatesAuthTables;

    private int $cebu = 10;

    private int $davao = 20;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->createAuthTables();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'agent']]);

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
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('active');
            $table->unsignedBigInteger('address_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('listings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->unsignedBigInteger('property_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('visibility')->default('public');
            $table->string('verification_status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_user_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });
        Schema::create('page_builder', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->string('slug')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('team_agents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('agent_id');
            $table->boolean('is_leader')->default(false);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        DB::table('provinces')->insert([['id' => 1, 'name' => 'Cebu'], ['id' => 2, 'name' => 'Davao del Sur']]);
        DB::table('cities')->insert([
            ['id' => $this->cebu, 'name' => 'Cebu City', 'province_id' => 1],
            ['id' => $this->davao, 'name' => 'Davao City', 'province_id' => 2],
        ]);
        DB::table('barangays')->insert([
            ['id' => 100, 'name' => 'Lahug', 'city_id' => $this->cebu],
            ['id' => 101, 'name' => 'Banilad', 'city_id' => $this->cebu],
            ['id' => 200, 'name' => 'Buhangin', 'city_id' => $this->davao],
        ]);
        DB::table('categories')->insert([
            ['id' => 1, 'name' => 'For Sale'],
            ['id' => 2, 'name' => 'For Rent'],
            ['id' => 3, 'name' => 'Foreclosed'],
            ['id' => 4, 'name' => 'Assume Balance'],
        ]);
    }

    private function agent(string $status = 'active'): Agent
    {
        $user = User::forceCreate([
            'name' => 'Agent '.uniqid(),
            'email' => uniqid('a', true).'@example.com',
            'password' => 'secret',
            'role_id' => 2,
        ]);

        return Agent::forceCreate([
            'user_id' => $user->id,
            'first_name' => 'Agent',
            'last_name' => 'Person',
            'status' => $status,
        ]);
    }

    /** One listing for the agent: in a barangay, of a category, with the given state. */
    private function listing(Agent $agent, int $barangay, int $category, array $listing = [], array $property = []): void
    {
        $propertyId = DB::table('properties')->insertGetId(array_merge([
            'status' => 'active',
            'address_id' => $barangay,
            'created_at' => now(),
            'updated_at' => now(),
        ], $property));

        DB::table('listings')->insert(array_merge([
            'agent_id' => $agent->id,
            'property_id' => $propertyId,
            'category_id' => $category,
            'visibility' => 'public',
            'created_at' => now(),
            'updated_at' => now(),
        ], $listing));
    }

    private function ids(array $query = []): array
    {
        $request = Request::create('/api/agents', 'GET', array_merge(['public' => 1], $query));

        return app(AgentController::class)->index($request)->collection->pluck('id')->sort()->values()->all();
    }

    public function test_the_city_filter_keeps_agents_with_a_listing_in_that_city(): void
    {
        $inCebu = $this->agent();
        $this->listing($inCebu, 100, 1);
        $inDavao = $this->agent();
        $this->listing($inDavao, 200, 1);
        $both = $this->agent();
        $this->listing($both, 101, 2);
        $this->listing($both, 200, 2);

        $this->assertSame([$inCebu->id, $both->id], $this->ids(['city_id' => $this->cebu]));
        $this->assertSame([$inDavao->id, $both->id], $this->ids(['city_id' => $this->davao]));
    }

    public function test_the_type_filter_treats_buy_as_everything_you_purchase(): void
    {
        $sale = $this->agent();
        $this->listing($sale, 100, 1);
        $foreclosed = $this->agent();
        $this->listing($foreclosed, 100, 3);
        $assume = $this->agent();
        $this->listing($assume, 100, 4);
        $rental = $this->agent();
        $this->listing($rental, 100, 2);

        $this->assertSame([$sale->id, $foreclosed->id, $assume->id], $this->ids(['listing_type' => 'buy']));
        $this->assertSame([$rental->id], $this->ids(['listing_type' => 'rent']));
    }

    public function test_a_city_and_a_type_must_hold_on_the_same_listing(): void
    {
        $match = $this->agent();
        $this->listing($match, 100, 2); // a rental in Cebu City

        $split = $this->agent();
        $this->listing($split, 100, 1); // a sale in Cebu City ...
        $this->listing($split, 200, 2); // ... and a rental in Davao City

        $this->assertSame([$match->id], $this->ids(['city_id' => $this->cebu, 'listing_type' => 'rent']));
    }

    public function test_private_deleted_sold_and_inactive_agents_listings_do_not_count(): void
    {
        $private = $this->agent();
        $this->listing($private, 100, 1, ['visibility' => 'private']);

        $deletedListing = $this->agent();
        $this->listing($deletedListing, 100, 1, ['deleted_at' => now()]);

        $deletedProperty = $this->agent();
        $this->listing($deletedProperty, 100, 1, [], ['deleted_at' => now()]);

        $sold = $this->agent();
        $this->listing($sold, 100, 1, [], ['status' => 'sold']);

        $inactive = $this->agent('inactive');
        $this->listing($inactive, 100, 1);

        $live = $this->agent();
        $this->listing($live, 100, 1);

        $this->assertSame([$live->id], $this->ids(['city_id' => $this->cebu]));
        $this->assertSame([$live->id], $this->ids(['listing_type' => 'buy']));
    }

    public function test_unknown_values_are_ignored_and_the_page_shows_everyone(): void
    {
        $a = $this->agent();
        $this->listing($a, 100, 1);
        $b = $this->agent();
        $this->listing($b, 200, 2);

        $everyone = [$a->id, $b->id];
        $this->assertSame($everyone, $this->ids());
        $this->assertSame($everyone, $this->ids(['listing_type' => 'sell-it-all']));
        $this->assertSame($everyone, $this->ids(['city_id' => 'abc']));
        $this->assertSame($everyone, $this->ids(['city_id' => 0, 'listing_type' => '']));
    }

    public function test_the_filters_do_not_duplicate_an_agent_with_several_matching_listings(): void
    {
        $agent = $this->agent();
        $this->listing($agent, 100, 1);
        $this->listing($agent, 101, 1);
        $this->listing($agent, 100, 3);

        $request = Request::create('/api/agents', 'GET', ['public' => 1, 'city_id' => $this->cebu, 'listing_type' => 'buy']);
        $response = app(AgentController::class)->index($request);

        $this->assertSame([$agent->id], $response->collection->pluck('id')->all());
        $this->assertSame(1, $response->resource->total());
    }

    public function test_the_cities_list_counts_agents_with_a_live_listing_there_and_orders_by_that(): void
    {
        $one = $this->agent();
        $this->listing($one, 100, 1);
        $this->listing($one, 101, 1); // same agent twice in Cebu City: still one agent
        $two = $this->agent();
        $this->listing($two, 100, 2);
        $davao = $this->agent();
        $this->listing($davao, 200, 1);
        $hidden = $this->agent();
        $this->listing($hidden, 200, 1, ['visibility' => 'private']);

        $cities = app(AgentController::class)->filterOptions()->getData(true)['cities'];

        $this->assertSame([
            ['id' => $this->cebu, 'name' => 'Cebu City', 'province' => 'Cebu', 'agents' => 2],
            ['id' => $this->davao, 'name' => 'Davao City', 'province' => 'Davao del Sur', 'agents' => 1],
        ], $cities);
    }

    public function test_a_city_with_no_live_listing_is_not_offered(): void
    {
        DB::table('cities')->insert(['id' => 30, 'name' => 'Ghost Town', 'province_id' => 1]);
        $a = $this->agent();
        $this->listing($a, 100, 1);

        $names = array_column(app(AgentController::class)->filterOptions()->getData(true)['cities'], 'name');

        $this->assertSame(['Cebu City'], $names);
    }
}
