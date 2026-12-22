<?php

namespace Tests\Feature;

use App\Mail\BriefReceivedMailer;
use App\Models\Agent;
use App\Models\BriefLink;
use App\Models\ClientBrief;
use App\Models\Role;
use App\Models\User;
use App\Support\Briefs;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Buyers & Sellers Link: one permanent link per agent, two public briefs,
 * every answer narrowed to known option keys, and the briefs scoped to the
 * agent they came through.
 */
class BriefLinkTest extends TestCase
{
    private User $agentUser;

    private Agent $agent;

    private User $otherAgentUser;

    private Agent $otherAgent;

    private User $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.guest_api_secret' => 'guest-secret']);
        Mail::fake();

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('avatar')->nullable();
            $t->string('mobile_no')->nullable();
            $t->foreignId('role_id')->nullable();
            $t->timestamps();
        });
        Schema::create('agents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->text('avatar')->nullable();
            $t->string('mobile_no')->nullable();
            $t->string('whats_app_no')->nullable();
            $t->string('lr_email')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('brief_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable();
            $t->foreignId('agent_id')->nullable()->unique();
            $t->string('slug', 80)->unique();
            $t->string('code', 12)->unique();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('client_briefs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('brief_link_id');
            $t->foreignId('agent_id')->nullable();
            $t->foreignId('user_id')->nullable();
            $t->string('kind', 10);
            $t->string('name', 200);
            $t->string('phone_code', 8)->default('+63');
            $t->string('phone', 32);
            $t->string('email', 320);
            $t->string('contact_time', 20)->nullable();
            $t->string('budget', 20)->nullable();
            $t->text('message')->nullable();
            $t->json('profile');
            $t->json('photos')->nullable();
            $t->foreignId('listing_id')->nullable();
            $t->string('ip_address', 64)->nullable();
            $t->string('user_agent', 512)->nullable();
            $t->timestamps();
        });
        Schema::create('cities', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('province_id')->nullable();
        });
        Schema::create('barangays', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('city_id');
        });
        Schema::create('listings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agent_id')->nullable();
            $t->string('name')->nullable();
            $t->string('visibility')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Model::unguard();
        $roles = [];
        foreach (['admin', 'agent', 'client'] as $name) {
            $roles[$name] = Role::create(['name' => $name]);
        }
        $this->agentUser = User::create(['name' => 'Neil Allan Mary', 'email' => 'neil@example.test', 'role_id' => $roles['agent']->id]);
        $this->agent = Agent::create([
            'user_id' => $this->agentUser->id,
            'first_name' => 'NEIL ALLAN',
            'last_name' => 'MARY',
            'mobile_no' => '0917 123 4567',
            'status' => 'active',
        ]);
        $this->otherAgentUser = User::create(['name' => 'Other Agent', 'email' => 'other@example.test', 'role_id' => $roles['agent']->id]);
        $this->otherAgent = Agent::create(['user_id' => $this->otherAgentUser->id, 'first_name' => 'Other', 'last_name' => 'Agent', 'status' => 'active']);
        $this->client = User::create(['name' => 'Juan Dela Cruz', 'email' => 'juan@example.test', 'role_id' => $roles['client']->id]);
        $this->admin = User::create(['name' => 'IT Admin', 'email' => 'admin@example.test', 'role_id' => $roles['admin']->id]);
        Model::reguard();
    }

    private function guest(): static
    {
        $payload = json_encode(['exp' => time() + 600]);

        return $this->withHeader('X-Guest-Token', base64_encode($payload).'.'.hash_hmac('sha256', $payload, 'guest-secret'));
    }

    private function as(User $user): static
    {
        Sanctum::actingAs($user, ['*']);

        return $this->guest();
    }

    private function link(Agent $agent, array $extra = []): BriefLink
    {
        return BriefLink::create(array_merge(['user_id' => $agent->user_id, 'agent_id' => $agent->id, 'slug' => 'agent-'.$agent->id, 'code' => 'c'.str_pad((string) $agent->id, 7, 'x')], $extra));
    }

    private function buyerPayload(array $over = []): array
    {
        return array_replace_recursive([
            'kind' => 'buyer',
            'name' => 'Juan Dela Cruz',
            'phone_code' => '+63',
            'phone' => '0917 555 1234',
            'email' => 'Juan@Example.test',
            'contact_time' => 'evening',
            'budget' => '3m_5m',
            'message' => 'Near my work in IT Park please.',
            'profile' => [
                'residence' => 'ph',
                'contact_channel' => 'viber',
                'buying_for' => 'family',
                'buy_timeline' => '1_3m',
                'property_types' => ['condo', 'house_lot', 'bogus'],
                'areas' => ['cebu'],
                'areas_cities' => ['Cebu City, Cebu', '  Mandaue City, Cebu ', 'Cebu City, Cebu'],
                'must_haves' => ['school', 'flood_free'],
                'payment' => 'cash',
                'loan_status' => 'approved',
                'readiness' => 'reserve',
                'profession' => 'Nurse',
                'hacker' => 'drop table',
            ],
        ], $over);
    }

    private function sellerPayload(array $over = []): array
    {
        return array_replace_recursive([
            'kind' => 'seller',
            'name' => 'Maria Santos',
            'phone_code' => '+63',
            'phone' => '09181234567',
            'email' => 'maria@example.test',
            'profile' => [
                'relation' => 'owner',
                'property_type' => 'house_lot',
                'area' => 'cebu',
                'city' => 'Liloan, Cebu',
                'bedrooms' => '3',
                'completion' => 'ready',
                'sell_timeline' => 'asap',
            ],
        ], $over);
    }

    /** A seller's photo through the public uploader; the key, url and signature it hands back. */
    private function uploadPhoto(BriefLink $link, string $name = 'house.jpg', int $width = 2400): array
    {
        return $this->guest()->withHeader('Accept', 'application/json')
            ->post("/api/brief-links/{$link->code}/photos", ['photo' => UploadedFile::fake()->image($name, $width, (int) ($width * 2 / 3))])
            ->assertCreated()
            ->json('data');
    }

    /** Five photos through the uploader, the least a seller's brief must carry (fake the s3 disk first). */
    private function photosFor(BriefLink $link, int $n = Briefs::MIN_PHOTOS): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $p = $this->uploadPhoto($link, "photo{$i}.jpg", 800);
            $out[] = ['key' => $p['key'], 'sig' => $p['sig']];
        }

        return $out;
    }

    // ── definitions ───────────────────────────────────────────────────────

    public function test_the_definitions_are_public_and_carry_both_briefs(): void
    {
        $res = $this->getJson('/api/briefs/questions')->assertOk();
        $this->assertCount(4, $res->json('buyer.steps'));
        $this->assertCount(4, $res->json('seller.steps'));
        $this->assertSame('Under ₱1M', $res->json('budget.0.label'));
        $this->assertSame('Pag-IBIG loan', collect($res->json('buyer.questions.payment.options'))->firstWhere('value', 'pagibig')['label']);
        $this->assertSame(['key' => 'payment', 'in' => ['bank_loan', 'pagibig']], $res->json('buyer.questions.loan_status.show_when'));
    }

    // ── the agent's link ──────────────────────────────────────────────────

    public function test_an_agent_gets_one_link_named_after_them_and_keeps_it(): void
    {
        $first = $this->as($this->agentUser)->postJson('/api/agent/brief-link')->assertOk();
        $this->assertSame('neil-allan-mary', $first->json('data.slug'));
        $this->assertTrue($first->json('data.is_active'), 'live from the start, not null until a reload');
        $this->assertMatchesRegularExpression('/^[23456789abcdefghjkmnpqrstuvwxyz]{8}$/', $first->json('data.code'));

        $again = $this->as($this->agentUser)->postJson('/api/agent/brief-link')->assertOk();
        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        $this->assertSame(1, BriefLink::count());
    }

    public function test_a_second_agent_with_the_same_name_gets_a_numbered_address(): void
    {
        $this->link($this->otherAgent, ['slug' => 'neil-allan-mary']);

        $this->as($this->agentUser)->postJson('/api/agent/brief-link')
            ->assertOk()
            ->assertJsonPath('data.slug', 'neil-allan-mary-2');
    }

    public function test_a_client_has_no_link(): void
    {
        $this->as($this->client)->postJson('/api/agent/brief-link')->assertForbidden();
    }

    // ── the public page ───────────────────────────────────────────────────

    public function test_the_public_page_data_loads_with_no_token_and_shows_the_agent(): void
    {
        $link = $this->link($this->agent, ['slug' => 'neil-allan-mary']);

        $this->getJson('/api/brief-links/neil-allan-mary')
            ->assertOk()
            ->assertJsonPath('data.code', $link->code)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.agent.name', 'Neil Allan Mary')
            ->assertJsonPath('data.agent.first_name', 'Neil')
            ->assertJsonPath('data.agent.initials', 'NM')
            ->assertJsonPath('data.agent.phone', '639171234567')
            ->assertJsonPath('data.agent.whatsapp', '639171234567');

        $this->getJson('/api/brief-links/nobody-here')->assertNotFound();
    }

    public function test_a_blocked_agents_link_is_gone(): void
    {
        $this->link($this->agent, ['slug' => 'neil-allan-mary']);
        $this->agent->update(['status' => 'resigned']);

        $this->getJson('/api/brief-links/neil-allan-mary')->assertNotFound();
    }

    public function test_a_terminated_agents_link_is_gone(): void
    {
        $this->link($this->agent, ['slug' => 'neil-allan-mary']);
        $this->agent->update(['status' => 'terminated']);

        $this->getJson('/api/brief-links/neil-allan-mary')->assertNotFound();
    }

    // ── the website's /sell page ──────────────────────────────────────────

    public function test_the_sell_page_makes_an_agents_link_the_first_time_and_keeps_it(): void
    {
        $this->guest()->postJson("/api/brief-links/for-agent/{$this->agent->id}")
            ->assertOk()
            ->assertExactJson(['data' => ['slug' => 'neil-allan-mary']]);
        $this->guest()->postJson("/api/brief-links/for-agent/{$this->agent->id}")
            ->assertOk()
            ->assertJsonPath('data.slug', 'neil-allan-mary');

        $link = BriefLink::sole();
        $this->assertSame($this->agent->id, $link->agent_id);
        $this->assertSame($this->agentUser->id, $link->user_id, 'its briefs show on the agent\'s dashboard');
        $this->assertTrue($link->is_active);

        // The agent opening their own page later finds the same link, and owners reach its public page.
        $this->as($this->agentUser)->postJson('/api/agent/brief-link')->assertOk()->assertJsonPath('data.id', $link->id);
        $this->getJson('/api/brief-links/neil-allan-mary')->assertOk()->assertJsonPath('data.agent.name', 'Neil Allan Mary');
    }

    public function test_the_sell_page_opens_the_link_an_agent_already_has(): void
    {
        $this->link($this->agent, ['slug' => 'neil-sells']);

        $this->guest()->postJson("/api/brief-links/for-agent/{$this->agent->id}")
            ->assertOk()
            ->assertJsonPath('data.slug', 'neil-sells');
        $this->assertSame(1, BriefLink::count());
    }

    public function test_the_sell_page_opens_an_admin_who_lists_by_their_own_link(): void
    {
        Model::unguard();
        $adminAgent = Agent::create(['user_id' => $this->admin->id, 'first_name' => 'IT', 'last_name' => 'Admin', 'status' => 'active']);
        DB::table('listings')->insert(['agent_id' => $adminAgent->id, 'name' => 'Lot in Liloan', 'visibility' => 'public']);
        Model::reguard();
        $this->as($this->admin)->postJson('/api/agent/brief-link')->assertOk();
        $this->flushHeaders();
        app('auth')->forgetGuards();

        $this->guest()->postJson("/api/brief-links/for-agent/{$adminAgent->id}")
            ->assertOk()
            ->assertJsonPath('data.slug', 'it-admin');
        $this->assertSame(1, BriefLink::count(), 'the admin\'s own link, not a second one');
    }

    public function test_the_sell_page_opens_no_link_the_directory_would_not_show(): void
    {
        Model::unguard();
        $clientRow = Agent::create(['user_id' => $this->client->id, 'first_name' => 'Juan', 'last_name' => 'Cruz', 'status' => 'active']);
        $quietAdmin = Agent::create(['user_id' => $this->admin->id, 'first_name' => 'IT', 'last_name' => 'Admin', 'status' => 'active']);
        Model::reguard();
        $this->link($this->otherAgent, ['is_active' => false]);
        $this->agent->update(['status' => 'resigned']);

        $this->guest()->postJson("/api/brief-links/for-agent/{$this->agent->id}")->assertNotFound(); // resigned
        $this->guest()->postJson("/api/brief-links/for-agent/{$this->otherAgent->id}")->assertNotFound(); // paused link
        $this->guest()->postJson("/api/brief-links/for-agent/{$clientRow->id}")->assertNotFound(); // not an agent's account
        $this->guest()->postJson("/api/brief-links/for-agent/{$quietAdmin->id}")->assertNotFound(); // an admin with no listing
        $this->guest()->postJson('/api/brief-links/for-agent/999999')->assertNotFound();
        $this->flushHeaders()->postJson("/api/brief-links/for-agent/{$this->otherAgent->id}")->assertUnauthorized(); // no guest token

        $this->assertSame(1, BriefLink::count(), 'nothing made for any of them');
    }

    // ── a buyer's brief ───────────────────────────────────────────────────

    public function test_a_buyer_brief_is_stored_clean_graded_and_emailed_to_the_agent(): void
    {
        $link = $this->link($this->agent);

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->buyerPayload())->assertCreated();

        $brief = ClientBrief::firstOrFail();
        $this->assertSame('buyer', $brief->kind);
        $this->assertSame($this->agent->id, $brief->agent_id);
        $this->assertSame('juan@example.test', $brief->email);
        $this->assertSame('3m_5m', $brief->budget);
        $p = $brief->profile;
        $this->assertSame(['condo', 'house_lot'], $p['property_types'], 'unknown option dropped');
        $this->assertSame(['Cebu City, Cebu', 'Mandaue City, Cebu'], $p['areas_cities'], 'trimmed and de-duplicated');
        $this->assertArrayNotHasKey('loan_status', $p, 'a pre-approval only applies to a loan buyer');
        $this->assertArrayNotHasKey('hacker', $p);
        $this->assertSame('Nurse', $p['profession']);
        $this->assertSame('priority', Briefs::grade($brief->budget, $p));

        Mail::assertSent(BriefReceivedMailer::class, function (BriefReceivedMailer $mail) use ($brief) {
            $mail->assertHasTo('neil@example.test');

            return $mail->brief->is($brief) && $mail->envelope()->subject === 'New buyer brief: Juan Dela Cruz';
        });
    }

    public function test_the_email_reads_every_answer_in_the_clients_steps(): void
    {
        $link = $this->link($this->agent);
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->buyerPayload())->assertCreated();

        $html = (new BriefReceivedMailer(ClientBrief::firstOrFail(), $link))->render();
        foreach (['Neil Allan Mary', 'Juan Dela Cruz', '+63 0917 555 1234', '₱3M – 5M', 'Condominium, House and Lot', 'Cebu, Cebu City, Cebu, Mandaue City, Cebu', 'Near schools, Flood-free area', 'Priority', 'Near my work in IT Park please.', 'wa.me/639175551234', '/agent/buyers-link?view=buyers&amp;brief='] as $needle) {
            $this->assertStringContainsString($needle, $html, "email shows: $needle");
        }
    }

    public function test_the_honeypot_swallows_bots(): void
    {
        $link = $this->link($this->agent);

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->buyerPayload(['website' => 'http://spam']))->assertOk();

        $this->assertSame(0, ClientBrief::count());
        Mail::assertNothingSent();
    }

    public function test_a_required_answer_or_the_budget_missing_is_a_422_that_names_it(): void
    {
        $link = $this->link($this->agent);

        $payload = $this->buyerPayload();
        unset($payload['profile']['buying_for']);
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Please answer "Who are you buying for?".');

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->buyerPayload(['budget' => 'millions']))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Please choose your budget.');

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->buyerPayload(['phone' => 'abc']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);

        $this->assertSame(0, ClientBrief::count());
    }

    public function test_a_paused_link_or_a_bad_code_takes_nothing(): void
    {
        $link = $this->link($this->agent, ['is_active' => false]);

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->buyerPayload())->assertNotFound();
        $this->guest()->postJson('/api/brief-links/zzzzzzzz/briefs', $this->buyerPayload())->assertNotFound();
        $this->flushHeaders()->postJson("/api/brief-links/{$link->code}/briefs", $this->buyerPayload())->assertUnauthorized(); // no guest token
    }

    // ── a seller's brief ──────────────────────────────────────────────────

    public function test_a_seller_brief_keeps_only_the_questions_that_apply(): void
    {
        Storage::fake('s3');
        $link = $this->link($this->agent);

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", [
            'kind' => 'seller',
            'name' => 'Maria Santos',
            'phone_code' => '+63',
            'phone' => '09181234567',
            'email' => 'maria@example.test',
            'photos' => $this->photosFor($link),
            'profile' => [
                'relation' => 'owner',
                'property_type' => 'lot',
                'area' => 'cebu',
                'city' => 'Liloan, Cebu',
                'bedrooms' => '3',          // a lot has no rooms
                'furnishing' => 'furnished', // nor furniture
                'lot_area_sqm' => '1,250',
                'asking_price' => '₱2,500,000',
                'completion' => 'preselling',
                'ownership' => 'fully_paid',
                'paid_percent' => '80_plus', // only while still paying
                'turnover' => '1_2y',
                'occupancy' => 'tenanted',   // only for a built property
                'tenancy_ends' => '3_6m',
                'title' => 'clean',
                'sell_timeline' => 'asap',
            ],
        ])->assertCreated();

        $p = ClientBrief::firstOrFail()->profile;
        $this->assertSame('Liloan, Cebu', $p['city']);
        $this->assertSame('1250', $p['lot_area_sqm']);
        $this->assertSame('2500000', $p['asking_price']);
        $this->assertSame('1_2y', $p['turnover']);
        foreach (['bedrooms', 'furnishing', 'paid_percent', 'occupancy', 'tenancy_ends'] as $gone) {
            $this->assertArrayNotHasKey($gone, $p, "$gone does not apply");
        }
        $this->assertNull(ClientBrief::first()->budget);

        Mail::assertSent(BriefReceivedMailer::class, fn ($m) => $m->envelope()->subject === 'New seller brief: Maria Santos');
    }

    public function test_a_seller_must_say_where_the_property_is(): void
    {
        $link = $this->link($this->agent);

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", [
            'kind' => 'seller',
            'name' => 'Maria Santos',
            'phone_code' => '+63',
            'phone' => '09181234567',
            'email' => 'maria@example.test',
            'profile' => ['property_type' => 'condo', 'completion' => 'ready', 'sell_timeline' => 'asap'],
        ])->assertUnprocessable()->assertJsonPath('message', 'Please tell us where the property is.');
    }

    // ── reading briefs ────────────────────────────────────────────────────

    // ── exactly where the property is ─────────────────────────────────────

    public function test_a_seller_can_say_exactly_where_the_property_is(): void
    {
        Storage::fake('s3');
        $link = $this->link($this->agent);
        DB::table('cities')->insert([['id' => 10, 'name' => 'Cebu City', 'province_id' => 1], ['id' => 11, 'name' => 'Mandaue City', 'province_id' => 1]]);
        DB::table('barangays')->insert([['id' => 100, 'name' => 'Busay', 'city_id' => 10], ['id' => 200, 'name' => 'Tipolo', 'city_id' => 11]]);

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['photos' => $this->photosFor($link), 'profile' => [
            'city' => 'Cebu City, Cebu', 'city_id' => '10', 'barangay_id' => '100', 'barangay' => 'Busay',
            'street' => '  Lot 12 Block 3,  Mango Avenue ', 'geo_lat' => '10.3157', 'geo_lng' => '123.8854', 'parking' => '2',
            'features' => ['garden', 'garage'], // garage left the list; it is dropped quietly
        ]]))->assertCreated();
        $brief = ClientBrief::firstOrFail();
        $p = $brief->profile;
        $this->assertSame(['10', '100', 'Busay', 'Lot 12 Block 3,  Mango Avenue', '10.315700', '123.885400', '2', ['garden']],
            [$p['city_id'], $p['barangay_id'], $p['barangay'], $p['street'], $p['geo_lat'], $p['geo_lng'], $p['parking'], $p['features']]);

        $html = (new BriefReceivedMailer($brief, $link))->render();
        foreach (['Busay', 'Lot 12 Block 3,  Mango Avenue', 'maps.google.com/?q=10.315700,123.885400', 'Parking', '>2<'] as $needle) {
            $this->assertStringContainsString($needle, $html, "email shows: $needle");
        }
        $this->assertStringNotContainsString('garage', $html);

        // An unknown city, a barangay from another city and a pin abroad are dropped; the names stay.
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['name' => 'Second Seller', 'photos' => $this->photosFor($link), 'profile' => [
            'city_id' => '99', 'barangay_id' => '200', 'barangay' => 'Tipolo', 'street' => 'Somewhere', 'geo_lat' => '25.03', 'geo_lng' => '121.56',
        ]]))->assertCreated();
        $p = ClientBrief::where('name', 'Second Seller')->firstOrFail()->profile;
        foreach (['city_id', 'barangay_id', 'geo_lat', 'geo_lng'] as $gone) {
            $this->assertArrayNotHasKey($gone, $p, "$gone was not ours");
        }
        $this->assertSame(['Tipolo', 'Somewhere'], [$p['barangay'], $p['street']]);
        // A barangay of a known city, but the wrong one, goes too.
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['name' => 'Third Seller', 'photos' => $this->photosFor($link), 'profile' => ['city_id' => '10', 'barangay_id' => '200']]))->assertCreated();
        $p = ClientBrief::where('name', 'Third Seller')->firstOrFail()->profile;
        $this->assertSame('10', $p['city_id']);
        $this->assertArrayNotHasKey('barangay_id', $p);
    }

    // ── a seller's photos ─────────────────────────────────────────────────

    /**
     * The Sellers Link's property step is the create-listing form's own fields: their ids are kept when they are
     * the site's rows, each with its name beside it, a count of 0 is an answer, and what is not ours is dropped.
     */
    public function test_a_seller_brief_keeps_the_listing_forms_own_answers(): void
    {
        Storage::fake('s3');
        $link = $this->link($this->agent);
        // The site's own lists the listing form picks from (this file builds only the tables a test needs).
        foreach (['provinces' => ['code'], 'categories' => [], 'property_types' => [], 'furnishings' => [], 'amenities' => ['slug']] as $table => $extra) {
            Schema::create($table, function (Blueprint $t) use ($extra) {
                $t->id();
                $t->string('name');
                foreach ($extra as $column) {
                    $t->string($column)->nullable();
                }
            });
        }
        Schema::create('property_subtypes', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('property_type_id');
        });
        $province = DB::table('provinces')->insertGetId(['name' => 'Cebu', 'code' => 'CEB']);
        DB::table('cities')->insert(['id' => 10, 'name' => 'Cebu City', 'province_id' => $province]);
        DB::table('barangays')->insert(['id' => 100, 'name' => 'Lahug', 'city_id' => 10]);
        $sale = DB::table('categories')->insertGetId(['name' => 'For Sale']);
        $condo = DB::table('property_types')->insertGetId(['name' => 'Condominium']);
        $house = DB::table('property_types')->insertGetId(['name' => 'House']);
        $studio = DB::table('property_subtypes')->insertGetId(['name' => 'Studio', 'property_type_id' => $condo]);
        $townhouse = DB::table('property_subtypes')->insertGetId(['name' => 'Townhouse', 'property_type_id' => $house]);
        $furnished = DB::table('furnishings')->insertGetId(['name' => 'Fully Furnished']);
        $pool = DB::table('amenities')->insertGetId(['name' => 'Swimming Pool', 'slug' => 'swimming-pool']);
        $gym = DB::table('amenities')->insertGetId(['name' => 'Fitness Gym', 'slug' => 'fitness-gym']);

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['photos' => $this->photosFor($link), 'profile' => [
            'property_type' => 'condo', 'bedrooms' => 'studio', 'city' => null, 'area' => null,
            // The barangay alone: its city follows.
            'barangay_id' => '100', 'street' => '22 Gorordo Avenue', 'postal_code' => '6000', 'province_id' => (string) $province,
            'category_id' => (string) $sale, 'type_id' => (string) $condo, 'subtype_id' => (string) $studio,
            'project_name' => 'Mivesa Garden Residences',
            'bedroom_count' => '0', 'bathroom_count' => '1', 'garage_count' => '0',
            'furnishing_id' => (string) $furnished, 'turnover_status' => 'rfo',
            'amenity_ids' => [(string) $pool, (string) $gym, '999999'],
            'asking_price' => '4500000',
        ]]))->assertCreated();
        $brief = ClientBrief::firstOrFail();
        $p = $brief->profile;

        $this->assertSame(
            [(string) $sale, 'For Sale', (string) $condo, 'Condominium', (string) $studio, 'Studio', (string) $furnished, 'Fully Furnished'],
            [$p['category_id'], $p['category'], $p['type_id'], $p['listing_type'], $p['subtype_id'], $p['listing_subtype'], $p['furnishing_id'], $p['listing_furnishing']],
        );
        $this->assertSame(['0', '1', '0', 'rfo'], [$p['bedroom_count'], $p['bathroom_count'], $p['garage_count'], $p['turnover_status']], 'a count of 0 is an answer');
        $this->assertSame([[(string) $pool, (string) $gym], ['Swimming Pool', 'Fitness Gym']], [$p['amenity_ids'], $p['amenities']], 'an amenity that is not ours is dropped');
        $this->assertSame(['10', 'Cebu City, Cebu', '100', 'Lahug', 'Mivesa Garden Residences'], [$p['city_id'], $p['city'], $p['barangay_id'], $p['barangay'], $p['project_name']]);

        $html = (new BriefReceivedMailer($brief, $link))->render();
        foreach (['For Sale', 'Condominium · Studio', 'Mivesa Garden Residences', 'Ready for occupancy', 'Swimming Pool, Fitness Gym', 'Lahug', '22 Gorordo Avenue', '6000'] as $needle) {
            $this->assertStringContainsString($needle, $html, "email shows: $needle");
        }

        // A subtype of another type, a category that does not exist and a turnover that is not one of the three are not kept.
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['name' => 'Second Seller', 'photos' => $this->photosFor($link), 'profile' => [
            'category_id' => '999999', 'type_id' => (string) $condo, 'subtype_id' => (string) $townhouse, 'turnover_status' => 'soon', 'bedroom_count' => 'two',
        ]]))->assertCreated();
        $second = ClientBrief::where('name', 'Second Seller')->firstOrFail()->profile;
        foreach (['category_id', 'category', 'subtype_id', 'listing_subtype', 'turnover_status', 'bedroom_count'] as $gone) {
            $this->assertArrayNotHasKey($gone, $second, "$gone was not ours");
        }
        $this->assertSame('Condominium', $second['listing_type']);
    }

    public function test_a_seller_can_send_photos_of_the_property(): void
    {
        Storage::fake('s3');
        config(['filesystems.disks.s3.url' => 'https://cdn.example.test']);
        $link = $this->link($this->agent);

        $one = $this->uploadPhoto($link);
        $two = $this->uploadPhoto($link, 'kitchen.png', 900);
        // Six more: an owner who sends ten photos must still be able to send the
        // brief, so the uploads and the briefs count on separate throttles.
        $more = [];
        for ($i = 0; $i < 6; $i++) {
            $more[] = $this->uploadPhoto($link, "room{$i}.jpg", 800);
        }
        $this->assertStringStartsWith("/filipinohomes-new/briefs/{$link->code}/", $one['key']);
        $this->assertStringEndsWith('.webp', $one['key']);
        $this->assertSame('https://cdn.example.test'.$one['key'], $one['url']);
        $this->assertSame(64, strlen($one['sig']));
        Storage::disk('s3')->assertExists(ltrim($one['key'], '/'));
        // Re-encoded and bounded: a 2400px upload is stored no wider than 1600, a small one is never upscaled.
        $read = fn (array $p) => (new ImageManager(new Driver))->read(Storage::disk('s3')->get(ltrim($p['key'], '/')));
        $this->assertSame(1600, $read($one)->width());
        $this->assertSame(900, $read($two)->width());

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload([
            'photos' => [
                ['key' => $two['key'], 'sig' => $two['sig']],
                ['key' => $one['key'], 'sig' => $one['sig']],
                ['key' => $one['key'], 'sig' => $one['sig']], // sent twice, kept once
                ...array_map(fn ($p) => ['key' => $p['key'], 'sig' => $p['sig']], array_slice($more, 0, 3)),
            ],
        ]))->assertCreated();

        $brief = ClientBrief::firstOrFail();
        $this->assertSame([$two['key'], $one['key'], $more[0]['key'], $more[1]['key'], $more[2]['key']], $brief->photos, 'in the order the seller put them');

        $this->as($this->agentUser)->getJson('/api/agent/briefs?kind=seller')
            ->assertOk()
            ->assertJsonCount(5, 'data.0.photos')
            ->assertJsonPath('data.0.photos.0.url', $two['url'])
            ->assertJsonPath('data.0.photos.1.key', $one['key']);

        $html = (new BriefReceivedMailer($brief, $link))->render();
        $this->assertStringContainsString('Photos (5)', $html);
        $this->assertStringContainsString($one['url'], $html);
        $this->assertStringContainsString($two['url'], $html);
    }

    public function test_a_brief_keeps_only_photos_our_uploader_signed_for_its_link(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class); // six briefs here, the route allows five
        Storage::fake('s3');
        $link = $this->link($this->agent);
        $other = $this->link($this->otherAgent);
        $mine = $this->uploadPhoto($link);
        $theirs = $this->uploadPhoto($other);
        $refused = 'One of your photos did not upload properly. Please remove it and add it again.';

        // Another link's photo, correctly signed, is still not this link's.
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['photos' => [['key' => $theirs['key'], 'sig' => $theirs['sig']]]]))
            ->assertUnprocessable()->assertJsonPath('message', $refused);
        // A forged signature.
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['photos' => [['key' => $mine['key'], 'sig' => str_repeat('0', 64)]]]))
            ->assertUnprocessable()->assertJsonPath('message', $refused);
        // A key that was never uploaded, under the right folder.
        $forged = "/filipinohomes-new/briefs/{$link->code}/made-up.webp";
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['photos' => [['key' => $forged, 'sig' => hash_hmac('sha256', $forged, 'not-the-app-key')]]]))
            ->assertUnprocessable()->assertJsonPath('message', $refused);
        // More than the cap.
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['photos' => array_fill(0, Briefs::MAX_PHOTOS + 1, ['key' => $mine['key'], 'sig' => $mine['sig']])]))
            ->assertUnprocessable()->assertJsonPath('message', $refused);
        $this->assertSame(0, ClientBrief::count());

        // Fewer than five is refused and five go through; a buyer's brief never carries any whatever it sends.
        $tooFew = 'Please add at least '.Briefs::MIN_PHOTOS.' photos of the property.';
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload())
            ->assertUnprocessable()->assertJsonPath('message', $tooFew);
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['photos' => [['key' => $mine['key'], 'sig' => $mine['sig']]]]))
            ->assertUnprocessable()->assertJsonPath('message', $tooFew);
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['photos' => $this->photosFor($link)]))->assertCreated();
        $this->assertCount(Briefs::MIN_PHOTOS, ClientBrief::latest('id')->firstOrFail()->photos);
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->buyerPayload(['photos' => [['key' => $mine['key'], 'sig' => $mine['sig']]]]))->assertCreated();
        $this->assertNull(ClientBrief::latest('id')->firstOrFail()->photos);
        $this->as($this->agentUser)->getJson('/api/agent/briefs')->assertOk()->assertJsonPath('data.0.photos', []);
    }

    public function test_a_photo_upload_needs_a_real_image_and_a_live_link(): void
    {
        Storage::fake('s3');
        $link = $this->link($this->agent);
        $post = fn (BriefLink $l, UploadedFile $f) => $this->guest()->withHeader('Accept', 'application/json')->post("/api/brief-links/{$l->code}/photos", ['photo' => $f]);

        $post($link, UploadedFile::fake()->create('deed.pdf', 100, 'application/pdf'))
            ->assertUnprocessable()->assertJsonPath('message', 'Please choose a photo (JPG, PNG or WebP).');
        $post($link, UploadedFile::fake()->createWithContent('house.jpg', 'not really a jpeg'))
            ->assertUnprocessable();
        $this->guest()->withHeader('Accept', 'application/json')->post("/api/brief-links/{$link->code}/photos", [])
            ->assertUnprocessable()->assertJsonPath('message', 'Please choose a photo (JPG, PNG or WebP).');

        $link->update(['is_active' => false]);
        $post($link, UploadedFile::fake()->image('house.jpg'))->assertNotFound();
        $post($this->link($this->otherAgent, ['slug' => 'ghost', 'code' => 'ghost123']), UploadedFile::fake()->image('house.jpg'))->assertCreated();
        $this->otherAgent->update(['status' => 'resigned']);
        $post(BriefLink::where('code', 'ghost123')->firstOrFail(), UploadedFile::fake()->image('house.jpg'))->assertNotFound();

        $this->assertCount(1, Storage::disk('s3')->allFiles(), 'only the live link\'s upload landed');
    }

    // ── a seller's brief becomes a listing ────────────────────────────────

    public function test_an_agent_records_the_listing_they_made_from_a_sellers_brief(): void
    {
        Storage::fake('s3');
        $link = $this->link($this->agent);
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->sellerPayload(['photos' => $this->photosFor($link)]))->assertCreated();
        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->buyerPayload())->assertCreated();
        $seller = ClientBrief::where('kind', 'seller')->firstOrFail();
        $buyer = ClientBrief::where('kind', 'buyer')->firstOrFail();
        $mine = DB::table('listings')->insertGetId(['agent_id' => $this->agent->id, 'name' => 'Mine', 'created_at' => now(), 'updated_at' => now()]);
        $theirs = DB::table('listings')->insertGetId(['agent_id' => $this->otherAgent->id, 'name' => 'Theirs', 'created_at' => now(), 'updated_at' => now()]);

        $this->as($this->agentUser)->getJson('/api/agent/briefs?kind=seller')->assertOk()->assertJsonPath('data.0.listing_id', null);

        // Not theirs: another agent's listing, a buyer's brief, someone else's brief.
        $this->as($this->agentUser)->postJson("/api/agent/briefs/{$seller->id}/listing", ['listing_id' => $theirs])
            ->assertUnprocessable()->assertJsonPath('message', 'That listing is not yours.');
        $this->as($this->agentUser)->postJson("/api/agent/briefs/{$buyer->id}/listing", ['listing_id' => $mine])
            ->assertUnprocessable()->assertJsonPath('message', "Only a seller's brief can become a listing.");
        $this->as($this->otherAgentUser)->postJson("/api/agent/briefs/{$seller->id}/listing", ['listing_id' => $theirs])
            ->assertNotFound();
        $this->as($this->agentUser)->postJson("/api/agent/briefs/{$seller->id}/listing", ['listing_id' => 999999])
            ->assertUnprocessable();
        $this->assertNull($seller->fresh()->listing_id);

        $this->as($this->agentUser)->postJson("/api/agent/briefs/{$seller->id}/listing", ['listing_id' => $mine])
            ->assertOk()->assertJsonPath('data.listing_id', $mine);
        $this->assertSame($mine, $seller->fresh()->listing_id);
        $this->as($this->agentUser)->getJson('/api/agent/briefs?kind=seller')->assertOk()->assertJsonPath('data.0.listing_id', $mine);
        // The admin's list carries it too, and says whose leads are the admin's own.
        $this->as($this->admin)->getJson('/api/admin/briefs?kind=seller')->assertOk()->assertJsonPath('data.0.listing_id', $mine)->assertJsonPath('data.0.is_mine', false);
        $this->as($this->agentUser)->getJson('/api/agent/briefs?kind=seller')->assertOk()->assertJsonPath('data.0.is_mine', true);
    }

    public function test_an_agent_reads_only_their_own_briefs_and_an_admin_reads_all(): void
    {
        $mine = $this->link($this->agent);
        $theirs = $this->link($this->otherAgent);
        $this->guest()->postJson("/api/brief-links/{$mine->code}/briefs", $this->buyerPayload())->assertCreated();
        $this->guest()->postJson("/api/brief-links/{$mine->code}/briefs", $this->buyerPayload(['budget' => 'under_1m', 'profile' => ['buy_timeline' => 'exploring', 'readiness' => 'exploring']]))->assertCreated();
        $this->guest()->postJson("/api/brief-links/{$theirs->code}/briefs", $this->buyerPayload(['name' => 'Someone Else']))->assertCreated();

        $list = $this->as($this->agentUser)->getJson('/api/agent/briefs')->assertOk();
        $this->assertCount(2, $list->json('data'));
        $this->assertSame(['info', 'priority'], array_column($list->json('data'), 'grade'), 'newest first, graded');

        $this->as($this->agentUser)->getJson('/api/agent/briefs?kind=seller')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->otherAgentUser)->getJson('/api/agent/briefs')->assertOk()->assertJsonCount(1, 'data');
        $this->as($this->client)->getJson('/api/agent/briefs')->assertForbidden();

        $all = $this->as($this->admin)->getJson('/api/admin/briefs')->assertOk();
        $this->assertCount(3, $all->json('data'));
        $this->assertSame('Other Agent', $all->json('data.0.agent.full_name'));
        $this->assertSame($this->otherAgentUser->id, $all->json('data.0.agent.id'), 'the owner key is the account');
        $this->assertFalse($all->json('data.0.agent.is_admin'));
        $this->as($this->agentUser)->getJson('/api/admin/briefs')->assertForbidden();
    }

    // ── an admin's own link ───────────────────────────────────────────────

    public function test_an_admin_without_an_agent_row_has_a_link_and_gets_its_briefs(): void
    {
        $res = $this->as($this->admin)->postJson('/api/agent/brief-link')->assertOk();
        $this->assertSame('it-admin', $res->json('data.slug'), 'named after the account when there is no agent row');
        $link = BriefLink::findOrFail($res->json('data.id'));
        $this->assertSame($this->admin->id, $link->user_id);
        $this->assertNull($link->agent_id);

        $this->getJson('/api/brief-links/it-admin')
            ->assertOk()
            ->assertJsonPath('data.agent.name', 'It Admin')
            ->assertJsonPath('data.agent.first_name', 'It')
            ->assertJsonPath('data.agent.initials', 'IA');

        $this->guest()->postJson("/api/brief-links/{$link->code}/briefs", $this->buyerPayload())->assertCreated();
        $brief = ClientBrief::firstOrFail();
        $this->assertSame($this->admin->id, $brief->user_id);
        $this->assertNull($brief->agent_id);

        Mail::assertSent(BriefReceivedMailer::class, function (BriefReceivedMailer $mail) {
            $mail->assertHasTo('admin@example.test');

            return str_contains($mail->render(), '/admin/buyers-link?view=buyers&amp;brief=');
        });

        $mine = $this->as($this->admin)->getJson('/api/agent/briefs')->assertOk();
        $this->assertCount(1, $mine->json('data'));

        $all = $this->as($this->admin)->getJson('/api/admin/briefs')->assertOk();
        $this->assertSame('It Admin', $all->json('data.0.agent.full_name'));
        $this->assertSame($this->admin->id, $all->json('data.0.agent.id'));
        $this->assertTrue($all->json('data.0.agent.is_admin'));
    }

    public function test_an_admins_link_stays_up_whatever_their_agent_row_says(): void
    {
        Model::unguard();
        Agent::create(['user_id' => $this->admin->id, 'first_name' => 'IT', 'last_name' => 'ADMIN', 'status' => 'deactivated']);
        Model::reguard();

        $res = $this->as($this->admin)->postJson('/api/agent/brief-link')->assertOk();
        $this->assertSame('it-admin', $res->json('data.slug'));
        $this->assertNotNull(BriefLink::findOrFail($res->json('data.id'))->agent_id, 'the agent row is still the owner\'s face');

        $this->getJson('/api/brief-links/it-admin')->assertOk()->assertJsonPath('data.agent.name', 'It Admin');
    }

    public function test_an_agents_link_made_before_links_had_owners_is_claimed(): void
    {
        $old = $this->link($this->agent, ['user_id' => null]);
        $this->guest()->postJson("/api/brief-links/{$old->code}/briefs", $this->buyerPayload())->assertCreated();
        ClientBrief::query()->update(['user_id' => null]);

        $res = $this->as($this->agentUser)->postJson('/api/agent/brief-link')->assertOk();
        $this->assertSame($old->id, $res->json('data.id'), 'the same link, not a new one');
        $this->assertSame($this->agentUser->id, $old->fresh()->user_id);
        $this->assertSame($this->agentUser->id, ClientBrief::firstOrFail()->user_id);
        $this->assertCount(1, $this->as($this->agentUser)->getJson('/api/agent/briefs')->json('data'));
    }

    // ── the grade and the numbers ─────────────────────────────────────────

    public function test_the_grade_follows_budget_timing_funds_and_readiness(): void
    {
        $g = fn (string $budget, array $p) => Briefs::grade($budget, $p);
        $this->assertSame('priority', $g('3m_5m', ['buy_timeline' => 'asap', 'payment' => 'pagibig', 'loan_status' => 'in_progress', 'readiness' => 'serious']));
        $this->assertSame('qualified', $g('3m_5m', ['buy_timeline' => 'asap', 'payment' => 'pagibig', 'loan_status' => 'not_yet', 'readiness' => 'serious']), 'no funds yet, so not priority');
        $this->assertSame('qualified', $g('1m_2m', ['buy_timeline' => '6_12m', 'payment' => 'cash', 'readiness' => 'info']));
        $this->assertSame('nurture', $g('under_1m', ['buy_timeline' => '1_3m', 'payment' => 'cash', 'readiness' => 'reserve']));
        $this->assertSame('info', $g('8m_15m', ['buy_timeline' => 'exploring', 'payment' => 'cash', 'readiness' => 'exploring']));
    }

    public function test_phone_digits_handle_philippine_numbers(): void
    {
        $this->assertSame('639171234567', Briefs::phoneDigits('+63', '0917 123 4567'));
        $this->assertSame('639171234567', Briefs::phoneDigits('+63', '9171234567'));
        $this->assertSame('639171234567', Briefs::phoneDigits('+63', '+63 917 123 4567'));
        $this->assertSame('639171234567', Briefs::phoneDigits('+63', '63 917 123 4567'));
        $this->assertSame('971501234567', Briefs::phoneDigits('+971', '050 123 4567'));
        $this->assertSame('', Briefs::phoneDigits('+63', ''));
    }
}
