<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * inquiries:prune-unanswered clears out (soft deletes) listing inquiries sent in September 2026 or earlier that no person on
 * our side ever answered, and leaves every other one alone. It only reports unless --force. Today is 21 December 2026.
 */
class PruneUnansweredInquiriesCommandTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private int $agentU;

    private int $admin;

    private int $client;

    private int $listing;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00', 'Asia/Manila'));
        $this->createExecutiveReportTables();

        [$agent, $this->agentU] = $this->makeAgent(['first_name' => 'Ana', 'last_name' => 'Agent']);
        $this->admin = $this->makeUser(self::ADMIN);
        $this->client = $this->makeUser(self::CLIENT);
        $this->listing = $this->makeListing($agent, ['name' => 'Condo in Cebu IT Park']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An inquiry from a client of its own (one chat for a client and a listing), with that client's first message. */
    private function inquiry(string $sent, array $conversation = [], array $replies = []): int
    {
        $client = $this->makeUser(self::CLIENT);

        return $this->makeInquiry($this->listing, $client, $sent, $conversation, [[$client, $sent, 'Is it still available?'], ...$replies]);
    }

    private function clientOf(int $chatId): int
    {
        return (int) DB::table('chats')->where('id', $chatId)->value('user_id');
    }

    private function gone(int $chatId): bool
    {
        return DB::table('chats')->where('id', $chatId)->value('deleted_at') !== null;
    }

    /** @return list<int> */
    private function goneIds(): array
    {
        return DB::table('chats')->whereNotNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_without_force_it_reports_what_it_would_clear_out_and_changes_nothing(): void
    {
        $this->inquiry('2026-09-12 09:00');
        $this->inquiry('2026-08-03 09:00', ['status' => 'pending']);
        $this->inquiry('2026-09-20 09:00', [], [[$this->agentU, '2026-09-20 11:00', 'Yes, it is.']]);

        $this->artisan('inquiries:prune-unanswered')
            ->expectsOutputToContain('2 listing inquiries sent before 1 Oct 2026')
            ->expectsOutputToContain('Sent between 3 Aug 2026 and 12 Sep 2026.')
            ->expectsOutputToContain('Left alone: 1 that someone answered, 0 where the client wrote again')
            ->expectsOutputToContain('Dry run: nothing was changed.')
            ->assertSuccessful();

        $this->assertSame([], $this->goneIds());
        $this->assertSame(0, DB::table('conversations')->whereNotNull('deleted_at')->count());
    }

    public function test_with_force_it_clears_out_the_old_unanswered_ones_and_nothing_else(): void
    {
        $unanswered = $this->inquiry('2026-09-12 09:00');
        $neverApproved = $this->inquiry('2026-06-01 09:00', ['status' => 'pending']);
        // The assistant's automatic message is not an answer.
        $assistantOnly = $this->inquiry('2026-09-05 09:00', [], [[$this->agentU, '2026-09-05 09:01', 'Thank you, an agent will reply soon.', 'active', true]]);

        $answeredByAgent = $this->inquiry('2026-09-20 09:00', [], [[$this->agentU, '2026-09-20 11:00', 'Yes, it is.']]);
        // Anyone on our side, not only the listing's agent: the thread is a real exchange.
        $answeredByAdmin = $this->inquiry('2026-09-21 09:00', [], [[$this->admin, '2026-09-22 08:00', 'Our office will call you.']]);
        $fromOctober = $this->inquiry('2026-10-02 09:00');
        $directMessage = $this->makeDirectMessage($this->agentU, $this->client, '2026-08-01 09:00', [[$this->client, '2026-08-01 09:00', 'Hi']]);
        $messages = DB::table('messages')->count();

        $this->artisan('inquiries:prune-unanswered --force')
            ->expectsOutputToContain('Cleared out 3 inquiries (3 conversations)')
            ->assertSuccessful();

        $this->assertSame([$unanswered, $neverApproved, $assistantOnly], $this->goneIds());
        foreach ([$answeredByAgent, $answeredByAdmin, $fromOctober, $directMessage] as $kept) {
            $this->assertFalse($this->gone($kept));
        }

        // The chat and its conversations carry one and the same deleted_at; the messages are untouched.
        $stamps = DB::table('chats')->whereNotNull('deleted_at')->pluck('deleted_at')
            ->merge(DB::table('conversations')->whereNotNull('deleted_at')->pluck('deleted_at'))->unique()->values()->all();
        $this->assertSame(['2026-12-21 02:00:00'], $stamps);
        $this->assertSame(3, DB::table('conversations')->whereNotNull('deleted_at')->count());
        $this->assertSame([$unanswered, $neverApproved, $assistantOnly], DB::table('conversations')->whereNotNull('deleted_at')->orderBy('chat_id')->pluck('chat_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame($messages, DB::table('messages')->count());
    }

    public function test_a_client_who_wrote_again_since_is_still_waiting_and_is_left_alone(): void
    {
        // A second message in the same thread, this month.
        $followedUp = $this->inquiry('2026-09-12 09:00');
        $conversation = (int) DB::table('conversations')->where('chat_id', $followedUp)->value('id');
        DB::table('messages')->insert([
            'conversation_id' => $conversation, 'user_id' => $this->clientOf($followedUp), 'body' => 'Any update?',
            'created_at' => $this->utc('2026-12-18 14:00'), 'updated_at' => $this->utc('2026-12-18 14:00'),
        ]);
        // A new inquiry in an old chat (sent again after the first one was rejected).
        $sentAgain = $this->inquiry('2026-08-01 09:00', ['status' => 'rejected']);
        DB::table('conversations')->insert([
            'chat_id' => $sentAgain, 'status' => 'pending',
            'created_at' => $this->utc('2026-12-19 09:00'), 'updated_at' => $this->utc('2026-12-19 09:00'),
        ]);
        $quiet = $this->inquiry('2026-09-13 09:00');

        $this->artisan('inquiries:prune-unanswered --force')
            ->expectsOutputToContain('Left alone: 0 that someone answered, 2 where the client wrote again on or after 1 Oct 2026.')
            ->assertSuccessful();

        $this->assertSame([$quiet], $this->goneIds());
    }

    public function test_september_ends_at_midnight_in_the_philippines_not_in_utc(): void
    {
        $lastOfSeptember = $this->inquiry('2026-09-30 23:30');
        $firstOfOctober = $this->inquiry('2026-10-01 00:30'); // still 30 September in UTC

        $this->artisan('inquiries:prune-unanswered --force')->assertSuccessful();

        $this->assertTrue($this->gone($lastOfSeptember));
        $this->assertFalse($this->gone($firstOfOctober));
    }

    public function test_before_moves_the_cutoff(): void
    {
        $august = $this->inquiry('2026-08-10 09:00');
        $september = $this->inquiry('2026-09-10 09:00');

        $this->artisan('inquiries:prune-unanswered --before=2026-09-01 --force')->assertSuccessful();

        $this->assertSame([$august], $this->goneIds());
        $this->assertFalse($this->gone($september));
    }

    public function test_limit_goes_in_batches_oldest_first_and_a_later_run_finishes(): void
    {
        $first = $this->inquiry('2026-07-01 09:00');
        $second = $this->inquiry('2026-08-01 09:00');
        $third = $this->inquiry('2026-09-01 09:00');

        $this->artisan('inquiries:prune-unanswered --force --limit=2')
            ->expectsOutputToContain('Cleared out 2 inquiries')
            ->expectsOutputToContain('1 still to go.')
            ->assertSuccessful();
        $this->assertSame([$first, $second], $this->goneIds());

        $this->artisan('inquiries:prune-unanswered --force')->expectsOutputToContain('Cleared out 1 inquiry (1 conversation)')->assertSuccessful();
        $this->assertTrue($this->gone($third));

        $this->artisan('inquiries:prune-unanswered --force')->expectsOutputToContain('Nothing to do.')->assertSuccessful();
    }

    public function test_a_day_that_is_not_a_date_or_has_not_begun_is_refused_and_nothing_is_touched(): void
    {
        $this->inquiry('2026-09-12 09:00');

        $this->artisan('inquiries:prune-unanswered --before=october --force')->expectsOutputToContain('YYYY-MM-DD')->assertFailed();
        $this->artisan('inquiries:prune-unanswered --before=2026-02-30 --force')->expectsOutputToContain('YYYY-MM-DD')->assertFailed();
        // Tomorrow: every unanswered inquiry up to this minute would qualify.
        $this->artisan('inquiries:prune-unanswered --before=2026-12-22 --force')->expectsOutputToContain('has not begun yet')->assertFailed();

        $this->assertSame([], $this->goneIds());
    }
}
