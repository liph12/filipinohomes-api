<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Reports\Executive\PeopleQueries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The inactive-agents dry run. "Now" is fixed. Agents (all Cebu unless said): a (45 days away, 2 listings), b (35 days, 1 listing),
 * c (never signed in, signed up 100 days ago, 0 listings), d (10 days away: not inactive at 30), e (Davao, 100 days, 3 listings),
 * f (resigned, 100 days: has left, not counted), g (deactivated: already hidden), and a secretary who is not an agent.
 */
class InactiveAgentsPreviewTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const NOW = '2026-11-10 06:00:00';

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        config(['app.guest_api_secret' => 'guest-secret']);
        $this->createExecutiveReportTables();
        Schema::table('agents', fn ($t) => $t->string('mobile_no')->nullable());

        $ago = fn (int $days) => now()->subDays($days)->toDateTimeString();

        [$this->id['a'], $this->id['aU']] = $this->makeAgent(['first_name' => 'Ana', 'last_name' => 'Away'], ['last_online_at' => $ago(45), 'created_at' => $ago(400)]);
        [$this->id['b'], $this->id['bU']] = $this->makeAgent(['first_name' => 'Ben', 'last_name' => 'Back'], ['last_online_at' => $ago(35), 'created_at' => $ago(400)]);
        [$this->id['c'], $this->id['cU']] = $this->makeAgent(['first_name' => 'Cy', 'last_name' => 'Never'], ['last_online_at' => null, 'created_at' => $ago(100)]);
        [$this->id['d'], $this->id['dU']] = $this->makeAgent(['first_name' => 'Dee', 'last_name' => 'Daily'], ['last_online_at' => $ago(10), 'created_at' => $ago(400)]);
        [$this->id['e'], $this->id['eU']] = $this->makeAgent(['region' => 'davao', 'first_name' => 'Eli', 'last_name' => 'East'], ['last_online_at' => $ago(100), 'created_at' => $ago(400)]);
        [$this->id['f'], $this->id['fU']] = $this->makeAgent(['status' => 'resigned', 'first_name' => 'Fay', 'last_name' => 'Left'], ['last_online_at' => $ago(100), 'created_at' => $ago(400)]);
        [$this->id['g'], $this->id['gU']] = $this->makeAgent(['status' => 'deactivated', 'first_name' => 'Gus', 'last_name' => 'Gone'], ['last_online_at' => $ago(100), 'created_at' => $ago(400)]);
        $this->makeAgent([], ['last_online_at' => $ago(200), 'created_at' => $ago(400)], self::SECRETARY);
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);

        foreach (['a' => 2, 'b' => 1, 'e' => 3, 'd' => 4, 'g' => 5] as $agent => $n) {
            for ($i = 0; $i < $n; $i++) {
                $this->makeListing($this->id[$agent]);
            }
        }
        $private = $this->makeListing($this->id['a'], ['visibility' => 'private']); // not public: not counted
        $this->id['aListing'] = (int) DB::table('listings')->where('agent_id', $this->id['a'])->where('visibility', 'public')->value('id');

        // Two inquiries on a's listing (one 10 days ago, one 60 days ago), one on e's (200 days ago: outside 90).
        $this->chat($this->id['aListing'], 10);
        $this->chat($this->id['aListing'], 60);
        $this->chat((int) DB::table('listings')->where('agent_id', $this->id['e'])->value('id'), 200);

        // b holds an open conversation nobody answered; a holds one that was answered.
        $this->conversation('bU', false);
        $this->conversation('aU', true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function chat(int $listing, int $daysAgo): int
    {
        $client = $this->makeUser(self::CLIENT);
        $at = now()->subDays($daysAgo)->toDateTimeString();

        return DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => $listing, 'user_id' => $client, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function conversation(string $agentUser, bool $answered): void
    {
        $chat = $this->chat((int) DB::table('listings')->value('id'), 3);
        $conversation = DB::table('conversations')->insertGetId([
            'chat_id' => $chat, 'status' => 'accepted', 'agent_user_id' => $this->id[$agentUser], 'reviewed_at' => now()->toDateTimeString(),
            'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString(),
        ]);

        if ($answered) {
            DB::table('messages')->insert(['conversation_id' => $conversation, 'user_id' => $this->id[$agentUser], 'body' => 'Hi', 'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()]);
        }
    }

    private function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id[$who]));
    }

    private function preview(array $query = []): TestResponse
    {
        return $this->getJson('/api/admin/inactive-agents/preview?'.http_build_query($query));
    }

    public function test_it_counts_the_agents_listings_pages_and_inquiries_that_would_go_at_thirty_days(): void
    {
        $this->as('admin');
        $s = $this->preview(['days' => 30])->assertOk()->json('summary');

        // a, b, c, e are inactive at 30 days. d is not; f has left; g is already hidden (status); the secretary is not an agent.
        $this->assertSame(4, $s['agents']);
        $this->assertSame(1, $s['never_signed_in']);
        $this->assertSame(3, $s['with_public_listings']);        // a, b, e
        $this->assertSame(1, $s['without_listings']);            // c
        $this->assertSame(6, $s['public_listings']);             // 2 + 1 + 3, not a's private one
        $this->assertSame(4, $s['profile_pages']);
        // Inquiries on their listings: a's at 10 and 3 (twice, the held ones) days ago; the 60-day-old one is only in 90; e's 200-day-old one in neither.
        $this->assertSame(3, $s['inquiries_30d']);
        $this->assertSame(4, $s['inquiries_90d']);
        $this->assertSame(2, $s['open_inquiries']);              // a's answered one and b's unanswered one
        $this->assertSame(1, $s['unanswered_inquiries']);
        $this->assertSame(5, $s['headcount']);                   // a, b, c, d, e are active; f, g are not
        $this->assertSame(15, $s['all_public_listings']);        // a2 b1 d4 e3, and g's 5: a deactivated agent's stay on the website
        $this->assertEquals(40.0, $s['public_listings_percent']);
        $this->assertEquals(80.0, $s['agents_percent']);
    }

    public function test_the_thirty_day_figure_is_the_ai_reports_number(): void
    {
        $this->as('admin');
        $report = app(PeopleQueries::class)->dormantAgents(now(), 30)->count();

        $this->assertSame($report, $this->preview(['days' => 30])->json('summary.agents'));
    }

    public function test_the_thresholds_side_by_side_fall_as_the_days_rise(): void
    {
        $this->as('admin');
        $compare = collect($this->preview(['days' => 30])->json('compare'))->keyBy('days');

        $this->assertSame([14, 30, 45, 60, 90], $compare->keys()->all());
        // 14: a(45) b(35) c(100) e(100) = 4; 45: a is 45 days, not older than 45 -> b out too: c, e = 2; 60/90: c, e.
        $this->assertSame(4, $compare[14]['agents']);
        $this->assertSame(4, $compare[30]['agents']);
        $this->assertSame(2, $compare[45]['agents']);
        $this->assertSame(2, $compare[60]['agents']);
        $this->assertSame(2, $compare[90]['agents']);
        $this->assertSame(3, $compare[60]['public_listings']); // only e's three
    }

    public function test_the_regions_and_the_rows_agree_and_can_be_filtered_and_sorted(): void
    {
        $this->as('admin');
        $r = $this->preview(['days' => 30])->assertOk();

        $regions = collect($r->json('regions'))->keyBy('key');
        $this->assertSame(3, $regions['cebu']['agents']);
        $this->assertSame(1, $regions['davao']['agents']);
        $this->assertSame(3, $regions['davao']['public_listings']);

        // Most listings first by default; a stable order for ties.
        $this->assertSame(['Eli East', 'Ana Away', 'Ben Back', 'Cy Never'], array_column($r->json('rows.data'), 'name'));
        $this->assertSame(4, $r->json('rows.meta.total'));

        $this->assertSame(['Cy Never'], array_column($this->preview(['days' => 30, 'has_listings' => '0'])->json('rows.data'), 'name'));
        $this->assertSame(['Eli East'], array_column($this->preview(['days' => 30, 'region' => 'davao'])->json('rows.data'), 'name'));
        $this->assertSame(['Ben Back'], array_column($this->preview(['days' => 30, 'q' => 'back'])->json('rows.data'), 'name'));
        $this->assertSame(['Cy Never', 'Ben Back', 'Ana Away', 'Eli East'], array_column($this->preview(['days' => 30, 'sort' => 'listings', 'dir' => 'asc'])->json('rows.data'), 'name'));

        $cy = collect($r->json('rows.data'))->firstWhere('name', 'Cy Never');
        $this->assertTrue($cy['never_signed_in']);
        $this->assertNull($cy['last_seen_at']);
        $this->assertArrayNotHasKey('seen_at', $cy);
    }

    public function test_agents_already_hidden_are_reported_apart(): void
    {
        $this->as('admin');

        // g is deactivated: their profile is hidden, their five public listings are not (they stay on the website).
        $this->assertSame(['agents' => 1, 'public_listings' => 0], $this->preview()->json('already_hidden'));
    }

    public function test_it_is_admin_only_and_writes_nothing(): void
    {
        $this->as('aU');
        $this->preview()->assertForbidden();
        $this->getJson('/api/admin/inactive-agents/export')->assertForbidden();

        $before = [DB::table('agents')->pluck('status', 'id')->all(), DB::table('listings')->count(), DB::table('audits')->count()];

        $this->as('admin');
        $this->preview(['days' => 14])->assertOk();
        $this->getJson('/api/admin/inactive-agents/export?days=14')->assertOk();

        $this->assertSame($before, [DB::table('agents')->pluck('status', 'id')->all(), DB::table('listings')->count(), DB::table('audits')->count()]);
    }

    public function test_days_outside_the_range_are_refused(): void
    {
        $this->as('admin');

        $this->preview(['days' => 3])->assertStatus(422);
        $this->preview(['days' => 4000])->assertStatus(422);
        $this->preview(['sort' => 'password'])->assertStatus(422);
    }

    public function test_the_export_is_a_csv_that_cannot_run_as_a_formula(): void
    {
        DB::table('agents')->where('id', $this->id['c'])->update(['first_name' => '=HYPERLINK("x")', 'last_name' => '']);
        $this->as('admin');

        $csv = $this->get('/api/admin/inactive-agents/export?days=30')->assertOk()->streamedContent();

        $this->assertStringContainsString('Agent,Region,Team', $csv);
        $this->assertStringContainsString('Eli East', $csv);
        $this->assertStringNotContainsString('"=HYPERLINK', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }
}
