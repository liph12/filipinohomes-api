<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCompanyEventTables;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The dashboard's event form (POST/PATCH /admin/events) after it moved onto CompanyEventWriter, the
 * path Claude's event tools share (EventPreparer, EventChangeAction): same required fields, defaults, Manila wall
 * clocks stored as UTC, one link per title, and the end-before-start message.
 */
class CompanyEventDashboardTest extends TestCase
{
    use CreatesCompanyEventTables;
    use CreatesExecutiveReportTables;

    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createExecutiveReportTables();
        $this->createCompanyEventTables();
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

        // An agent makes events once they have a page of their own (AgentEventPlacementTest holds the gate).
        [$agentId, $agentUser] = $this->makeAgent();
        [, $otherUser] = $this->makeAgent();
        $this->givePage($agentId, 'juan-agent');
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

    // ── Days, video, venue pin and the sign-up form's questions ─────────────

    private function basic(array $more = []): array
    {
        return $more + ['title' => 'Summit', 'place' => 'Radisson Blu Cebu', 'starts_at' => '2026-12-05T18:00'];
    }

    public function test_the_form_creates_an_event_of_several_days_with_a_video_a_pin_and_questions(): void
    {
        $made = $this->postJson('/api/admin/events', $this->basic([
            'event_days' => 3, 'day_times' => [null, '09:00', null], 'capacity' => 100, 'day_seats' => [null, 40, 25],
            'video_url' => 'https://youtu.be/abc123', 'place_lat' => 10.3156993, 'place_lng' => 123.8854366, 'place_id' => 'ChIJabc',
            'registration_fields' => [['label' => 'Company', 'type' => 'text', 'required' => true], ['label' => 'Shirt', 'type' => 'select', 'options' => ['S', 'M']]],
        ]))->assertCreated();

        $made->assertJsonPath('data.event_days', 3)->assertJsonPath('data.day_times', [null, '09:00', null])->assertJsonPath('data.day_seats', [null, 40, 25])
            ->assertJsonPath('data.video_url', 'https://youtu.be/abc123')
            ->assertJsonPath('data.place_lat', 10.3156993)->assertJsonPath('data.place_lng', 123.8854366)->assertJsonPath('data.place_id', 'ChIJabc')
            ->assertJsonPath('data.registration_fields.0.key', 'company')->assertJsonPath('data.registration_fields.1.options', ['S', 'M'])
            ->assertJsonPath('data.is_past', false)->assertJsonPath('data.accepting_registrations', true);

        // The days in full: the date and start of each, its own seats or the event's, nothing taken yet.
        $this->assertSame([
            ['day' => 1, 'date' => '2026-12-05', 'starts_at_local' => '2026-12-05T18:00', 'seats' => 100, 'taken' => 0, 'left' => 100, 'full' => false, 'open' => true],
            ['day' => 2, 'date' => '2026-12-06', 'starts_at_local' => '2026-12-06T09:00', 'seats' => 40, 'taken' => 0, 'left' => 40, 'full' => false, 'open' => true],
            ['day' => 3, 'date' => '2026-12-07', 'starts_at_local' => '2026-12-07T18:00', 'seats' => 25, 'taken' => 0, 'left' => 25, 'full' => false, 'open' => true],
        ], $made->json('data.days'));

        $row = DB::table('company_events')->find($made->json('data.id'));
        $this->assertSame([null, '09:00', null], json_decode((string) $row->day_times, true));
        $this->assertNull($row->retired_registration_fields);
    }

    public function test_the_list_the_editor_reads_has_every_new_field_so_a_save_cannot_wipe_them(): void
    {
        $this->postJson('/api/admin/events', $this->basic(['event_days' => 2, 'video_url' => 'https://vimeo.com/123', 'registration_fields' => [['label' => 'Company', 'type' => 'text']]]))->assertCreated();

        $event = $this->getJson('/api/admin/events')->assertOk()->json('data.0');

        foreach (['event_days', 'day_times', 'day_seats', 'video_url', 'place_lat', 'place_lng', 'place_id', 'registration_fields', 'days', 'accepting_registrations', 'is_past', 'registration_count'] as $key) {
            $this->assertArrayHasKey($key, $event);
        }
        $this->assertSame([null, null], $event['day_times']);
        $this->assertSame([null, null], $event['day_seats']);
        $this->assertSame('Company', $event['registration_fields'][0]['label']);
    }

