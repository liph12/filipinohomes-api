<?php

namespace Tests\Feature;

use App\Models\SiteUpdate;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesSiteUpdateTables;
use Tests\TestCase;

/**
 * The admin "Updates" page: writing, publishing and archiving entries, their pictures, and who has seen them.
 * Admin role only; an agent or a secretary is refused on every route.
 */
class SiteUpdatesAdminTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesSiteUpdateTables;

    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.guest_api_secret' => 'guest-secret']);
        $this->createExecutiveReportTables();
        $this->createSiteUpdateTables();
        $this->admin = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
        $this->as($this->admin);
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    private function body(array $more = []): array
    {
        return $more + [
            'title' => 'Mark a listing sold in one tap',
            'summary' => 'Close a listing straight from its card.',
            'what_changed' => 'Each active listing card has a Mark sold button.',
            'where_to_find' => 'My Listings',
            'what_to_do' => 'Nothing. Try it on your next sale.',
            'kind' => 'new',
            'area' => 'listings',
            'audience' => ['agent'],
            'try_path' => '/agent/my-listings',
            'feature_key' => 'mark_sold',
            'internal_notes' => 'api 0a37c2e6; migration 2026_12_13_000001',
        ];
    }

    private function create(array $more = []): int
    {
        return (int) $this->postJson('/api/admin/updates', $this->body($more))->assertCreated()->json('data.id');
    }

    // ── Who may ─────────────────────────────────────────────────────────────

    public function test_only_an_admin_may_use_any_of_it(): void
    {
        $id = $this->makeSiteUpdate();
        [, $agent] = $this->makeAgent();
        $secretary = $this->makeUser(self::SECRETARY);

        foreach ([$agent, $secretary] as $who) {
            $this->as($who);
            $this->getJson('/api/admin/updates')->assertForbidden();
            $this->postJson('/api/admin/updates', $this->body())->assertForbidden();
            $this->putJson("/api/admin/updates/{$id}", $this->body())->assertForbidden();
            $this->postJson("/api/admin/updates/{$id}/publish")->assertForbidden();
            $this->deleteJson("/api/admin/updates/{$id}")->assertForbidden();
            $this->getJson("/api/admin/updates/{$id}/people")->assertForbidden();
            $this->getJson("/api/admin/updates/{$id}/people/export")->assertForbidden();
            $this->postJson("/api/admin/updates/{$id}/images", ['photo' => UploadedFile::fake()->image('a.png')])->assertForbidden();
        }
    }

    // ── Writing ─────────────────────────────────────────────────────────────

    public function test_a_new_entry_is_a_draft_with_a_slug_and_an_edit_keeps_the_slug(): void
    {
        $made = $this->postJson('/api/admin/updates', $this->body(['audience' => ['team_leader', 'agent', 'nonsense-ignored-by-rule']]));
        // An audience the editor does not offer is refused, not silently dropped.
        $made->assertStatus(422);

        $id = $this->create(['audience' => ['team_leader', 'agent']]);
        $row = $this->getJson("/api/admin/updates/{$id}")->assertOk()->json('data');

        $this->assertSame('draft', $row['status']);
        $this->assertNull($row['published_at']);
        $this->assertNull($row['stats'], 'nobody can have seen a draft');
        $this->assertSame('mark-a-listing-sold-in-one-tap', $row['slug']);
        // In the editor's order, whatever order they came in.
        $this->assertSame(['agent', 'team_leader'], $row['audience']);
        $this->assertSame($this->admin, $row['created_by']);

        $this->putJson("/api/admin/updates/{$id}", $this->body(['title' => 'Close a sale in one tap', 'what_to_do' => '  ']))
            ->assertOk()->assertJsonPath('data.slug', 'mark-a-listing-sold-in-one-tap')->assertJsonPath('data.title', 'Close a sale in one tap')
            ->assertJsonPath('data.what_to_do', null);

        // The same title again gets its own slug.
        $second = $this->create();
        $this->assertSame('mark-a-listing-sold-in-one-tap-2', SiteUpdate::query()->findOrFail($second)->slug);
    }

    public function test_try_it_must_be_a_page_inside_the_dashboard(): void
    {
        foreach (['//evil.example', 'https://evil.example/x', '/\\evil', '/agent/../etc', 'javascript:alert(1)', '/client/home', '/agent/my listings'] as $bad) {
            $this->postJson('/api/admin/updates', $this->body(['try_path' => $bad]))->assertStatus(422)->assertJsonValidationErrors('try_path');
        }
        foreach (['/agent/my-listings', '/admin/agents-teams/lr-match', '/secretary/whats-new', '/agent/my-listings?filter=expiring'] as $good) {
            $this->postJson('/api/admin/updates', $this->body(['try_path' => $good]))->assertCreated();
        }
        // None at all is fine.
        $this->postJson('/api/admin/updates', $this->body(['try_path' => null]))->assertCreated()->assertJsonPath('data.try_path', null);
    }

    public function test_the_required_fields_and_limits(): void
    {
        $this->postJson('/api/admin/updates', [])->assertStatus(422)->assertJsonValidationErrors(['title', 'summary', 'kind', 'area', 'audience']);
        $this->postJson('/api/admin/updates', $this->body(['kind' => 'huge']))->assertStatus(422)->assertJsonValidationErrors('kind');
        $this->postJson('/api/admin/updates', $this->body(['area' => 'nowhere']))->assertStatus(422)->assertJsonValidationErrors('area');
        $this->postJson('/api/admin/updates', $this->body(['audience' => []]))->assertStatus(422)->assertJsonValidationErrors('audience');
        $this->postJson('/api/admin/updates', $this->body(['title' => str_repeat('a', 161)]))->assertStatus(422)->assertJsonValidationErrors('title');
        $this->postJson('/api/admin/updates', $this->body(['feature_key' => 'Bad Key!']))->assertStatus(422)->assertJsonValidationErrors('feature_key');
    }

    // ── Publishing ──────────────────────────────────────────────────────────

    public function test_publishing_stamps_the_time_once_and_unpublishing_hides_it(): void
    {
        $id = $this->create();
        [, $agent] = $this->makeAgent();

        $first = $this->postJson("/api/admin/updates/{$id}/publish")->assertOk()->assertJsonPath('data.status', 'published')->json('data.published_at');
        $this->assertNotNull($first);

        $this->as($agent);
        $this->assertSame([$id], array_column($this->getJson('/api/updates')->json('data'), 'id'));

        $this->as($this->admin);
        $this->postJson("/api/admin/updates/{$id}/unpublish")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->as($agent);
        $this->assertSame([], $this->getJson('/api/updates')->json('data'));

        // Published again: the first time stays, so nobody gets it as "new" twice.
        $this->travel(3)->days();
        $this->as($this->admin);
        $this->postJson("/api/admin/updates/{$id}/publish")->assertOk()->assertJsonPath('data.published_at', $first);
    }

    public function test_an_entry_published_for_later_is_not_visible_until_its_time(): void
    {
        $id = $this->create();
        [, $agent] = $this->makeAgent();

        $this->postJson("/api/admin/updates/{$id}/publish", ['published_at' => now()->addDays(2)->toIso8601String()])->assertOk();

        $this->as($agent);
        $this->assertSame([], $this->getJson('/api/updates')->json('data'));
        $this->postJson("/api/updates/{$id}/got-it")->assertStatus(404);

        $this->travel(3)->days();
        $this->assertSame([$id], array_column($this->getJson('/api/updates')->json('data'), 'id'));
    }

    public function test_archiving_takes_it_out_of_the_feed_and_keeps_it_in_the_record(): void
    {
        $id = $this->create();
        $this->postJson("/api/admin/updates/{$id}/publish")->assertOk();
        [, $agent] = $this->makeAgent();

        $this->postJson("/api/admin/updates/{$id}/archive")->assertOk()->assertJsonPath('data.status', 'archived');

        $this->as($agent);
        $this->assertSame([], $this->getJson('/api/updates')->json('data'));
        $this->as($this->admin);
        $this->getJson('/api/admin/updates?status=archived')->assertOk()->assertJsonPath('data.0.id', $id);
    }

    public function test_a_delete_is_soft_and_the_receipts_stay(): void
    {
        $id = $this->create();
        $this->postJson("/api/admin/updates/{$id}/publish")->assertOk();
        [, $agent] = $this->makeAgent();
        $this->makeReceipt($id, $agent);

        $this->deleteJson("/api/admin/updates/{$id}")->assertOk();

        $this->getJson("/api/admin/updates/{$id}")->assertNotFound();
        $this->assertNotNull(DB::table('site_updates')->where('id', $id)->value('deleted_at'));
        $this->assertSame(1, DB::table('site_update_receipts')->count());
        $this->as($agent);
        $this->assertSame([], $this->getJson('/api/updates')->json('data'));
    }

    // ── The list ────────────────────────────────────────────────────────────

    public function test_the_list_filters_by_audience_type_area_status_and_words(): void
    {
        $agents = $this->makeSiteUpdate(['title' => 'Agent thing', 'audience' => ['agent']]);
        $leaders = $this->makeSiteUpdate(['title' => 'Team view', 'audience' => ['team_leader'], 'kind' => 'improved', 'area' => 'agents_teams', 'internal_notes' => 'needs the hourly sync on api2']);
        $secretaries = $this->makeSiteUpdate(['title' => 'Stale count', 'audience' => ['secretary']]);
        $draft = $this->makeSiteUpdate(['title' => 'Unfinished', 'status' => 'draft', 'kind' => 'fixed', 'area' => 'inquiries']);

        $ids = fn (string $query) => array_column($this->getJson('/api/admin/updates'.$query)->assertOk()->json('data'), 'id');

        $this->assertEqualsCanonicalizing([$agents, $leaders, $secretaries, $draft], $ids(''));
        // The draft is written for agents too (the helper's default audience).
        $this->assertEqualsCanonicalizing([$agents, $draft], $ids('?audience=agent'));
        $this->assertSame([$leaders], $ids('?audience=team_leader'));
        $this->assertSame([$secretaries], $ids('?audience=secretary'));
        $this->assertSame([$leaders], $ids('?kind=improved'));
        $this->assertSame([$draft], $ids('?area=inquiries'));
        $this->assertSame([$draft], $ids('?status=draft'));
        $this->assertSame([$leaders], $ids('?q=hourly'));
        $this->assertSame([$leaders], $ids('?q=Team+view'));
        $this->assertSame(['draft' => 1, 'published' => 3], $this->getJson('/api/admin/updates')->json('counts'));
        // Admins are not an audience, and there is no "behind the scenes" type any more.
        $this->getJson('/api/admin/updates?audience=admin')->assertStatus(422);
        $this->getJson('/api/admin/updates?kind=technical')->assertStatus(422);
        $this->postJson('/api/admin/updates', $this->body(['audience' => ['admin']]))->assertStatus(422);
        $this->getJson('/api/admin/updates?audience=clients')->assertStatus(422);
    }

    // ── Who saw it ──────────────────────────────────────────────────────────

    public function test_the_numbers_and_the_lists_are_the_same_people(): void
    {
        [$a1, $u1] = $this->makeAgent([], ['name' => 'Ana', 'email' => 'ana@example.com']);
        [$a2, $u2] = $this->makeAgent([], ['name' => 'Ben', 'email' => 'ben@example.com']);
        [, $u3] = $this->makeAgent([], ['name' => '=HYPERLINK("x")', 'email' => 'cat@example.com']);
        [, $gone] = $this->makeAgent(['status' => 'resigned'], ['name' => 'Left Person']);
        $client = $this->makeUser(self::CLIENT);
        $id = $this->makeSiteUpdate();

        // A receipt from someone who is not in the audience must not move any number.
        $this->makeReceipt($id, $gone, ['acknowledged_at' => now()->toDateTimeString()]);
        $this->makeReceipt($id, $client);
        $this->makeReceipt($id, $u1, ['acknowledged_at' => now()->toDateTimeString(), 'liked_at' => now()->toDateTimeString(), 'tried_at' => now()->toDateTimeString()]);
        $this->makeReceipt($id, $u2);

        $show = $this->getJson("/api/admin/updates/{$id}")->assertOk()->json('data.stats');
        $this->assertSame(['audience' => 3, 'seen' => 2, 'got_it' => 1, 'liked' => 1, 'tried' => 1], $show);

        $people = $this->getJson("/api/admin/updates/{$id}/people")->assertOk();
        $this->assertSame(3, $people->json('meta.total'));
        $this->assertSame($show, $people->json('stats'));
        // Not seen first.
        $this->assertSame('=HYPERLINK("x")', $people->json('data.0.name'));
        $this->assertNull($people->json('data.0.seen_at'));

        $names = fn (string $q) => array_column($this->getJson("/api/admin/updates/{$id}/people{$q}")->json('data'), 'name');
        $this->assertSame(['=HYPERLINK("x")'], $names('?state=not_seen'));
        $this->assertSame(['Ana', 'Ben'], $names('?state=seen'));
        $this->assertSame(['Ana'], $names('?state=got_it'));
        $this->assertSame(['Ana'], $names('?state=liked'));
        $this->assertSame(['Ana'], $names('?state=tried'));
        $this->assertSame(['Ben'], $names('?q=ben%40example'));
        $this->assertNotContains('Left Person', $names(''));

        // A team narrows it to its own members.
        $team = $this->makeTeam('Alpha', [$a1, $a2], $a1);
        $this->assertSame(['Ana', 'Ben'], $names("?team_id={$team}"));
        $this->assertSame([], $names('?team_id=9999'));
    }

    public function test_the_csv_is_the_same_list_and_neutralises_formulas(): void
    {
        [, $u1] = $this->makeAgent([], ['name' => 'Ana', 'email' => 'ana@example.com']);
        $this->makeAgent([], ['name' => '=HYPERLINK("x")', 'email' => 'cat@example.com']);
        $id = $this->makeSiteUpdate();
        $this->makeReceipt($id, $u1);

        $csv = $this->get("/api/admin/updates/{$id}/people/export?state=not_seen")->assertOk()->streamedContent();

        $this->assertStringContainsString('Name,Email,Role,Seen,"Got it","Thumbs up","Tried it"', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('Ana', $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
    }

    public function test_a_draft_still_lists_who_it_would_reach(): void
    {
        $this->makeAgent();
        $this->makeAgent();
        $id = $this->makeSiteUpdate(['status' => 'draft']);

        $this->getJson("/api/admin/updates/{$id}/people")->assertOk()->assertJsonPath('meta.total', 2);
    }

    // ── Pictures ────────────────────────────────────────────────────────────

    public function test_a_picture_is_stored_as_webp_with_a_thumb_and_kept_in_order(): void
    {
        Storage::fake('s3');
        $id = $this->create();

        $first = $this->postJson("/api/admin/updates/{$id}/images", [
            'photo' => UploadedFile::fake()->image('phone.png', 1170, 2532), 'kind' => 'highlight', 'alt' => 'The Mark sold button, outlined', 'caption' => 'Tap Mark sold',
        ])->assertCreated();
        $second = $this->postJson("/api/admin/updates/{$id}/images", [
            'photo' => UploadedFile::fake()->image('desk.png', 3000, 1500), 'kind' => 'before', 'admin_only' => true, 'wide' => true,
        ])->assertCreated();

        $images = $second->json('data.images');
        $this->assertCount(2, $images);
        $this->assertSame([1, 2], DB::table('site_update_images')->orderBy('id')->pluck('sort_order')->map(fn ($n) => (int) $n)->all());

        // The phone picture keeps its width (under the 1440 cap, so it is not shrunk); the desktop one is capped at 2560.
        $this->assertSame(1170, $images[0]['width']);
        $this->assertSame(2560, $images[1]['width']);
        $this->assertTrue($images[1]['admin_only']);
        $this->assertSame('The Mark sold button, outlined', $images[0]['alt']);

        $row = DB::table('site_update_images')->orderBy('id')->first();
        $this->assertStringEndsWith('.webp', $row->image_url);
        $this->assertStringEndsWith('-480.webp', $row->thumb_url);
        Storage::disk('s3')->assertExists($row->s3_key);
        Storage::disk('s3')->assertExists(str_replace('.webp', '-480.webp', $row->s3_key));
        $this->assertSame(2, count(Storage::disk('s3')->allFiles()) / 2);
    }

    public function test_a_tall_screenshot_is_capped_by_width_and_height_not_squeezed_into_a_box(): void
    {
        Storage::fake('s3');
        $id = $this->create();

        $image = $this->postJson("/api/admin/updates/{$id}/images", ['photo' => UploadedFile::fake()->image('tall.png', 1800, 3600)])
            ->assertCreated()->json('data.images.0');

        $this->assertSame(1440, $image['width']);
        $this->assertSame(2880, $image['height']);
    }

    public function test_a_file_that_is_not_a_picture_is_refused(): void
    {
        Storage::fake('s3');
        $id = $this->create();

        $this->postJson("/api/admin/updates/{$id}/images", ['photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])->assertStatus(422);
        $this->postJson("/api/admin/updates/{$id}/images", [])->assertStatus(422);
        $this->assertSame(0, DB::table('site_update_images')->count());
    }

    public function test_pictures_can_be_edited_reordered_and_removed(): void
    {
        $id = $this->makeSiteUpdate();
        $a = $this->makeSiteUpdateImage($id, ['sort_order' => 1, 'alt' => 'First']);
        $b = $this->makeSiteUpdateImage($id, ['sort_order' => 2, 'alt' => 'Second']);

        $this->putJson("/api/admin/updates/images/{$a}", ['alt' => 'The first one', 'admin_only' => true, 'kind' => 'before'])
            ->assertOk()->assertJsonPath('data.images.0.alt', 'The first one')->assertJsonPath('data.images.0.admin_only', true);

        $order = $this->postJson("/api/admin/updates/{$id}/images/reorder", ['ids' => [$b, $a]])->assertOk()->json('data.images');
        $this->assertSame([$b, $a], array_column($order, 'id'));

        $this->deleteJson("/api/admin/updates/images/{$a}")->assertOk();
        $this->assertSame([$b], DB::table('site_update_images')->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->deleteJson("/api/admin/updates/images/{$a}")->assertNotFound();

        // A picture of another entry cannot be moved by this entry's reorder.
        $other = $this->makeSiteUpdate();
        $foreign = $this->makeSiteUpdateImage($other, ['sort_order' => 7]);
        $this->postJson("/api/admin/updates/{$id}/images/reorder", ['ids' => [$foreign, $b]])->assertOk();
        $this->assertSame(7, (int) DB::table('site_update_images')->where('id', $foreign)->value('sort_order'));
    }

    // ── Before the migration ────────────────────────────────────────────────

    public function test_before_the_migration_the_page_says_so_and_writes_are_503(): void
    {
        (require database_path('migrations/2026_12_14_000001_create_site_updates_tables.php'))->down();

        $this->getJson('/api/admin/updates')->assertOk()->assertJsonPath('ready', false)->assertJsonPath('data', []);
        $this->postJson('/api/admin/updates', $this->body())->assertStatus(503);
        $this->postJson('/api/admin/updates/1/publish')->assertStatus(503);
        $this->postJson('/api/admin/updates/1/images', ['photo' => UploadedFile::fake()->image('a.png')])->assertStatus(503);
        $this->getJson('/api/admin/updates/1/people')->assertStatus(503);
    }
}
