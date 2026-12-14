<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ExpoPushService;
use App\Services\Reports\Executive\MetricEngine;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\Executive\SoldClaims\SoldClaimReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesListingChangeFixtures;
use Tests\TestCase;

/**
 * My Listings' question "You replied 'sold na' on this listing. Is it sold?": which listings an agent is asked about
 * (GET /api/my-listings/sold-claims), the "Still available" answer (POST /api/listings/{listing}/sold-claims/dismiss),
 * and what an answer changes for the people who read the claims (the AI Report's count and list).
 *
 * Today is Nov 10, 2026, 2 PM in Manila. Maria and Pedro are agents; the claims are rows of listing_sold_claims as
 * the hourly scan writes them, each on a real reply in a real chat.
 */
class MySoldClaimsTest extends TestCase
{
    use CreatesListingChangeFixtures;

    /** @var array<string, int> */
    private array $id = [];

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->now = Carbon::parse('2026-11-10 14:00', 'Asia/Manila');
        Carbon::setTestNow($this->now);
        $this->createListingChangeFixtures();
        $this->mock(ExpoPushService::class)->shouldReceive('notify')->andReturnNull();

        [$this->id['maria'], $this->id['maria_user']] = $this->makeAgent(['first_name' => 'Maria', 'last_name' => 'Santos'], ['name' => 'Maria Santos']);
        [$this->id['pedro'], $this->id['pedro_user']] = $this->makeAgent(['first_name' => 'Pedro', 'last_name' => 'Reyes'], ['name' => 'Pedro Reyes']);
        $this->id['boss'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The answer's two columns, as a server has them once its migration is run. */
    private function withAnswers(): void
    {
        (require database_path('migrations/2026_12_13_000002_add_dismissal_to_listing_sold_claims.php'))->up();
    }

    private function listing(string $owner, string $name, array $o = []): int
    {
        return $this->makeListing($this->id[$owner], ['name' => $name] + $o);
    }

    /**
     * One reply that says the listing is gone, in its own chat, and the claim row the scan would have written for it.
     * Options: tier, body, message_status, phrase.
     *
     * @return int the claim's id
     */
    private function claim(int $listing, int $speaker, string $saidManila, array $o = []): int
    {
        $client = $this->makeUser(self::CLIENT);
        $body = $o['body'] ?? 'Sorry po, sold na po ang unit.';
        $owner = (int) DB::table('agents')->where('id', DB::table('listings')->where('id', $listing)->value('agent_id'))->value('user_id');

        $chat = $this->makeInquiry($listing, $client, $saidManila, ['agent_user_id' => $owner], [
            [$client, $saidManila, 'Available pa po ba?'],
            [$speaker, $saidManila, $body, $o['message_status'] ?? 'active'],
        ]);
        $message = DB::table('messages')->where('user_id', $speaker)->orderByDesc('id')->first();

        return (int) DB::table('listing_sold_claims')->insertGetId([
            'message_id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'chat_id' => $chat,
            'listing_id' => $listing,
            'speaker_user_id' => $speaker,
            'speaker_role' => 'agent',
            'client_user_id' => $client,
            'tier' => $o['tier'] ?? 'strong',
            'phrase' => $o['phrase'] ?? 'sold na',
            'snippet' => $body,
            'said_at' => $this->utc($saidManila),
            'matcher_version' => 1,
            'checked_at' => $this->utc($saidManila),
            'created_at' => $this->utc($saidManila),
            'updated_at' => $this->utc($saidManila),
        ]);
    }

    private function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id[$who]));
    }

    private function asked(): TestResponse
    {
        return $this->getJson('/api/my-listings/sold-claims');
    }

    /** @return list<int> the listings asked about, in order */
    private function askedIds(): array
    {
        return array_column($this->asked()->assertOk()->json('data'), 'listing_id');
    }

    private function stillAvailable(int $listing): TestResponse
    {
        return $this->postJson("/api/listings/{$listing}/sold-claims/dismiss");
    }

    // ── Which listings are asked about ──────────────────────────────────────

    public function test_an_agent_is_asked_only_about_their_own_recent_sold_replies_on_listings_still_active(): void
    {
        $this->withAnswers();

        $mine = $this->listing('maria', 'Lahug Townhouse');
        $this->claim($mine, $this->id['maria_user'], '2026-11-07 09:30');

        // Each of these is NOT a question for Maria.
        $answeredForHer = $this->listing('maria', 'Answered by the boss');
        $this->claim($answeredForHer, $this->id['boss'], '2026-11-07 10:00');           // somebody else's words
        $reserved = $this->listing('maria', 'Reserved only');
        $this->claim($reserved, $this->id['maria_user'], '2026-11-07 10:00', ['tier' => 'medium', 'phrase' => 'reserved na']);
        $weak = $this->listing('maria', 'A weak match');
        $this->claim($weak, $this->id['maria_user'], '2026-11-07 10:00', ['tier' => 'weak']);
        $old = $this->listing('maria', 'Said long ago');
        $this->claim($old, $this->id['maria_user'], '2026-10-01 10:00');                // more than 30 days ago
        $sold = $this->listing('maria', 'Already marked sold', ['status' => 'sold']);
        $this->claim($sold, $this->id['maria_user'], '2026-11-07 10:00');
        $tookBack = $this->listing('maria', 'Reply taken back');
        $this->claim($tookBack, $this->id['maria_user'], '2026-11-07 10:00', ['message_status' => 'unsent']);
        $chatGone = $this->listing('maria', 'Chat deleted');
        $gone = $this->claim($chatGone, $this->id['maria_user'], '2026-11-07 10:00');
        DB::table('chats')->where('id', DB::table('listing_sold_claims')->where('id', $gone)->value('chat_id'))->update(['deleted_at' => now()]);
        $deleted = $this->listing('maria', 'Listing deleted');
        $this->claim($deleted, $this->id['maria_user'], '2026-11-07 10:00');
        DB::table('listings')->where('id', $deleted)->update(['deleted_at' => now()]);
        $pedros = $this->listing('pedro', 'Pedro\'s condo');
        $this->claim($pedros, $this->id['pedro_user'], '2026-11-08 10:00');
        // Her own words on somebody else's listing (a team leader answering): it is not hers to mark.
        $this->claim($pedros, $this->id['maria_user'], '2026-11-08 11:00');

        $this->as('maria_user');
        $response = $this->asked()->assertOk();

        $this->assertSame([$mine], array_column($response->json('data'), 'listing_id'));
        $response->assertJsonPath('data.0.name', 'Lahug Townhouse')
            ->assertJsonPath('data.0.phrase', 'sold na')
            ->assertJsonPath('data.0.snippet', 'Sorry po, sold na po ang unit.')
            ->assertJsonPath('data.0.category', 'For Sale');
        $this->assertSame('2026-11-07T01:30:00+00:00', $response->json('data.0.said_at'));
        $this->assertSame(['listing_id', 'name', 'code', 'slug', 'photo', 'category', 'phrase', 'snippet', 'said_at', 'chat_id', 'message_id'], array_keys($response->json('data.0')));

        $this->as('pedro_user');
        $this->assertSame([$pedros], $this->askedIds());

        // Somebody with no listings of their own is asked nothing; a visitor is turned away.
        $this->as('boss');
        $this->assertSame([], $this->askedIds());
        $this->app['auth']->forgetGuards();
        $this->asked()->assertUnauthorized();
    }

    public function test_a_listing_is_asked_about_once_with_its_newest_reply_and_five_listings_at_most(): void
    {
        $this->withAnswers();

        $twice = $this->listing('maria', 'Said twice');
        $this->claim($twice, $this->id['maria_user'], '2026-11-03 09:00', ['body' => 'Sold na po.']);
        $this->claim($twice, $this->id['maria_user'], '2026-11-09 09:00', ['body' => 'Nahalin na po ito.', 'phrase' => 'na-halin']);

        $others = [];
        foreach (range(1, 6) as $n) {
            $others[$n] = $this->listing('maria', "Listing {$n}");
            $this->claim($others[$n], $this->id['maria_user'], "2026-11-0{$n} 12:00");
        }

        $this->as('maria_user');
        $data = $this->asked()->assertOk()->json('data');

        // Newest reply first: "Said twice" (Nov 9), then Nov 6, 5, 4, 3. The two oldest wait their turn.
        $this->assertSame([$twice, $others[6], $others[5], $others[4], $others[3]], array_column($data, 'listing_id'));
        $this->assertSame('Nahalin na po ito.', $data[0]['snippet']);
        $this->assertSame('na-halin', $data[0]['phrase']);
    }

    // ── The two answers ─────────────────────────────────────────────────────

    public function test_still_available_stamps_the_listings_claims_and_only_a_later_reply_asks_again(): void
    {
        $this->withAnswers();
        $listing = $this->listing('maria', 'Lahug Townhouse');
        $first = $this->claim($listing, $this->id['maria_user'], '2026-11-05 09:00');
        $second = $this->claim($listing, $this->id['boss'], '2026-11-06 09:00');   // the boss said so too
        $other = $this->listing('maria', 'Another one');
        $untouched = $this->claim($other, $this->id['maria_user'], '2026-11-04 09:00');

        $this->as('maria_user');
        $this->assertSame([$listing, $other], $this->askedIds());

        $this->stillAvailable($listing)->assertOk()->assertJsonPath('dismissed', 2);

        foreach ([$first, $second] as $id) {
            $row = DB::table('listing_sold_claims')->find($id);
            $this->assertSame($this->now->copy()->utc()->format('Y-m-d H:i:s'), $row->dismissed_at);
            $this->assertSame($this->id['maria_user'], (int) $row->dismissed_by);
        }
        $this->assertNull(DB::table('listing_sold_claims')->find($untouched)->dismissed_at, 'another listing\'s claim is not answered');
        $this->assertSame([$other], $this->askedIds());

        // Answering again changes nothing: the first answer and its time stand.
        Carbon::setTestNow($this->now->copy()->addHour());
        $this->stillAvailable($listing)->assertOk()->assertJsonPath('dismissed', 0);
        $this->assertSame($this->now->copy()->utc()->format('Y-m-d H:i:s'), DB::table('listing_sold_claims')->find($first)->dismissed_at);

        // She says it is sold AGAIN the next day: that is a new claim, and a new question.
        Carbon::setTestNow($this->now->copy()->addDays(2));
        $this->claim($listing, $this->id['maria_user'], '2026-11-11 16:00');
        $this->assertSame([$listing, $other], $this->askedIds());
    }

    public function test_marking_it_sold_ends_the_question_without_an_answer(): void
    {
        $this->withAnswers();
        $listing = $this->listing('maria', 'Lahug Townhouse');
        $claim = $this->claim($listing, $this->id['maria_user'], '2026-11-05 09:00');
        $this->as('maria_user');

        $this->patchJson("/api/listings/{$listing}/status", ['status' => 'sold'])->assertOk();

        $this->assertSame([], $this->askedIds());
        $this->assertNull(DB::table('listing_sold_claims')->find($claim)->dismissed_at);
    }

    public function test_only_the_listings_agent_or_an_admin_may_answer(): void
    {
        $this->withAnswers();
        $listing = $this->listing('maria', 'Lahug Townhouse');
        $claim = $this->claim($listing, $this->id['maria_user'], '2026-11-05 09:00');

        $this->as('pedro_user');
        $this->stillAvailable($listing)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->stillAvailable($listing)->assertUnauthorized();
        $this->assertNull(DB::table('listing_sold_claims')->find($claim)->dismissed_at);

        $this->as('boss');
        $this->stillAvailable($listing)->assertOk()->assertJsonPath('dismissed', 1);
        $this->assertSame($this->id['boss'], (int) DB::table('listing_sold_claims')->find($claim)->dismissed_by);

        $this->stillAvailable(999_999)->assertNotFound();
    }

    // ── What an answer changes for the reports ──────────────────────────────

    public function test_an_answered_claim_leaves_the_reports_count_and_is_listed_as_answered_instead(): void
    {
        $this->withAnswers();
        $range = ReportRange::resolve('2026-11-01', '2026-11-10');
        $value = fn (string $key): int => (int) app(MetricEngine::class)->value($key, $range, $this->now);
        $page = fn (): array => app(SoldClaimReport::class)->page($range, $this->now, 'strong', []);

        $listing = $this->listing('maria', 'Lahug Townhouse');
        $this->claim($listing, $this->id['maria_user'], '2026-11-05 09:00');
        $other = $this->listing('pedro', 'Pedro\'s condo');
        $this->claim($other, $this->id['pedro_user'], '2026-11-06 09:00');
        // A lead that still came in after Maria said sold.
        $this->makeInquiry($listing, $this->makeUser(self::CLIENT), '2026-11-08 10:00');

        $this->assertSame(2, $value('claims.sold_unmarked'));
        $this->assertSame(1, $value('claims.inquiries_after'));
        $this->assertSame(['total' => 0, 'rows' => []], $page()['answered']);

        $this->as('maria_user');
        $this->stillAvailable($listing)->assertOk();

        $this->assertSame(1, $value('claims.sold_unmarked'), 'the answered listing is no longer "said sold, still listed"');
        $this->assertSame(0, $value('claims.inquiries_after'), 'and its leads are no longer leads after "sold"');

        $report = $page();
        $this->assertSame(1, $report['meta']['total']);
        $this->assertSame([$other], array_map(fn (array $row): int => $row['listing']['id'], $report['rows']));
        // It has not vanished: the page says what was said and who answered.
        $this->assertSame(1, $report['answered']['total']);
        $this->assertSame($listing, $report['answered']['rows'][0]['listing']['id']);
        $this->assertSame('Maria Santos', $report['answered']['rows'][0]['answered_by']);
        $this->assertSame('Sorry po, sold na po ang unit.', $report['answered']['rows'][0]['claim']['snippet']);
        $this->assertSame($this->now->toIso8601String(), $report['answered']['rows'][0]['answered_at']);

        // Said sold again after the answer: it counts again, and it is in the list above, not among the answered.
        $this->claim($listing, $this->id['maria_user'], '2026-11-09 09:00');
        $this->assertSame(2, $value('claims.sold_unmarked'));
        $this->assertSame(0, $value('claims.inquiries_after'), 'the lead of Nov 8 came before the claim still standing');
        $this->assertSame(['total' => 0, 'rows' => []], $page()['answered']);
    }

    public function test_the_answers_migration_can_be_run_twice_and_undone(): void
    {
        $migration = require database_path('migrations/2026_12_13_000002_add_dismissal_to_listing_sold_claims.php');

        $migration->up();
        $migration->up(); // guarded: a second run changes nothing
        $this->assertTrue(Schema::hasColumn('listing_sold_claims', 'dismissed_at'));
        $this->assertTrue(Schema::hasColumn('listing_sold_claims', 'dismissed_by'));

        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('listing_sold_claims', 'dismissed_at'));
        $this->assertFalse(Schema::hasColumn('listing_sold_claims', 'dismissed_by'));
    }

    // ── Before the migration is run ─────────────────────────────────────────

    public function test_before_the_answers_columns_exist_every_claim_is_still_a_question_and_an_answer_is_not_taken(): void
    {
        // No withAnswers(): listing_sold_claims is as its first migration made it.
        $listing = $this->listing('maria', 'Lahug Townhouse');
        $this->claim($listing, $this->id['maria_user'], '2026-11-05 09:00');
        $this->as('maria_user');

        $this->assertSame([$listing], $this->askedIds());
        $this->stillAvailable($listing)->assertStatus(503)->assertJsonPath('message', 'This is not ready yet. Please try again in a little while.');
        $this->assertSame([$listing], $this->askedIds());

        // The reports read the claims as they always did.
        $range = ReportRange::resolve('2026-11-01', '2026-11-10');
        $this->assertSame(1, (int) app(MetricEngine::class)->value('claims.sold_unmarked', $range, $this->now));
        $report = app(SoldClaimReport::class)->page($range, $this->now, 'strong', []);
        $this->assertSame(1, $report['meta']['total']);
        $this->assertSame(['total' => 0, 'rows' => []], $report['answered']);

        // "Mark sold" needs nothing new.
        $this->patchJson("/api/listings/{$listing}/status", ['status' => 'sold'])->assertOk();
        $this->assertSame([], $this->askedIds());
    }
}