    public function test_an_event_made_before_days_existed_reads_as_one_day_with_the_same_seats(): void
    {
        $id = DB::table('company_events')->insertGetId(['title' => 'Old', 'slug' => 'old', 'place' => 'Cebu', 'starts_at' => '2026-12-05 10:00:00', 'ends_at' => '2026-12-06 04:00:00', 'timezone' => 'Asia/Manila', 'status' => 'active', 'is_public' => 1, 'registration_open' => 1, 'capacity' => 30, 'created_at' => now(), 'updated_at' => now()]);

        $event = collect($this->getJson('/api/admin/events')->assertOk()->json('data'))->firstWhere('id', $id);

        $this->assertSame([1, [null], [null]], [$event['event_days'], $event['day_times'], $event['day_seats']]);
        $this->assertSame(30, $event['days'][0]['seats'], 'an event of one day has the event\'s seats');
        $this->assertSame([], $event['registration_fields']);
        $this->assertNull($event['video_url']);
    }

    public function test_an_event_of_one_day_keeps_no_day_lists_and_the_number_of_days_resizes_them(): void
    {
        $one = $this->postJson('/api/admin/events', $this->basic(['event_days' => 1, 'day_times' => [null, '10:00'], 'day_seats' => [5, 6]]))->assertCreated();
        $row = DB::table('company_events')->find($one->json('data.id'));
        $this->assertSame([1, null, null], [(int) $row->event_days, $row->day_times, $row->day_seats]);

        // Three days, a time and seats for the second: the lists are cut or padded to the days.
        $id = $this->postJson('/api/admin/events', $this->basic(['event_days' => 3, 'day_times' => [null, '10:00', '11:00', '12:00', '13:00'], 'day_seats' => [5]]))->assertCreated()->json('data.id');
        $this->assertSame([null, '10:00', '11:00'], json_decode((string) DB::table('company_events')->find($id)->day_times, true));
        $this->assertSame([5, null, null], json_decode((string) DB::table('company_events')->find($id)->day_seats, true));

        // Only the number of days is sent: what was stored is cut to it, and one day clears them.
        $this->patchJson("/api/admin/events/{$id}", ['event_days' => 2])->assertOk()->assertJsonPath('data.day_times', [null, '10:00'])->assertJsonPath('data.day_seats', [5, null]);
        $this->patchJson("/api/admin/events/{$id}", ['event_days' => 4])->assertOk()->assertJsonPath('data.day_times', [null, '10:00', null, null]);
        $this->patchJson("/api/admin/events/{$id}", ['event_days' => 1])->assertOk()->assertJsonPath('data.event_days', 1)->assertJsonPath('data.day_times', [null]);
        $row = DB::table('company_events')->find($id);
        $this->assertSame([null, null], [$row->day_times, $row->day_seats]);

        // An edit that names none of them leaves them alone.
        $id = $this->postJson('/api/admin/events', $this->basic(['event_days' => 2, 'day_seats' => [null, 9]]))->json('data.id');
        $this->patchJson("/api/admin/events/{$id}", ['title' => 'Renamed'])->assertOk()->assertJsonPath('data.day_seats', [null, 9]);
    }

    public function test_the_rules_of_the_days_are_said_by_day(): void
    {
        $errors = $this->postJson('/api/admin/events', $this->basic(['event_days' => 3, 'day_times' => [null, '25:00', 'nine'], 'day_seats' => [5, 0, 'x']]))->assertStatus(422)->json('errors');

        $this->assertSame('Day 2 needs a time written like 09:30 (24-hour), or nothing for the same time as day 1.', $errors['day_times.1'][0]);
        $this->assertArrayHasKey('day_times.2', $errors);
        $this->assertSame('Day 2 needs at least 1 seat; leave it empty to use the event\'s seats.', $errors['day_seats.1'][0]);
        $this->assertSame('The seats of day 3 must be a whole number, or nothing to use the event\'s seats.', $errors['day_seats.2'][0]);

        $this->postJson('/api/admin/events', $this->basic(['event_days' => 8]))->assertStatus(422)->assertJsonPath('errors.event_days.0', 'An event can run at most 7 days.');
        $this->postJson('/api/admin/events', $this->basic(['event_days' => 0]))->assertStatus(422)->assertJsonPath('errors.event_days.0', 'An event runs at least 1 day.');
        $this->postJson('/api/admin/events', $this->basic(['event_days' => 2, 'day_times' => ['a' => '10:00']]))->assertStatus(422)->assertJsonValidationErrors('day_times');
        $this->assertSame(0, DB::table('company_events')->count());
    }

