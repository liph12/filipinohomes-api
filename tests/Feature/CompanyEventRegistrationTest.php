<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyGuestToken;
use App\Models\CompanyEventRegistration;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCompanyEventTables;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The public sign-up (POST /events/{slug}/register) and what the dashboard reads back of it: name, email (now required), mobile
 * number (one sign-up each), who invited the person, the days of an event of several days with their seats counted day by day,
 * and the answers to the event's own questions. The form closes once for the whole event, a day after its last day starts
 * (or when it ends, if that is later); a full day refuses while the others still accept.
 *
 * The seat check reads the event under `lockForUpdate`, which is a no-op on SQLite: the lock itself cannot be tested here, only
 * what is counted under it. The route's per-IP throttle (10 a minute) and its guest token are switched off, since they are
 * not what is under test.
 */
class CompanyEventRegistrationTest extends TestCase
{
    use CreatesCompanyEventTables;
    use CreatesExecutiveReportTables;

    private int $admin;

    private int $phones = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        $this->createExecutiveReportTables();
        $this->createCompanyEventTables();
        $this->withoutMiddleware([ThrottleRequests::class, VerifyGuestToken::class]);
        $this->admin = $this->makeUser(self::ADMIN, ['name' => 'Admin']);
    }

    protected function tearDown(): void
    {
        CompanyEventRegistration::flushEventListeners();
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A published event open to sign-ups that starts on 2026-12-05 at 18:00 Manila. */
    private function makeEvent(array $more = []): string
    {
        $slug = $more['slug'] ?? 'open-house';
        DB::table('company_events')->insert($more + [
            'title' => 'Open House', 'slug' => $slug, 'place' => 'Cebu Office', 'starts_at' => '2026-12-05 10:00:00', 'timezone' => 'Asia/Manila',
            'status' => 'active', 'is_public' => 1, 'registration_open' => 1, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $slug;
    }

    private function eventId(string $slug): int
    {
        return (int) DB::table('company_events')->where('slug', $slug)->value('id');
    }

    /** @return array<string, mixed> a sign-up that is valid, with a mobile number of its own */
    private function person(array $more = []): array
    {
        return $more + ['name' => 'Ana Reyes', 'phone' => '0917'.str_pad((string) ++$this->phones, 7, '0', STR_PAD_LEFT), 'email' => 'ana@example.com'];
    }

    private function register(string $slug, array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/events/{$slug}/register", $payload);
    }

    /** @return list<array<string, mixed>> the questions a form asks, as the writer makes them */
    private function ask(string $slug, array $fields): array
    {
        Sanctum::actingAs(User::query()->findOrFail($this->admin));
        $response = $this->patchJson('/api/admin/events/'.$this->eventId($slug), ['registration_fields' => $fields])->assertOk();
        $this->app['auth']->forgetGuards();

        return $response->json('data.registration_fields');
    }

    // ── The form ────────────────────────────────────────────────────────────

    public function test_a_sign_up_needs_a_name_an_email_and_a_mobile_number_and_stores_what_it_is_given(): void
    {
        $slug = $this->makeEvent();

        $this->register($slug, ['name' => 'Ana', 'phone' => '09171234567'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->register($slug, ['name' => 'Ana', 'phone' => '09171234567', 'email' => 'not-an-email'])->assertStatus(422)->assertJsonPath('errors.email.0', 'That email address does not look right.');
        $this->register($slug, ['phone' => '09171234567', 'email' => 'ana@example.com'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->register($slug, ['name' => 'Ana', 'email' => 'ana@example.com'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->register($slug, ['name' => 'Ana', 'phone' => '12345', 'email' => 'ana@example.com'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->assertSame(0, DB::table('company_event_registrations')->count());

        $made = $this->register($slug, ['name' => '  Ana Reyes ', 'phone' => '+63 917 123 4567', 'email' => ' Ana@Example.COM ', 'invited_by' => ' Juan Cruz '])->assertCreated();

        $row = DB::table('company_event_registrations')->sole();
        $this->assertSame(['Ana Reyes', '09171234567', 'ana@example.com', 'Juan Cruz', ''], [$row->name, $row->phone, $row->email, $row->invited_by, $row->address]);
        $this->assertNull($row->notes);
        $this->assertSame([1], json_decode((string) $row->days, true), 'a sign-up always keeps an explicit list of days');
        $this->assertNull($row->answers);
        $made->assertJsonPath('data.registered', 1)->assertJsonPath('data.event', 'Open House')->assertJsonPath('data.spots_left', null);
    }

    public function test_the_deployed_form_that_omits_an_empty_email_is_refused_until_the_site_ships_with_the_new_one(): void
    {
        $slug = $this->makeEvent();

        // What the form before this one sends: an address, no email when it was left blank.
        $this->register($slug, ['name' => 'Ana', 'phone' => '09171234567', 'address' => 'Cebu City'])->assertStatus(422)->assertJsonValidationErrors('email');

        // With an email it still works, and an address that is sent is still kept.
        $this->register($slug, ['name' => 'Ana', 'phone' => '09171234567', 'address' => ' Cebu City ', 'notes' => ' hi ', 'email' => 'ana@example.com'])->assertCreated();
        $row = DB::table('company_event_registrations')->sole();
        $this->assertSame(['Cebu City', 'hi'], [$row->address, $row->notes]);
    }

    public function test_one_mobile_number_signs_up_once_and_a_unique_index_that_wins_a_race_is_the_same_answer(): void
    {
        $slug = $this->makeEvent();
        $this->register($slug, $this->person(['phone' => '0917 123 4567']))->assertCreated();

        $this->register($slug, $this->person(['phone' => '+639171234567']))
            ->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'This mobile number is already registered for this event.')
            ->assertJsonPath('message', 'This mobile number is already registered for this event.');
        $this->assertSame(1, DB::table('company_event_registrations')->count());

        // Two sign-ups with one number at once: the other one gets in between the check and the insert; the unique index refuses
        // ours, and that is a 422 with the same sentence, never a 500.
        $other = $this->makeEvent(['slug' => 'second-house']);
        $id = $this->eventId($other);
        CompanyEventRegistration::creating(function (CompanyEventRegistration $registration) use ($id): void {
            DB::table('company_event_registrations')->insert(['company_event_id' => $id, 'name' => 'First', 'phone' => '09181234567', 'address' => '', 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->register($other, $this->person(['phone' => '09181234567']))
            ->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'This mobile number is already registered for this event.');
        // (The simulated winner shares our transaction on the one SQLite connection, so it is rolled back with it.)
        $this->assertSame(0, DB::table('company_event_registrations')->where('company_event_id', $id)->count(), 'nothing of ours was kept');
    }

    public function test_a_hidden_or_unknown_event_is_not_found_and_registration_switched_off_is_closed(): void
    {
        $hidden = $this->makeEvent(['slug' => 'secret', 'is_public' => 0]);
        $this->register($hidden, $this->person())->assertNotFound();
        $this->register('no-such-event', $this->person())->assertNotFound();

        $closed = $this->makeEvent(['slug' => 'closed-by-hand', 'registration_open' => 0, 'event_days' => 2]);
        $this->register($closed, $this->person())->assertStatus(422)->assertJsonPath('message', 'Registration for this event is closed.')
            ->assertJsonCount(2, 'days')->assertJsonPath('days.0.open', false)->assertJsonPath('days.1.open', false)->assertJsonPath('data.days.0.open', false);
        $this->assertSame(0, DB::table('company_event_registrations')->count());
    }

    public function test_a_form_that_closed_while_the_page_was_open_gets_the_days_back_so_it_can_grey_them(): void
    {
        $slug = $this->makeEvent(['event_days' => 2]);
        $this->getJson("/api/events/{$slug}")->assertJsonPath('data.days.1.open', true);

        // The page was drawn before the close: the sign-up is refused, and the answer is the page as it is now.
        Carbon::setTestNow(Carbon::parse('2026-12-07 18:00', 'Asia/Manila')->utc());
        $this->register($slug, $this->person(['days' => [2]]))->assertStatus(422)->assertJsonPath('message', 'This event has already taken place.')
            ->assertJsonPath('days.1.open', false)->assertJsonPath('data.days.1.open', false)->assertJsonPath('days.1.day', 2);
    }

    public function test_a_day_that_is_not_a_whole_number_of_the_events_days_gets_a_plain_sentence(): void
    {
        $slug = $this->makeEvent(['event_days' => 3]);

        foreach ([[0], [8], ['x'], [1.5], [1, 2, 3, 4, 5, 6, 7, 3]] as $days) {
            $response = $this->register($slug, $this->person(['days' => $days]))->assertStatus(422);
            $this->assertSame('Choose from the days of this event.', collect($response->json('errors'))->flatten()->first(), json_encode($days));
        }
        $this->assertSame(0, DB::table('company_event_registrations')->count());
    }

    /**
     * The first statement inside the sign-up's transaction is the read of the event row that asks for the lock, so the seats
     * that are counted after it are read while this sign-up is the only one being counted. SQLite compiles no lock at all, so
     * what is held here is the order of the statements, not the "for update" itself.
     */
    public function test_the_first_statement_inside_the_sign_up_transaction_is_the_locking_read_of_the_event(): void
    {
        $slug = $this->makeEvent();
        $log = [];
        $this->app['events']->listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$log): void {
            $log[] = 'BEGIN';
        });
        $this->app['events']->listen(\Illuminate\Database\Events\TransactionCommitted::class, function () use (&$log): void {
            $log[] = 'COMMIT';
        });
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$log): void {
            $log[] = $query->sql;
        });

        $this->register($slug, $this->person())->assertCreated();

        $begin = array_search('BEGIN', $log, true);
        $commit = array_search('COMMIT', $log, true);
        $this->assertNotFalse($begin, 'the sign-up is made in a transaction');
        $this->assertGreaterThan($begin, $commit);

        $inside = array_slice($log, $begin + 1, $commit - $begin - 1);
        $this->assertMatchesRegularExpression('/^select .* from "company_events" where .*"slug" = \?/i', $inside[0], 'the event is read first');
        $this->assertStringContainsString('"is_public"', $inside[0]);

        // Nothing is counted or written before that read, and the sign-up is written after the seats are counted.
        $writes = array_keys(array_filter($inside, fn (string $sql): bool => str_starts_with(strtolower($sql), 'insert')));
        $counts = array_keys(array_filter($inside, fn (string $sql): bool => str_contains($sql, 'company_event_registrations') && str_starts_with(strtolower($sql), 'select')));
        $this->assertSame([], array_filter(array_slice($inside, 0, 1), fn (string $sql): bool => str_contains($sql, 'company_event_registrations')));
        $this->assertNotSame([], $writes);
        $this->assertLessThan(min($writes), min($counts), 'the seats are counted before the sign-up is written');
    }

    /**
     * The same for an event an agent made: where it appears is checked from the first read, before the transaction (it reads the
     * setting, the agent and their page), so inside it the locking read of the event is still the first statement and nothing else is read before it.
     */
    public function test_the_first_statement_inside_the_sign_up_transaction_is_the_locking_read_for_an_agents_event_too(): void
    {
        [$agentId, $agentUser] = $this->makeAgent();
        $this->givePage($agentId, 'juan-agent');
        $slug = $this->makeEvent(['slug' => 'agent-fair', 'agent_id' => $agentId, 'placement' => 'own_page', 'created_by' => $agentUser]);
        $log = [];
        $this->app['events']->listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$log): void {
            $log[] = 'BEGIN';
        });
        $this->app['events']->listen(\Illuminate\Database\Events\TransactionCommitted::class, function () use (&$log): void {
            $log[] = 'COMMIT';
        });
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$log): void {
            $log[] = $query->sql;
        });

        $this->register($slug, $this->person())->assertCreated();

        $begin = array_search('BEGIN', $log, true);
        $commit = array_search('COMMIT', $log, true);
        $this->assertNotFalse($begin);
        $this->assertGreaterThan($begin, $commit);

        // Where the event appears was read before the transaction began (the agent and their page are in the part before it).
        $before = implode("\n", array_slice($log, 0, $begin));
        $this->assertStringContainsString('from "agents"', $before);
        $this->assertStringContainsString('from "page_builder"', $before);

        $inside = array_slice($log, $begin + 1, $commit - $begin - 1);
        $this->assertMatchesRegularExpression('/^select .* from "company_events" where .*"slug" = \?/i', $inside[0], 'the event is read first');
        $this->assertStringContainsString('"is_public"', $inside[0]);
        $this->assertSame([], array_filter(array_slice($inside, 0, 1), fn (string $sql): bool => str_contains($sql, 'company_event_registrations') || str_contains($sql, '"agents"') || str_contains($sql, '"settings"') || str_contains($sql, 'page_builder')));

        $writes = array_keys(array_filter($inside, fn (string $sql): bool => str_starts_with(strtolower($sql), 'insert')));
        $counts = array_keys(array_filter($inside, fn (string $sql): bool => str_contains($sql, 'company_event_registrations') && str_starts_with(strtolower($sql), 'select')));
        $this->assertNotSame([], $writes);
        $this->assertLessThan(min($writes), min($counts), 'the seats are counted before the sign-up is written');
    }

    // ── When it closes ──────────────────────────────────────────────────────

    public function test_the_form_closes_a_day_after_the_last_day_starts_not_when_the_event_ends(): void
    {
        // A seminar: 18:00 to 20:00 Manila on Dec 5. It is over at 20:00 but the form stays open for people who join late, until 18:00 on Dec 6.
        $slug = $this->makeEvent(['ends_at' => '2026-12-05 12:00:00']);

        Carbon::setTestNow(Carbon::parse('2026-12-05 21:00', 'Asia/Manila')->utc());
        $this->register($slug, $this->person())->assertCreated();

        Carbon::setTestNow(Carbon::parse('2026-12-06 17:59', 'Asia/Manila')->utc());
        $this->register($slug, $this->person())->assertCreated();
        $this->getJson("/api/events/{$slug}")->assertOk()->assertJsonPath('data.accepting_registrations', true)->assertJsonPath('data.is_past', true);

        Carbon::setTestNow(Carbon::parse('2026-12-06 18:00', 'Asia/Manila')->utc());
        $this->register($slug, $this->person())->assertStatus(422)->assertJsonPath('message', 'This event has already taken place.');
        $this->getJson("/api/events/{$slug}")->assertOk()->assertJsonPath('data.accepting_registrations', false)->assertJsonPath('data.days.0.open', false);
        $this->assertSame(2, DB::table('company_event_registrations')->count());
    }

    public function test_an_event_that_ends_after_the_automatic_close_closes_when_it_ends_and_one_of_several_days_closes_after_its_last_day(): void
    {
        // Ends a week later than its start: open until it ends, not until a day after it starts.
        $long = $this->makeEvent(['slug' => 'long-one', 'ends_at' => '2026-12-12 10:00:00']);
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00', 'Asia/Manila')->utc());
        $this->register($long, $this->person())->assertCreated();
        Carbon::setTestNow(Carbon::parse('2026-12-12 18:01', 'Asia/Manila')->utc());
        $this->register($long, $this->person())->assertStatus(422);

        // Three days from Dec 5: the last day starts Dec 7 at 18:00, so the form is open until Dec 8 at 18:00; a past day stays selectable until then.
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        $three = $this->makeEvent(['slug' => 'three-days', 'event_days' => 3]);
        Carbon::setTestNow(Carbon::parse('2026-12-07 20:00', 'Asia/Manila')->utc());
        $this->register($three, $this->person(['days' => [1]]))->assertCreated();
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:00', 'Asia/Manila')->utc());
        $this->register($three, $this->person(['days' => [3]]))->assertStatus(422);
    }

    // ── Days ────────────────────────────────────────────────────────────────

    public function test_an_event_of_several_days_needs_the_days_chosen_and_an_event_of_one_day_takes_every_day(): void
    {
        $one = $this->makeEvent();
        $this->register($one, $this->person())->assertCreated();
        $this->register($one, $this->person(['days' => [1, 2, 7]]))->assertCreated();
        $this->assertSame([[1], [1]], DB::table('company_event_registrations')->orderBy('id')->pluck('days')->map(fn ($days) => json_decode($days, true))->all());

        $three = $this->makeEvent(['slug' => 'three-days', 'event_days' => 3]);
        $this->register($three, $this->person())->assertStatus(422)->assertJsonPath('errors.days.0', 'Choose the day or days you will attend.');
        $this->register($three, $this->person(['days' => []]))->assertStatus(422)->assertJsonValidationErrors('days');
        $this->register($three, $this->person(['days' => [4]]))->assertStatus(422)->assertJsonPath('errors.days.0', 'Choose from the days of this event.');
        $this->register($three, $this->person(['days' => [0]]))->assertStatus(422)->assertJsonValidationErrors('days.0');
        $this->register($three, $this->person(['days' => ['x']]))->assertStatus(422)->assertJsonValidationErrors('days.0');
        $this->assertSame(2, DB::table('company_event_registrations')->count(), 'none of those was kept');

        $this->register($three, $this->person(['days' => [3, 1, 3]]))->assertCreated();
        $this->assertSame([1, 3], json_decode((string) DB::table('company_event_registrations')->where('company_event_id', $this->eventId($three))->value('days'), true));
    }

    public function test_a_day_that_is_full_refuses_while_another_day_still_accepts_and_the_refusal_carries_the_days(): void
    {
        // Day 1 has 1 seat, day 2 the event's 2, day 3 is unlimited... capacity null, so day 3 has no limit.
        $slug = $this->makeEvent(['event_days' => 3, 'day_seats' => json_encode([1, 2, null]), 'capacity' => null]);

        $first = $this->register($slug, $this->person(['days' => [1, 2]]))->assertCreated();
        $first->assertJsonPath('data.days.0.taken', 1)->assertJsonPath('data.days.0.full', true)->assertJsonPath('data.days.0.left', 0)->assertJsonPath('data.days.0.open', false)
            ->assertJsonPath('data.days.1.taken', 1)->assertJsonPath('data.days.1.left', 1)->assertJsonPath('data.days.1.open', true)
            ->assertJsonPath('data.days.2.seats', null)->assertJsonPath('data.days.2.left', null)->assertJsonPath('data.days.2.open', true)
            ->assertJsonPath('days.0.full', true);

        // Someone who still wants day 1 is told so, and the form can redraw from the days in the answer.
        $refused = $this->register($slug, $this->person(['days' => [1]]))->assertStatus(422);
        $refused->assertJsonPath('message', 'Day 1 is fully booked. Choose another day.')->assertJsonPath('errors.days.0', 'Day 1 is fully booked. Choose another day.')
            ->assertJsonPath('days.0.full', true)->assertJsonPath('days.1.full', false)->assertJsonPath('data.days.0.full', true);
        $this->register($slug, $this->person(['days' => [1, 3]]))->assertStatus(422)->assertJsonPath('errors.days.0', 'Day 1 is fully booked. Choose another day.');
        $this->assertSame(1, DB::table('company_event_registrations')->count());

        // The others accept: day 2 takes its second seat, day 3 has no limit.
        $this->register($slug, $this->person(['days' => [2, 3]]))->assertCreated();
        $this->register($slug, $this->person(['days' => [3]]))->assertCreated();
        $this->register($slug, $this->person(['days' => [2]]))->assertStatus(422)->assertJsonPath('errors.days.0', 'Day 2 is fully booked. Choose another day.');
        $this->register($slug, $this->person(['days' => [1, 2]]))->assertStatus(422)->assertJsonPath('errors.days.0', 'Days 1, 2 are fully booked. Choose other days.');
    }

    public function test_the_event_of_one_day_that_is_full_says_so_with_the_sentence_it_always_had(): void
    {
        $slug = $this->makeEvent(['capacity' => 1]);
        $this->register($slug, $this->person())->assertCreated()->assertJsonPath('data.spots_left', 0);

        $this->register($slug, $this->person())->assertStatus(422)->assertJsonPath('message', 'This event is fully booked.')->assertJsonPath('days.0.full', true);
        $this->getJson("/api/events/{$slug}")->assertJsonPath('data.is_full', true)->assertJsonPath('data.spots_left', 0)->assertJsonPath('data.registered', 1);
    }

    public function test_a_row_from_before_days_existed_counts_for_every_day_of_the_event(): void
    {
        // An event that grew from one day to three after people signed up: the old rows (no days kept) count on each day.
        $slug = $this->makeEvent(['event_days' => 3, 'capacity' => 2]);
        $id = $this->eventId($slug);
        DB::table('company_event_registrations')->insert(['company_event_id' => $id, 'name' => 'Old', 'phone' => '09170000001', 'address' => 'Cebu', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('company_event_registrations')->insert(['company_event_id' => $id, 'name' => 'Chose', 'phone' => '09170000002', 'address' => '', 'days' => json_encode([2]), 'created_at' => now(), 'updated_at' => now()]);

        $this->getJson("/api/events/{$slug}")->assertOk()
            ->assertJsonPath('data.days.0.taken', 1)->assertJsonPath('data.days.1.taken', 2)->assertJsonPath('data.days.1.full', true)->assertJsonPath('data.days.2.taken', 1)
            ->assertJsonPath('data.registered', 2);
    }

    // ── Answers ─────────────────────────────────────────────────────────────

    public function test_the_events_questions_are_answered_and_the_errors_are_under_each_question(): void
    {
        $slug = $this->makeEvent();
        $this->ask($slug, [
            ['label' => 'Company', 'type' => 'text', 'required' => true],
            ['label' => 'T-shirt size', 'type' => 'select', 'options' => ['S', 'M', 'L']],
            ['label' => 'Guests', 'type' => 'number'],
            ['label' => 'Agree', 'type' => 'checkbox', 'required' => true],
        ]);

        $refused = $this->register($slug, $this->person(['answers' => ['t_shirt_size' => 'XL', 'guests' => 'many']]))->assertStatus(422);
        $this->assertSame(['answers.company', 'answers.t_shirt_size', 'answers.guests', 'answers.agree'], array_keys($refused->json('errors')));
        $this->assertSame(0, DB::table('company_event_registrations')->count());

        $this->register($slug, $this->person(['invited_by' => 'Juan', 'answers' => ['company' => ' Acme ', 't_shirt_size' => 'M', 'guests' => '2', 'agree' => true, 'injected' => 'x']]))->assertCreated();
        $row = DB::table('company_event_registrations')->sole();
        $this->assertSame(['company' => 'Acme', 't_shirt_size' => 'M', 'guests' => 2, 'agree' => true], json_decode((string) $row->answers, true));

        // A sign-up that answered nothing optional stores only what it answered.
        $this->register($slug, $this->person(['answers' => ['company' => 'B', 'agree' => 'true']]))->assertCreated();
        $this->assertSame(['company' => 'B', 'agree' => true], json_decode((string) DB::table('company_event_registrations')->orderByDesc('id')->value('answers'), true));
    }

    public function test_an_event_with_no_questions_ignores_answers_sent_anyway(): void
    {
        $slug = $this->makeEvent();

        $this->register($slug, $this->person(['answers' => ['company' => 'Acme']]))->assertCreated();
        $this->assertNull(DB::table('company_event_registrations')->value('answers'));
    }

    // ── What the dashboard reads ────────────────────────────────────────────

    public function test_the_dashboard_reads_the_answers_the_days_and_who_invited_with_the_questions_and_the_retired_ones(): void
    {
        $slug = $this->makeEvent(['event_days' => 2]);
        $this->ask($slug, [['label' => 'Company', 'type' => 'text'], ['label' => 'Shirt', 'type' => 'text']]);
        $this->register($slug, $this->person(['invited_by' => 'Juan', 'days' => [2], 'answers' => ['company' => 'Acme', 'shirt' => 'M']]))->assertCreated();
        $this->register($slug, $this->person(['days' => [1, 2]]))->assertCreated();

        // The shirt question is removed after it was answered: retired, so its answer keeps a name.
        $this->ask($slug, [['key' => 'company', 'label' => 'Employer', 'type' => 'text']]);

        Sanctum::actingAs(User::query()->findOrFail($this->admin));
        $list = $this->getJson('/api/admin/events/'.$this->eventId($slug).'/registrations')->assertOk();

        $this->assertSame(2, $list->json('meta.count'));
        $this->assertSame(['company'], array_column($list->json('meta.fields'), 'key'));
        $this->assertSame('Employer', $list->json('meta.fields.0.label'));
        $this->assertSame([['key' => 'shirt', 'label' => 'Shirt', 'type' => 'text', 'required' => false]], $list->json('meta.retired_fields'));

        $invited = collect($list->json('data'))->firstWhere('invited_by', 'Juan');
        $this->assertSame(['company' => 'Acme', 'shirt' => 'M'], $invited['answers'], 'the answer stays under its own key, whatever the question is called now');
        $this->assertSame([2], $invited['days']);
        $this->assertSame('', $invited['address']);

        // A sign-up with no answers has an empty object, not an empty list, and nobody who invited them is null.
        $this->assertStringContainsString('"answers":{}', $list->getContent());
        $this->assertSame([1, 2], collect($list->json('data'))->firstWhere('invited_by', null)['days']);
    }

    public function test_a_row_from_before_the_new_form_reads_with_its_address_and_no_days(): void
    {
        $slug = $this->makeEvent();
        DB::table('company_event_registrations')->insert(['company_event_id' => $this->eventId($slug), 'name' => 'Old', 'phone' => '09170000001', 'email' => null, 'address' => 'Cebu City', 'notes' => 'Vegetarian', 'created_at' => now(), 'updated_at' => now()]);

        Sanctum::actingAs(User::query()->findOrFail($this->admin));
        $row = $this->getJson('/api/admin/events/'.$this->eventId($slug).'/registrations')->assertOk()->json('data.0');

        $this->assertSame(['Cebu City', 'Vegetarian', null, null, null], [$row['address'], $row['notes'], $row['email'], $row['days'], $row['invited_by']]);
        $this->assertSame([], $row['answers']);
    }

    public function test_the_public_shape_has_the_days_the_questions_and_the_numbers_it_always_had(): void
    {
        $slug = $this->makeEvent(['event_days' => 2, 'day_times' => json_encode([null, '09:30']), 'day_seats' => json_encode([5, 3]), 'capacity' => 4, 'video_url' => 'https://youtu.be/abc']);
        $this->ask($slug, [['label' => 'Company', 'type' => 'text']]);
        $this->register($slug, $this->person(['days' => [2]]))->assertCreated();

        $data = $this->getJson("/api/events/{$slug}")->assertOk()->json('data');

        $this->assertSame(2, $data['event_days']);
        $this->assertSame([null, '09:30'], $data['day_times']);
        $this->assertSame([5, 3], $data['day_seats']);
        $this->assertSame('https://youtu.be/abc', $data['video_url']);
        $this->assertSame([null, null, null], [$data['place_lat'], $data['place_lng'], $data['place_id']]);
        $this->assertSame([['key' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => false]], $data['registration_fields']);
        $this->assertTrue($data['accepting_registrations']);
        $this->assertSame([
            ['day' => 1, 'date' => '2026-12-05', 'starts_at_local' => '2026-12-05T18:00', 'seats' => 5, 'taken' => 0, 'left' => 5, 'full' => false, 'open' => true],
            ['day' => 2, 'date' => '2026-12-06', 'starts_at_local' => '2026-12-06T09:30', 'seats' => 3, 'taken' => 1, 'left' => 2, 'full' => false, 'open' => true],
        ], $data['days']);

        // The numbers a page that does not know days reads: the sign-ups, and the seats left in all.
        $this->assertSame([1, 7, false], [$data['registered'], $data['spots_left'], $data['is_full']]);
        $this->assertSame(4, $data['capacity']);

        // The list has the same shape, and an event that is over is listed after the ones to come.
        $list = $this->getJson('/api/events')->assertOk()->json('data');
        $this->assertSame($data['days'], $list[0]['days']);
    }

    public function test_a_sign_up_never_reaches_the_public_pages(): void
    {
        $slug = $this->makeEvent();
        $this->register($slug, $this->person(['name' => 'Secret Person', 'email' => 'secret@example.com', 'invited_by' => 'Hidden Friend']))->assertCreated();

        foreach (["/api/events/{$slug}", '/api/events'] as $url) {
            $body = $this->getJson($url)->assertOk()->getContent();
            foreach (['Secret Person', 'secret@', '0917', 'Hidden Friend'] as $private) {
                $this->assertStringNotContainsString($private, $body);
            }
        }
    }
}
