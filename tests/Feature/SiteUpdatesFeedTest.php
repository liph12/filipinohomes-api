<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Impersonation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesSiteUpdateTables;
use Tests\TestCase;

/**
 * "What's new", the reader's side: the summary the dashboard loads, the feed, and seen / Got it / thumbs up / Try it.
 *
 * The rules under test: an entry that is a draft, archived, still to come or for another audience is a 404 and is in
 * nobody's feed; an agent's answer carries no internal notes and no admin-only picture; seen is stamped once; an admin
 * signed in as the agent records nothing; before the migration everything answers empty (and writes 503).
 */
class SiteUpdatesFeedTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesSiteUpdateTables;

    private int $agent;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.guest_api_secret' => 'guest-secret']);
        $this->createExecutiveReportTables();
        $this->createSiteUpdateTables();
        [, $this->agent] = $this->makeAgent(['status' => 'active'], ['name' => 'Ana Agent']);
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    private function summary(array $headers = []): TestResponse
    {
        return $this->withHeaders($headers)->getJson('/api/updates/summary');
    }

    private function receipt(int $updateId, int $userId): ?object
    {
        return DB::table('site_update_receipts')->where(['site_update_id' => $updateId, 'user_id' => $userId])->first();
    }

    // ── Summary ─────────────────────────────────────────────────────────────

    public function test_the_summary_counts_unread_and_lists_the_popup_newest_first_capped_at_five(): void
    {
        $this->as($this->agent);

        $ids = [];
        foreach (range(1, 7) as $i) {
            $ids[$i] = $this->makeSiteUpdate(['published_at' => now()->subHours(10 - $i)->toDateTimeString()]);
        }
        $quiet = $this->makeSiteUpdate(['show_popup' => false, 'published_at' => now()->subHours(1)->toDateTimeString()]);

        $json = $this->summary()->assertOk()->json();

        $this->assertTrue($json['ready']);
        $this->assertSame(8, $json['unread']);
        // The quiet one is unread but never a page of the pop-up; the five newest loud ones, newest first.
        $this->assertSame([$ids[7], $ids[6], $ids[5], $ids[4], $ids[3]], array_column($json['popup'], 'id'));
        $this->assertNotContains($quiet, array_column($json['popup'], 'id'));
        $this->assertSame([$quiet, $ids[7], $ids[6]], array_column($json['latest'], 'id'));
    }

    public function test_a_seen_entry_is_no_longer_unread_and_does_not_pop_up_again(): void
    {
        $this->as($this->agent);
        $seen = $this->makeSiteUpdate();
        $fresh = $this->makeSiteUpdate(['published_at' => now()->subMinutes(5)->toDateTimeString()]);
        $this->makeReceipt($seen, $this->agent);

        $json = $this->summary()->assertOk()->json();

        $this->assertSame(1, $json['unread']);
        $this->assertSame([$fresh], array_column($json['popup'], 'id'));
        // It still shows in "latest", marked as seen.
        $row = collect($json['latest'])->firstWhere('id', $seen);
        $this->assertTrue($row['me']['seen']);
    }

    public function test_an_update_older_than_the_account_or_than_ninety_days_is_not_unread(): void
    {
        [, $newcomer] = $this->makeAgent([], ['created_at' => now()->toDateTimeString()]);
        $this->makeSiteUpdate(['published_at' => now()->subDays(3)->toDateTimeString()]);
        $this->makeSiteUpdate(['published_at' => now()->subDays(91)->toDateTimeString()]);

        $this->as($newcomer);
        $this->assertSame(0, $this->summary()->json('unread'));

        // The same two for an agent who was already here: only the recent one counts (the old one is out of the window).
        $this->as($this->agent);
        $this->assertSame(1, $this->summary()->json('unread'));
    }

    public function test_feature_keys_are_the_ones_published_in_the_last_two_weeks(): void
    {
        $this->as($this->agent);
        $this->makeSiteUpdate(['feature_key' => 'mark_sold', 'published_at' => now()->subDays(3)->toDateTimeString()]);
        $this->makeSiteUpdate(['feature_key' => 'old_one', 'published_at' => now()->subDays(20)->toDateTimeString()]);
        $this->makeSiteUpdate(['feature_key' => 'lr_match', 'audience' => ['admin']]);

        $this->assertSame(['mark_sold'], $this->summary()->json('feature_keys'));
    }

    public function test_an_impersonated_session_reads_but_gets_no_popup_and_records_nothing(): void
    {
        $id = $this->makeSiteUpdate();
        // The fixture's token table is trimmed; a real token needs the full one.
        Schema::dropIfExists('personal_access_tokens');
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        $token = User::query()->findOrFail($this->agent)->createToken(Impersonation::tokenName(1))->plainTextToken;
        $this->app['auth']->forgetGuards();

        $json = $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/updates/summary')->assertOk()->json();
        $this->assertSame(1, $json['unread']);
        $this->assertSame([], $json['popup']);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->postJson('/api/updates/seen', ['ids' => [$id]])
            ->assertOk()->assertJsonPath('recorded', false);
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->postJson("/api/updates/{$id}/got-it")->assertOk();

        $this->assertSame(0, DB::table('site_update_receipts')->count());
    }

    public function test_a_client_has_nothing_and_a_blocked_agent_is_refused(): void
    {
        $this->makeSiteUpdate(['audience' => ['agent', 'secretary', 'admin']]);

        $this->as($this->makeUser(self::CLIENT));
        $this->summary()->assertOk()->assertJsonPath('unread', 0)->assertJsonPath('popup', []);
        $this->getJson('/api/updates')->assertOk()->assertJsonPath('data', []);

        [, $blocked] = $this->makeAgent(['status' => 'deactivated']);
        $this->as($blocked);
        $this->summary()->assertStatus(403);
    }

    // ── Who sees what ───────────────────────────────────────────────────────

    public function test_drafts_archived_future_and_admin_entries_are_404_and_in_nobodys_feed(): void
    {
        $visible = $this->makeSiteUpdate();
        $hidden = [
            $this->makeSiteUpdate(['status' => 'draft']),
            $this->makeSiteUpdate(['status' => 'archived', 'published_at' => now()->subDay()->toDateTimeString()]),
            $this->makeSiteUpdate(['published_at' => now()->addDay()->toDateTimeString()]),
            $this->makeSiteUpdate(['audience' => ['admin']]),
            $this->makeSiteUpdate(['audience' => ['secretary']]),
        ];

        $this->as($this->agent);
        $this->assertSame([$visible], array_column($this->getJson('/api/updates')->assertOk()->json('data'), 'id'));

        foreach ($hidden as $id) {
            $this->postJson("/api/updates/{$id}/got-it")->assertStatus(404);
            $this->postJson("/api/updates/{$id}/like")->assertStatus(404);
            $this->postJson("/api/updates/{$id}/tried")->assertStatus(404);
        }
        // "Seen" for hidden ids is silently ignored: no receipt is made for an entry the person cannot see.
        $this->postJson('/api/updates/seen', ['ids' => $hidden])->assertOk()->assertJsonPath('count', 0);
        $this->assertSame(0, DB::table('site_update_receipts')->count());
    }

    public function test_an_agents_answer_has_no_internal_notes_and_no_admin_only_picture(): void
    {
        $id = $this->makeSiteUpdate(['internal_notes' => 'commit abc123, migrate on api2']);
        $public = $this->makeSiteUpdateImage($id, ['alt' => 'Public shot']);
        $secret = $this->makeSiteUpdateImage($id, ['admin_only' => 1, 'kind' => 'before', 'alt' => 'Desktop original']);

        $this->as($this->agent);
        $body = $this->getJson('/api/updates')->assertOk()->getContent();
        $summary = $this->summary()->getContent();

        foreach ([$body, $summary] as $text) {
            $this->assertStringNotContainsString('internal_notes', $text);
            $this->assertStringNotContainsString('commit abc123', $text);
            $this->assertStringNotContainsString('Desktop original', $text);
            $this->assertStringNotContainsString('"audience"', $text);
            $this->assertStringNotContainsString('"status"', $text);
        }
        $images = $this->getJson('/api/updates')->json('data.0.images');
        $this->assertSame([$public], array_column($images, 'id'));
        $this->assertNotContains($secret, array_column($images, 'id'));
    }

    public function test_an_admin_previewing_the_agent_view_sees_the_agent_feed(): void
    {
        $forAgents = $this->makeSiteUpdate();
        $forAdmins = $this->makeSiteUpdate(['audience' => ['admin']]);
        $admin = $this->makeUser(self::ADMIN);

        $this->as($admin);
        // An admin receives no updates of their own (an "admin" audience is not even stored), only the preview.
        $this->assertSame([], $this->getJson('/api/updates')->json('data'));
        $this->assertNotNull($forAdmins);

        $preview = $this->withHeaders(['X-Preview-Role' => 'agent'])->getJson('/api/updates')->json('data');
        $this->assertSame([$forAgents], array_column($preview, 'id'));
    }

    public function test_an_agent_cannot_borrow_the_admin_preview_header(): void
    {
        $this->makeSiteUpdate(['audience' => ['admin']]);

        $this->as($this->agent);
        $this->withHeaders(['X-Preview-Role' => 'admin'])->getJson('/api/updates')->assertOk()->assertJsonPath('data', []);
    }

    // ── The feed ────────────────────────────────────────────────────────────

    public function test_the_feed_puts_pinned_first_pages_and_filters(): void
    {
        $this->as($this->agent);
        $old = $this->makeSiteUpdate(['published_at' => now()->subDays(5)->toDateTimeString(), 'is_pinned' => true]);
        $mid = $this->makeSiteUpdate(['published_at' => now()->subDays(2)->toDateTimeString(), 'area' => 'inquiries', 'kind' => 'fixed']);
        $new = $this->makeSiteUpdate(['published_at' => now()->subHours(2)->toDateTimeString()]);
        $this->makeReceipt($new, $this->agent);

        $this->assertSame([$old, $new, $mid], array_column($this->getJson('/api/updates')->json('data'), 'id'));
        $this->assertSame([$mid], array_column($this->getJson('/api/updates?area=inquiries')->json('data'), 'id'));
        $this->assertSame([$mid], array_column($this->getJson('/api/updates?kind=fixed')->json('data'), 'id'));
        $this->assertSame([$old, $mid], array_column($this->getJson('/api/updates?unread=1')->json('data'), 'id'));

        $page = $this->getJson('/api/updates?per_page=2&page=2')->json();
        $this->assertSame([$mid], array_column($page['data'], 'id'));
        $this->assertSame(3, $page['meta']['total']);
        $this->assertSame(2, $page['meta']['last_page']);

        $this->getJson('/api/updates?area=nonsense')->assertStatus(422);
    }

    // ── What the reader does ────────────────────────────────────────────────

    public function test_seen_is_stamped_once_and_never_moves(): void
    {
        $this->as($this->agent);
        $id = $this->makeSiteUpdate();

        $this->postJson('/api/updates/seen', ['ids' => [$id]])->assertOk()->assertJsonPath('recorded', true)->assertJsonPath('count', 1);
        $first = $this->receipt($id, $this->agent)->seen_at;
        $this->assertNotNull($first);

        $this->travel(2)->hours();
        $this->postJson('/api/updates/seen', ['ids' => [$id]])->assertOk();

        $this->assertSame($first, $this->receipt($id, $this->agent)->seen_at);
        $this->assertSame(1, DB::table('site_update_receipts')->count());
        $this->postJson('/api/updates/seen', ['ids' => []])->assertStatus(422);
    }

    public function test_got_it_also_counts_as_seen_and_the_first_press_stays(): void
    {
        $this->as($this->agent);
        $id = $this->makeSiteUpdate();

        $this->postJson("/api/updates/{$id}/got-it")->assertOk()->assertJsonPath('data.me.got_it', true)->assertJsonPath('data.me.seen', true);
        $first = $this->receipt($id, $this->agent)->acknowledged_at;
        $this->travel(1)->hours();
        $this->postJson("/api/updates/{$id}/got-it")->assertOk();

        $this->assertSame($first, $this->receipt($id, $this->agent)->acknowledged_at);
    }

    public function test_thumbs_up_toggles_and_the_count_is_recounted(): void
    {
        $id = $this->makeSiteUpdate();
        [, $other] = $this->makeAgent();

        $this->as($this->agent);
        $this->postJson("/api/updates/{$id}/like")->assertOk()->assertJsonPath('data.liked', true)->assertJsonPath('data.likes_count', 1);
        $this->as($other);
        $this->postJson("/api/updates/{$id}/like")->assertOk()->assertJsonPath('data.likes_count', 2);
        $this->postJson("/api/updates/{$id}/like")->assertOk()->assertJsonPath('data.liked', false)->assertJsonPath('data.likes_count', 1);

        $this->as($this->agent);
        $row = collect($this->getJson('/api/updates')->json('data'))->firstWhere('id', $id);
        $this->assertSame(1, $row['likes_count']);
        $this->assertTrue($row['me']['liked']);
    }

    public function test_try_it_is_recorded(): void
    {
        $this->as($this->agent);
        $id = $this->makeSiteUpdate(['try_path' => '/agent/my-listings']);

        $this->postJson("/api/updates/{$id}/tried")->assertOk()->assertJsonPath('data.me.tried', true);
        $this->assertNotNull($this->receipt($id, $this->agent)->tried_at);
    }

    // ── Before the migration ────────────────────────────────────────────────

    public function test_before_the_migration_the_dashboard_still_loads_and_writes_say_so(): void
    {
        (require database_path('migrations/2026_12_14_000001_create_site_updates_tables.php'))->down();
        $this->as($this->agent);

        $this->summary()->assertOk()
            ->assertJsonPath('ready', false)->assertJsonPath('unread', 0)
            ->assertJsonPath('popup', [])->assertJsonPath('feature_keys', []);
        $this->getJson('/api/updates')->assertOk()->assertJsonPath('ready', false)->assertJsonPath('data', []);
        $this->postJson('/api/updates/seen', ['ids' => [1]])->assertStatus(503);
        $this->postJson('/api/updates/1/got-it')->assertStatus(503);
        $this->postJson('/api/updates/1/like')->assertStatus(503);
        $this->getJson('/api/updates/1/team')->assertStatus(404);
    }
}