    public function test_the_end_may_not_be_before_the_start_of_the_last_day(): void
    {
        // Three days from Dec 5 at 18:00: the last day starts Dec 7 at 18:00.
        $this->postJson('/api/admin/events', $this->basic(['event_days' => 3, 'ends_at' => '2026-12-07T17:00']))
            ->assertStatus(422)->assertJsonPath('errors.ends_at.0', 'The end time must not be before the start of the last day (day 3, 2026-12-07 18:00).');
        $this->postJson('/api/admin/events', $this->basic(['event_days' => 3, 'day_times' => [null, null, '20:00'], 'ends_at' => '2026-12-07T19:00']))->assertStatus(422)->assertJsonValidationErrors('ends_at');

        $id = $this->postJson('/api/admin/events', $this->basic(['event_days' => 3, 'ends_at' => '2026-12-07T21:00']))->assertCreated()->json('data.id');

        // The same rule when a later edit moves the days under an end that was fine.
        $this->patchJson("/api/admin/events/{$id}", ['day_times' => [null, null, '22:00']])->assertStatus(422)->assertJsonValidationErrors('ends_at');
        $this->patchJson("/api/admin/events/{$id}", ['event_days' => 5])->assertStatus(422)->assertJsonValidationErrors('ends_at');
        $this->patchJson("/api/admin/events/{$id}", ['event_days' => 2])->assertOk();

        // An overnight event of one day, which used to look like a second day, is still one day.
        $this->postJson('/api/admin/events', $this->basic(['starts_at' => '2026-12-05T18:00', 'ends_at' => '2026-12-06T01:00']))->assertCreated()->assertJsonPath('data.event_days', 1);
    }

    public function test_every_problem_of_a_save_comes_back_at_once(): void
    {
        $errors = $this->postJson('/api/admin/events', $this->basic([
            'event_days' => 2, 'ends_at' => '2026-12-05T20:00', 'place_lat' => 10.3,
            'registration_fields' => [['label' => 'A', 'type' => 'text'], ['label' => 'a', 'type' => 'select'], ['label' => '', 'type' => 'text']],
        ]))->assertStatus(422)->json('errors');

        $this->assertEqualsCanonicalizing(['ends_at', 'place_lat', 'registration_fields.1.label', 'registration_fields.1.options', 'registration_fields.2.label'], array_keys($errors));
        $this->assertSame(0, DB::table('company_events')->count());
    }

    public function test_a_map_pin_is_all_of_it_or_none_and_follows_the_place(): void
    {
        $id = $this->postJson('/api/admin/events', $this->basic(['place_lat' => 10.31, 'place_lng' => 123.89]))->assertCreated()
            ->assertJsonPath('data.place_lat', 10.31)->assertJsonPath('data.place_id', null)->json('data.id');

        // Half of a pin is refused, a place id without a pin is too, and the bounds are the earth's.
        $this->patchJson("/api/admin/events/{$id}", ['place_lat' => 11.0, 'place_lng' => null])->assertStatus(422)->assertJsonValidationErrors('place_lat');
        $this->patchJson("/api/admin/events/{$id}", ['place_lat' => null, 'place_lng' => null, 'place_id' => 'ChIJabc'])->assertStatus(422)->assertJsonValidationErrors('place_id');
        $this->patchJson("/api/admin/events/{$id}", ['place_lat' => 91, 'place_lng' => 123])->assertStatus(422)->assertJsonValidationErrors('place_lat');
        $this->patchJson("/api/admin/events/{$id}", ['place_lat' => 10, 'place_lng' => 181])->assertStatus(422)->assertJsonValidationErrors('place_lng');

        // The editor sends the place on every save: the same text keeps the pin.
        $this->patchJson("/api/admin/events/{$id}", ['place' => 'Radisson Blu Cebu', 'title' => 'Summit 2'])->assertOk()->assertJsonPath('data.place_lat', 10.31);
        $this->patchJson("/api/admin/events/{$id}", ['place' => '  Radisson Blu Cebu  '])->assertOk()->assertJsonPath('data.place_lng', 123.89);

        // A pin sent with a new place is the new place's; a different place without one clears the old.
        $this->patchJson("/api/admin/events/{$id}", ['place' => 'SM Seaside', 'place_lat' => 10.2, 'place_lng' => 123.87, 'place_id' => 'ChIJsm'])->assertOk()
            ->assertJsonPath('data.place_lat', 10.2)->assertJsonPath('data.place_id', 'ChIJsm');
        $this->patchJson("/api/admin/events/{$id}", ['place' => 'Ayala Center Cebu'])->assertOk()
            ->assertJsonPath('data.place_lat', null)->assertJsonPath('data.place_lng', null)->assertJsonPath('data.place_id', null);

        // Pinned again, then removed by sending nulls for all three.
        $this->patchJson("/api/admin/events/{$id}", ['place_lat' => 10.2, 'place_lng' => 123.87, 'place_id' => 'ChIJsm'])->assertOk();
        $this->patchJson("/api/admin/events/{$id}", ['place_lat' => null, 'place_lng' => null, 'place_id' => null])->assertOk()->assertJsonPath('data.place_lat', null)->assertJsonPath('data.place_id', null);
    }

