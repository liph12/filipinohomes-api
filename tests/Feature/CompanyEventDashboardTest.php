<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The dashboard's event form (POST/PATCH /admin/events) after it moved onto CompanyEventWriter, the
 * path Claude's event tools share (EventPreparer, EventChangeAction): same required fields, defaults, Manila wall
 * clocks stored as UTC, one link per title, and the end-before-start message.
 */
class CompanyEventDashboardTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createExecutiveReportTables();
        foreach (['2026_09_07_000001_create_company_events_tables.php', '2026_09_15_000001_add_public_page_and_registrations_to_company_events.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        $this->admin = $this->makeUser(self::ADMIN, ['name' => 'Admin']);
        Sanctum::actingAs(User::query()->findOrFail($this->admin));
    }

    public function test_the_form_creates_an_event_with_its_defaults(): void
    {
        $made = $this->postJson('/api/admin/events', ['title' => 'Year-end Party', 'place' => 'Radisson Blu Cebu', 'starts_at' => '2026-12-19T18:00', 'timezone' => 'Asia/Manila'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'year-end-party')
            ->assertJsonPath('data.starts_at_local', '2026-12-19T18:00');

        $row = DB::table('company_events')->find($made->json('data.id'));
        $this->assertSame('2026-12-19 10:00:00', $row->starts_at);
        $this->assertEquals(1, $row->is_public);
        $this->assertEquals(1, $row->registration_open);
        $this->assertSame($this->admin, (int) $row->created_by);

        $this->postJson('/api/admin/events', ['title' => 'Year-end Party', 'place' => 'X', 'starts_at' => '2026-12-20T18:00'])
            ->assertCreated()->assertJsonPath('data.slug', 'year-end-party-2');
    }

    public function test_the_form_refuses_what_it_always_refused(): void
    {
        $this->postJson('/api/admin/events', ['place' => 'Cebu', 'starts_at' => '2026-12-05T18:00'])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->postJson('/api/admin/events', ['title' => 'A', 'place' => 'Cebu', 'starts_at' => '2026-12-05T18:00', 'ends_at' => '2026-12-05T17:00'])
            ->assertStatus(422)->assertJsonPath('message', 'The end time must be after the start time.');
        $this->assertSame(0, DB::table('company_events')->count());
    }

    public function test_an_edit_changes_only_what_it_is_given(): void
    {
        $id = $this->postJson('/api/admin/events', ['title' => 'Open House', 'place' => 'Cebu Office', 'starts_at' => '2026-12-05T18:00'])->json('data.id');

        $this->patchJson("/api/admin/events/{$id}", ['place' => 'Mandaue Office', 'registration_open' => false])
            ->assertOk()
            ->assertJsonPath('data.place', 'Mandaue Office')
            ->assertJsonPath('data.title', 'Open House')
            ->assertJsonPath('data.registration_open', false)
            ->assertJsonPath('data.starts_at_local', '2026-12-05T18:00');
    }

    public function test_an_event_has_one_photo_and_a_new_one_replaces_it(): void
    {
        Storage::fake('s3');
        $id = $this->postJson('/api/admin/events', ['title' => 'Open House', 'place' => 'Cebu', 'starts_at' => '2026-12-05T18:00'])->json('data.id');

        $first = $this->postJson('/api/admin/events/photos', ['event_id' => $id, 'photo' => UploadedFile::fake()->image('a.jpg', 800, 600)])->assertCreated()->json('data.id');
        $second = $this->postJson('/api/admin/events/photos', ['event_id' => $id, 'photo' => UploadedFile::fake()->image('b.jpg', 800, 600)])->assertCreated()->json('data.id');

        $live = DB::table('company_event_photos')->where('company_event_id', $id)->where('status', 'active')->pluck('id')->all();
        $this->assertSame([(int) $second], array_map('intval', $live), 'only the new one is the event\'s photo');
        $this->assertSame('deleted', DB::table('company_event_photos')->where('id', $first)->value('status'), 'the old one is hidden, not erased');
        $this->assertCount(1, $this->getJson('/api/admin/events')->json('data.0.photos'));
    }

    public function test_an_agent_manages_their_own_events_in_their_dashboard_and_nobody_elses(): void
    {
        $adminEvent = $this->postJson('/api/admin/events', ['title' => 'Company Summit', 'place' => 'Manila', 'starts_at' => '2026-12-10T09:00'])->json('data.id');

        [, $agentUser] = $this->makeAgent();
        [, $otherUser] = $this->makeAgent();
        Sanctum::actingAs(User::query()->findOrFail($agentUser));

        // The same form, the same defaults: live on the public site, theirs.
        $mine = $this->postJson('/api/agent/events', ['title' => 'Open House', 'place' => 'Mandaue', 'starts_at' => '2026-12-13T09:00'])
            ->assertCreated()->assertJsonPath('data.is_public', true)->json('data.id');
        $this->assertSame($agentUser, (int) DB::table('company_events')->where('id', $mine)->value('created_by'));

        // Their list is their own; they edit and read sign-ups of their own only.
        $this->getJson('/api/agent/events')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine);
        $this->patchJson("/api/agent/events/{$mine}", ['place' => 'Mandaue City'])->assertOk()->assertJsonPath('data.place', 'Mandaue City');
        $this->getJson("/api/agent/events/{$mine}/registrations")->assertOk();
        $this->patchJson("/api/agent/events/{$adminEvent}", ['title' => 'Hijacked'])->assertNotFound();
        $this->getJson("/api/agent/events/{$adminEvent}/registrations")->assertNotFound();
        $this->assertSame('Company Summit', DB::table('company_events')->where('id', $adminEvent)->value('title'));

        // The admin routes, deleting included, stay admin-only.
        $this->getJson('/api/admin/events')->assertForbidden();
        $this->deleteJson("/api/admin/events/{$mine}")->assertForbidden();

        // Another agent cannot reach it.
        Sanctum::actingAs(User::query()->findOrFail($otherUser));
        $this->getJson('/api/agent/events')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson("/api/agent/events/{$mine}", ['title' => 'Mine now'])->assertNotFound();

        // An admin sees and edits every event.
        Sanctum::actingAs(User::query()->findOrFail($this->admin));
        $this->getJson('/api/admin/events')->assertOk()->assertJsonCount(2, 'data');
        $this->patchJson("/api/admin/events/{$mine}", ['capacity' => 40])->assertOk();
    }
}
