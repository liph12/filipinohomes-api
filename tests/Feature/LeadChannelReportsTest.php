<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\LeadChannel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * Inquiry Analytics by channel: the "By channel" breakdown and the channel column and filter of the All Inquiries table.
 * Admin only, with a "not recorded" bucket, and an empty answer (never an error) on a host without the column.
 */
class LeadChannelReportsTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00', 'Asia/Manila'));
        config(['app.guest_api_secret' => 'guest-secret']);
        $this->createExecutiveReportTables();

        // What the analytics base query joins beyond the shared fixture.
        Schema::table('properties', function (Blueprint $t) {
            $t->unsignedBigInteger('geo_city_id')->nullable();
            $t->unsignedBigInteger('geo_barangay_id')->nullable();
        });
        Schema::create('user_info', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('country')->nullable();
            $t->string('state')->nullable();
            $t->string('city')->nullable();
        });
        Schema::table('chats', fn (Blueprint $t) => $t->string('origin_country')->nullable());
        Schema::table('chats', fn (Blueprint $t) => $t->string('origin_region')->nullable());
        Schema::table('chats', fn (Blueprint $t) => $t->string('origin_city')->nullable());
        // MySQL's CONCAT, used when a row names its agent.
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)), -1);

        (require database_path('migrations/2026_12_13_000005_add_lead_channel_to_chats.php'))->up();
        LeadChannel::forget();

        [$this->id['agent'], $this->id['agentU']] = $this->makeAgent();
        $this->id['listing'] = $this->makeListing($this->id['agent']);
        $this->id['admin'] = $this->makeUser(self::ADMIN);

        // Four inquiries on one listing from four clients: two from Google (one of them started on Facebook), one from
        // ChatGPT, one never recorded.
        $this->inquiry('a', ['lead_channel' => 'google', 'lead_first_channel' => 'google']);
        $this->inquiry('b', ['lead_channel' => 'google', 'lead_first_channel' => 'facebook']);
        $this->inquiry('c', ['lead_channel' => 'chatgpt', 'lead_first_channel' => 'chatgpt']);
        $this->inquiry('d', []);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        LeadChannel::forget();
        parent::tearDown();
    }

    private function inquiry(string $key, array $channel): void
    {
        $client = $this->makeUser(self::CLIENT, ['name' => "Client {$key}"]);
        $chat = $this->makeInquiry($this->id['listing'], $client, '2026-12-10 09:00');
        if ($channel !== []) {
            DB::table('chats')->where('id', $chat)->update($channel);
        }
        $this->id[$key] = $chat;
    }

    private function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id[$who]));
    }

    private function fetch(string $path, array $query = []): TestResponse
    {
        return $this->getJson('/api/admin/inquiry-analytics/'.$path.($query ? '?'.http_build_query($query) : ''));
    }

    public function test_the_breakdown_counts_each_channel_and_keeps_not_recorded_apart(): void
    {
        $this->as('admin');
        $json = $this->fetch('channels')->assertOk()->json();

        $rows = collect($json['data'])->keyBy('key');
        // Ranked by the inquiries each channel finished, then by those it started; the unrecorded ones last.
        $this->assertSame(['google', 'chatgpt', 'facebook', 'unknown'], array_column($json['data'], 'key'));
        $this->assertSame(2, $rows['google']['inquiry_count']);
        $this->assertSame('Google', $rows['google']['name']);
        $this->assertSame(1, $rows['chatgpt']['inquiry_count']);
        $this->assertSame('ChatGPT', $rows['chatgpt']['name']);
        $this->assertSame(1, $rows['unknown']['inquiry_count']);
        $this->assertSame('Not recorded', $rows['unknown']['name']);

        // First touch: Facebook started one inquiry that Google finished, and has none of the last arrivals.
        $this->assertSame(1, $rows['google']['first_touch_count']);
        $this->assertSame(1, $rows['facebook']['first_touch_count']);
        $this->assertSame(0, $rows['facebook']['inquiry_count']);

        $this->assertSame(['inquiry_count' => 4, 'recorded' => 3, 'not_recorded' => 1], $json['totals']);
        $this->assertTrue($json['meta']['ready']);
    }

    public function test_the_breakdown_follows_the_date_range(): void
    {
        $this->as('admin');

        $this->assertSame(4, $this->fetch('channels', ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'])->json('totals.inquiry_count'));
        $this->assertSame(0, $this->fetch('channels', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'])->json('totals.inquiry_count'));
    }

    public function test_the_all_inquiries_table_shows_the_channel_and_filters_by_it(): void
    {
        $this->as('admin');

        $all = $this->fetch('inquiries')->assertOk();
        $this->assertSame(4, $all->json('totals.total_inquiries'));
        $byClient = collect($all->json('data'))->keyBy('client_name');
        $this->assertSame('google', $byClient['Client a']['lead_channel']);
        $this->assertSame('Google', $byClient['Client a']['lead_channel_label']);
        $this->assertNull($byClient['Client d']['lead_channel']);
        $this->assertNull($byClient['Client d']['lead_channel_label']);

        $google = $this->fetch('inquiries', ['lead_channel' => 'google'])->assertOk();
        $this->assertEqualsCanonicalizing(['Client a', 'Client b'], array_column($google->json('data'), 'client_name'));
        $this->assertSame(2, $google->json('totals.total_inquiries'));

        $unknown = $this->fetch('inquiries', ['lead_channel' => 'unknown'])->assertOk();
        $this->assertSame(['Client d'], array_column($unknown->json('data'), 'client_name'));

        $this->assertSame([], $this->fetch('inquiries', ['lead_channel' => 'tiktok'])->assertOk()->json('data'));
    }

    public function test_a_channel_filter_must_be_a_plain_key(): void
    {
        $this->as('admin');

        $this->fetch('inquiries', ['lead_channel' => "google' OR 1=1"])->assertStatus(422);
    }

    public function test_only_an_admin_reads_them(): void
    {
        $this->as('agentU');
        $this->fetch('channels')->assertForbidden();
        $this->fetch('inquiries', ['lead_channel' => 'google'])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->fetch('channels')->assertUnauthorized();
    }

    public function test_a_host_without_the_column_answers_empty_and_never_fails(): void
    {
        (require database_path('migrations/2026_12_13_000005_add_lead_channel_to_chats.php'))->down();
        LeadChannel::forget();
        $this->as('admin');

        $channels = $this->fetch('channels')->assertOk();
        $this->assertSame([], $channels->json('data'));
        $this->assertFalse($channels->json('meta.ready'));

        // The table still lists every inquiry, without a channel; a channel filter there matches nothing.
        $all = $this->fetch('inquiries')->assertOk();
        $this->assertSame(4, $all->json('totals.total_inquiries'));
        $this->assertSame([null], array_values(array_unique(array_column($all->json('data'), 'lead_channel'))));
        $this->assertSame(0, $this->fetch('inquiries', ['lead_channel' => 'google'])->assertOk()->json('totals.total_inquiries'));
    }
}