    public function test_any_pin_field_sent_as_null_removes_the_whole_pin_and_new_coordinates_never_keep_the_old_place_id(): void
    {
        $pin = ['place_lat' => 10.2, 'place_lng' => 123.87, 'place_id' => 'ChIJsm'];
        $id = $this->postJson('/api/admin/events', $this->basic($pin))->assertCreated()->json('data.id');
        $pinned = fn (array $send) => $this->patchJson("/api/admin/events/{$id}", $send)->assertOk();

        // Each of the three, alone, as null: no pin at all afterwards (the editor removes a pin by sending all three, others may send one).
        foreach (['place_lat', 'place_lng', 'place_id'] as $key) {
            $pinned($pin);
            $pinned([$key => null])->assertJsonPath('data.place_lat', null)->assertJsonPath('data.place_lng', null)->assertJsonPath('data.place_id', null);
        }
        foreach ([['place_lat' => null, 'place_lng' => null], ['place_lat' => null, 'place_id' => null]] as $send) {
            $pinned($pin);
            $pinned($send)->assertJsonPath('data.place_lat', null)->assertJsonPath('data.place_lng', null)->assertJsonPath('data.place_id', null);
        }
        $row = DB::table('company_events')->find($id);
        $this->assertSame([null, null, null], [$row->place_lat, $row->place_lng, $row->place_id]);

        // Moving the pin by coordinates alone: the old place id marked the old place, so it goes with it.
        $pinned($pin);
        $pinned(['place_lat' => 11.1, 'place_lng' => 124.1])->assertJsonPath('data.place_lat', 11.1)->assertJsonPath('data.place_lng', 124.1)->assertJsonPath('data.place_id', null);
        $pinned($pin);
        $pinned(['place_lat' => 11.5])->assertJsonPath('data.place_lat', 11.5)->assertJsonPath('data.place_lng', 123.87)->assertJsonPath('data.place_id', null);

        // A pin made by coordinates (the map search without a place id) says so with a null id: that is a pin, not a removal.
        $pinned($pin);
        $pinned(['place_lat' => 10.5, 'place_lng' => 123.5, 'place_id' => null])->assertJsonPath('data.place_lat', 10.5)->assertJsonPath('data.place_lng', 123.5)->assertJsonPath('data.place_id', null);

        // A place id alone changes only the id of a pin there is; and without one there is nothing for it to belong to.
        $pinned(['place_id' => 'ChIJother'])->assertJsonPath('data.place_id', 'ChIJother')->assertJsonPath('data.place_lat', 10.5);
        $pinned(['place_id' => null])->assertJsonPath('data.place_lat', null);
        $this->patchJson("/api/admin/events/{$id}", ['place_id' => 'ChIJnone'])->assertStatus(422)->assertJsonValidationErrors('place_id');

        // A latitude with a longitude sent as null contradicts itself; a place id with a removal does too.
        $pinned($pin);
        $this->patchJson("/api/admin/events/{$id}", ['place_lat' => 11.0, 'place_lng' => null])->assertStatus(422)->assertJsonValidationErrors('place_lat');
        $this->patchJson("/api/admin/events/{$id}", ['place_lat' => null, 'place_lng' => null, 'place_id' => 'ChIJx'])->assertStatus(422)->assertJsonValidationErrors('place_id');
        $this->assertSame(10.2, (float) DB::table('company_events')->find($id)->place_lat, 'a refused save changes nothing');

        // An empty box is nothing, never the point 0, 0.
        $pinned(['place_lat' => '', 'place_lng' => ''])->assertJsonPath('data.place_lat', null)->assertJsonPath('data.place_lng', null);
        $pinned($pin);
        $pinned(['place_id' => ''])->assertJsonPath('data.place_lat', null);
    }

    public function test_the_save_the_deployed_dashboard_sends_keeps_the_days_the_video_the_pin_and_the_questions(): void
    {
        $id = $this->postJson('/api/admin/events', $this->basic([
            'event_days' => 3, 'day_times' => [null, '09:00', null], 'capacity' => 100, 'day_seats' => [null, 40, 25], 'ends_at' => '2026-12-07T21:00',
            'description' => 'Three days', 'video_url' => 'https://youtu.be/abc123', 'place_lat' => 10.3156993, 'place_lng' => 123.8854366, 'place_id' => 'ChIJabc',
            'registration_fields' => [['label' => 'Company', 'type' => 'text', 'required' => true], ['label' => 'Shirt', 'type' => 'select', 'options' => ['S', 'M']]],
        ]))->assertCreated()->json('data.id');
        DB::table('company_event_registrations')->insert(['company_event_id' => $id, 'name' => 'Ana', 'phone' => '09170000001', 'address' => '', 'answers' => json_encode(['company' => 'Acme']), 'days' => json_encode([2]), 'created_at' => now(), 'updated_at' => now()]);

        // The editor that is deployed reads the list and posts back only what it knew of: nothing of the new fields.
        $before = collect($this->getJson('/api/admin/events')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->patchJson("/api/admin/events/{$id}", [
            'title' => $before['title'], 'place' => $before['place'], 'starts_at' => $before['starts_at_local'], 'ends_at' => $before['ends_at_local'], 'description' => $before['description'],
            'timezone' => $before['timezone'], 'is_public' => $before['is_public'], 'registration_open' => $before['registration_open'], 'capacity' => $before['capacity'],
        ])->assertOk();

        $after = collect($this->getJson('/api/admin/events')->assertOk()->json('data'))->firstWhere('id', $id);
        foreach (['event_days', 'day_times', 'day_seats', 'video_url', 'place_lat', 'place_lng', 'place_id', 'registration_fields', 'days', 'starts_at_local', 'ends_at_local', 'capacity', 'registration_count'] as $key) {
            $this->assertSame($before[$key], $after[$key], $key.' survived a save that did not name it');
        }
        $this->assertNull(DB::table('company_events')->find($id)->retired_registration_fields);
        $this->assertSame(['company' => 'Acme'], json_decode((string) DB::table('company_event_registrations')->where('company_event_id', $id)->value('answers'), true));
    }

    public function test_a_video_link_must_be_on_a_host_the_player_knows_and_null_removes_it(): void
    {
        foreach (['https://youtube.com.evil.example/watch?v=x', 'https://youtube.com@evil.example/x', 'http://youtu.be/x', 'javascript:alert(1)', 'https://example.com/v.mp4'] as $bad) {
            $this->postJson('/api/admin/events', $this->basic(['video_url' => $bad]))->assertStatus(422)->assertJsonPath('errors.video_url.0', 'The video link must be a public https link from YouTube, Facebook, Instagram, TikTok, Vimeo or Google Drive.');
        }
        $this->assertSame(0, DB::table('company_events')->count());

        $id = $this->postJson('/api/admin/events', $this->basic(['video_url' => ' https://www.tiktok.com/@a/video/1 ']))->assertCreated()->assertJsonPath('data.video_url', 'https://www.tiktok.com/@a/video/1')->json('data.id');
        $this->patchJson("/api/admin/events/{$id}", ['video_url' => null])->assertOk()->assertJsonPath('data.video_url', null);
        $this->patchJson("/api/admin/events/{$id}", ['video_url' => 'https://vimeo.com/1'])->assertOk();
        $this->patchJson("/api/admin/events/{$id}", ['video_url' => ''])->assertOk()->assertJsonPath('data.video_url', null);
    }

    public function test_the_questions_are_replaced_as_a_whole_and_a_removed_one_with_answers_is_retired(): void
    {
        $id = $this->postJson('/api/admin/events', $this->basic(['registration_fields' => [['label' => 'Company', 'type' => 'text'], ['label' => 'Shirt', 'type' => 'text']]]))->json('data.id');
        DB::table('company_event_registrations')->insert(['company_event_id' => $id, 'name' => 'Ana', 'phone' => '09170000001', 'address' => '', 'answers' => json_encode(['company' => 'Acme', 'shirt' => 'M']), 'created_at' => now(), 'updated_at' => now()]);

        // The editor sends the existing ones with their key and a new one without.
        $this->patchJson("/api/admin/events/{$id}", ['registration_fields' => [
            ['key' => 'company', 'label' => 'Employer', 'type' => 'text', 'required' => true],
            ['label' => 'Diet', 'type' => 'select', 'options' => ['None', 'Vegetarian']],
        ]])->assertOk()
            ->assertJsonPath('data.registration_fields.0.key', 'company')->assertJsonPath('data.registration_fields.0.label', 'Employer')
            ->assertJsonPath('data.registration_fields.1.key', 'diet');

        $row = DB::table('company_events')->find($id);
        $this->assertSame(['shirt'], array_column(json_decode((string) $row->retired_registration_fields, true), 'key'), 'it had an answer, so it is retired and not lost');

        // An empty list removes them all; a field that nobody answered is just gone.
        $this->patchJson("/api/admin/events/{$id}", ['registration_fields' => []])->assertOk()->assertJsonPath('data.registration_fields', []);
        $row = DB::table('company_events')->find($id);
        $this->assertNull($row->registration_fields);
        $this->assertSame(['shirt', 'company'], array_column(json_decode((string) $row->retired_registration_fields, true), 'key'));

        // Not sent: not touched.
        $this->patchJson("/api/admin/events/{$id}", ['title' => 'Again'])->assertOk();
        $this->assertCount(2, json_decode((string) DB::table('company_events')->find($id)->retired_registration_fields, true));
    }

    public function test_a_problem_with_a_question_is_under_its_row_and_the_retired_list_cannot_be_written_from_outside(): void
    {
        $id = $this->postJson('/api/admin/events', $this->basic())->json('data.id');

        $errors = $this->patchJson("/api/admin/events/{$id}", [
            'registration_fields' => [['label' => 'Fine', 'type' => 'text'], ['label' => '', 'type' => 'text'], ['label' => 'Pick', 'type' => 'select']],
        ])->assertStatus(422)->json('errors');
        $this->assertSame(['registration_fields.1.label', 'registration_fields.2.options'], array_keys($errors));

        $twentyOne = array_map(fn (int $n): array => ['label' => "Q{$n}", 'type' => 'text'], range(1, 21));
        $this->patchJson("/api/admin/events/{$id}", ['registration_fields' => $twentyOne])->assertStatus(422)->assertJsonValidationErrors('registration_fields');

        // Only the form's own fields are written: not the retired list, nor the link, the state or who made it.
        $before = DB::table('company_events')->find($id);
        $this->patchJson("/api/admin/events/{$id}", ['retired_registration_fields' => [['key' => 'x', 'label' => 'X', 'type' => 'text']], 'slug' => 'taken-over', 'status' => 'deleted', 'created_by' => 999, 'title' => 'T'])->assertOk();
        $after = DB::table('company_events')->find($id);
        $this->assertNull($after->retired_registration_fields);
        $this->assertSame([$before->slug, 'active', $before->created_by], [$after->slug, $after->status, $after->created_by]);
        $this->assertSame('T', $after->title);
    }

    public function test_an_agent_makes_events_with_the_same_days_and_questions(): void
    {
        [$agentId, $agentUser] = $this->makeAgent();
        $this->givePage($agentId, 'juan-agent');
        Sanctum::actingAs(User::query()->findOrFail($agentUser));

        $this->postJson('/api/agent/events', $this->basic(['event_days' => 2, 'registration_fields' => [['label' => 'Company', 'type' => 'text']]]))
            ->assertCreated()->assertJsonPath('data.event_days', 2)->assertJsonPath('data.registration_fields.0.key', 'company');
    }
}
