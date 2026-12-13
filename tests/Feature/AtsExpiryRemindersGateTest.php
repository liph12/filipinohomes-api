<?php

namespace Tests\Feature;

use App\Console\Commands\SendAtsExpiryReminders;
use App\Mail\AtsExpiryMailer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesListingTables;
use Tests\TestCase;

/**
 * ats:expiry-reminders — the daily "your ATS is about to lapse / has lapsed" email.
 *
 * Who gets it: agents who can still act on it. A resigned, terminated, inactive or deactivated agent can't renew
 * anything (EnsureAgentActive blocks them), so they are skipped and counted; an admin's own listings still get the
 * reminder whatever their agent row says. And only about a listing still on the site with an ATS file on record.
 *
 * When: the stages of listings.ats_reminder_days (default: a week ahead) and the expiry day; one email per agent for
 * all their listings; never the same stage twice, and a missed day is caught up within two days.
 *
 * Mail is faked; in-memory sqlite only. "Today" is fixed.
 */
class AtsExpiryRemindersGateTest extends TestCase
{
    use CreatesAuthTables, CreatesListingTables;

    private const LOG = '2026_12_13_000003_create_ats_reminder_log_table.php';

    private int $n = 100;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-13 01:00:00', 'UTC'));

        $this->createAuthTables();
        $this->createListingTables();
        // What makes an ATS count: a file on record (a generated column on the real table).
        Schema::table('properties', fn (Blueprint $t) => $t->boolean('has_ats_files')->default(false));
        (require database_path('migrations/'.self::LOG))->up();

        config(['listings.ats_reminder_days' => '7', 'listings.ats_reminder_max_emails' => 100]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> an approved ATS with a file, expiring in $days */
    private function expiresIn(int $days, string $status = 'approve'): array
    {
        return ['ats_status' => $status, 'has_ats_files' => true, 'ats_expiration_date' => now()->addDays($days)->toDateString()];
    }

    /** One more listing for an agent already seeded. Returns the listing id. */
    private function another(int $agentId, array $property, array $listing = []): int
    {
        $n = ++$this->n;
        $propertyId = DB::table('properties')->insertGetId($property + ['status' => 'active']);

        return DB::table('listings')->insertGetId($listing + [
            'code' => "FH-{$n}", 'name' => "Listing {$n}", 'slug' => "listing-{$n}",
            'property_id' => $propertyId, 'agent_id' => $agentId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function run_(array $options = []): PendingCommand
    {
        return $this->artisan('ats:expiry-reminders', $options);
    }

    // ── Who is reminded ─────────────────────────────────────────────────────

    public function test_only_agents_who_can_still_act_are_reminded(): void
    {
        $active = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(7));
        $admin = $this->seedOwnedListing(2, 'resigned', 'admin', false, $this->expiresIn(7));

        $blocked = [];
        $n = 2;
        foreach (['inactive', 'resigned', 'deactivated', 'terminated'] as $status) {
            $blocked[$status] = $this->seedOwnedListing(++$n, $status, 'agent', false, $this->expiresIn(7));
        }

        $this->run_()
            ->expectsOutputToContain('skipped (agent not active): 4')
            ->assertSuccessful();

        Mail::assertSent(AtsExpiryMailer::class, 2);
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($active['email']));
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($admin['email']));
        foreach ($blocked as $owned) {
            Mail::assertNotSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($owned['email']));
        }
    }

    public function test_the_expired_today_notice_is_gated_too(): void
    {
        $active = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(0, 'expired'));
        $this->seedOwnedListing(2, 'terminated', 'agent', false, $this->expiresIn(0, 'expired'));

        $this->run_()->assertSuccessful();

        Mail::assertSent(AtsExpiryMailer::class, 1);
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($active['email']) && $m->mode === 'expired' && $m->items[0]['days_left'] === 0);
    }

    public function test_a_listing_nobody_can_act_on_or_that_is_off_the_site_gets_no_reminder(): void
    {
        $due = $this->expiresIn(7);

        $this->seedOwnedListing(1, 'active', 'agent', false, ['has_ats_files' => false] + $due);          // no file on record
        $this->seedOwnedListing(2, 'active', 'agent', false, ['status' => 'sold'] + $due);                 // sold
        $private = $this->seedOwnedListing(3, 'active', 'agent', false, $due);
        DB::table('listings')->where('id', $private['listing'])->update(['visibility' => 'private']);      // not public
        $deleted = $this->seedOwnedListing(4, 'active', 'agent', false, $due);
        DB::table('listings')->where('id', $deleted['listing'])->update(['deleted_at' => now()]);          // deleted
        $this->seedOwnedListing(5, 'active', 'agent', true, $due);                                         // the agent row was removed
        $this->seedOwnedListing(6, 'active', 'agent', false, ['ats_status' => 'pending'] + $due);          // not approved yet
        $this->seedOwnedListing(7, 'active', 'agent', false, ['ats_status' => 'rejected'] + $due);

        $ok = $this->seedOwnedListing(8, 'active', 'agent', false, $due);

        $this->run_()->assertSuccessful();

        Mail::assertSent(AtsExpiryMailer::class, 1);
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($ok['email']));
    }

    // ── When ────────────────────────────────────────────────────────────────

    public function test_the_default_is_one_reminder_a_week_ahead_and_the_setting_adds_the_others(): void
    {
        $a30 = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(30));
        $a14 = $this->seedOwnedListing(2, 'active', 'agent', false, $this->expiresIn(14));
        $a7 = $this->seedOwnedListing(3, 'active', 'agent', false, $this->expiresIn(7));
        $a20 = $this->seedOwnedListing(4, 'active', 'agent', false, $this->expiresIn(20)); // between stages: never

        $this->run_()->assertSuccessful();
        Mail::assertSent(AtsExpiryMailer::class, 1);
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($a7['email']) && $m->items[0]['days_left'] === 7);

        config(['listings.ats_reminder_days' => '30,14,7']);
        $this->run_()->assertSuccessful();

        // The 30- and 14-day ones go out now; the 7-day one was sent already and is not repeated.
        Mail::assertSent(AtsExpiryMailer::class, 3);
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($a30['email']) && $m->items[0]['days_left'] === 30 && $m->mode === 'soon');
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($a14['email']));
        Mail::assertNotSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($a20['email']));
    }

    public function test_the_stages_are_read_from_the_setting_whatever_shape_it_is_in(): void
    {
        config(['listings.ats_reminder_days' => ' 30, 14,7,7 , abc, 0, -3, 400 ']);
        $this->assertSame([7, 14, 30], SendAtsExpiryReminders::stages());

        config(['listings.ats_reminder_days' => [14, '30']]);
        $this->assertSame([14, 30], SendAtsExpiryReminders::stages());

        // Nothing readable: the reminder there has always been, never silence.
        foreach (['', 'soon', null] as $unreadable) {
            config(['listings.ats_reminder_days' => $unreadable]);
            $this->assertSame([7], SendAtsExpiryReminders::stages());
        }
    }

    public function test_an_agent_gets_one_email_for_all_their_listings_most_urgent_first(): void
    {
        config(['listings.ats_reminder_days' => '30,14,7']);

        $ana = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(30));
        $week = $this->another($ana['agent'], $this->expiresIn(7), ['name' => 'Week Away', 'code' => 'FH-WEEK']);
        $today = $this->another($ana['agent'], $this->expiresIn(0), ['name' => 'Out Today', 'code' => 'FH-TODAY']);
        $this->another($ana['agent'], $this->expiresIn(20)); // not at a stage
        $ben = $this->seedOwnedListing(2, 'active', 'agent', false, $this->expiresIn(14));

        $this->run_()
            ->expectsOutputToContain('emails: 2 (one per agent) for 4 listing(s)')
            ->assertSuccessful();

        Mail::assertSent(AtsExpiryMailer::class, 2);
        Mail::assertSent(AtsExpiryMailer::class, function (AtsExpiryMailer $m) use ($ana, $week, $today) {
            if (! $m->hasTo($ana['email'])) {
                return false;
            }

            $this->assertSame(3, $m->count);
            $this->assertSame('mixed', $m->mode);
            $this->assertSame(['FH-TODAY', 'FH-WEEK', 'FH-1'], array_column($m->items, 'code'));
            $this->assertSame([0, 7, 30], array_column($m->items, 'days_left'));
            $this->assertSame(['expired', 'soon', 'soon'], array_column($m->items, 'mode'));
            $this->assertSame('Your ATS on 3 listings needs attention', $m->envelope()->subject);
            $this->assertStringEndsWith('/agent/create-listing?edit='.$today, $m->items[0]['url']);
            $this->assertStringEndsWith('/agent/create-listing?edit='.$week, $m->items[1]['url']);
            $this->assertStringEndsWith('/agent/my-listings', (string) $m->listingsUrl);

            $html = $m->render();
            $this->assertStringContainsString('Out Today', $html);
            $this->assertStringContainsString('Expires in 30 days', $html);
            $this->assertStringContainsString('Expired today', $html);

            return true;
        });
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($ben['email']) && $m->count === 1 && $m->envelope()->subject === 'Your ATS Expires Soon — FH-2');
    }

    // ── Never twice; a missed day is caught up ──────────────────────────────

    public function test_a_stage_is_sent_once_and_a_renewed_ats_starts_over(): void
    {
        $owned = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(7));
        $property = (int) DB::table('listings')->where('id', $owned['listing'])->value('property_id');

        $this->run_()->assertSuccessful();
        // A count (which claims nothing) already knows it was sent: the log, not the claim, says so.
        $this->run_(['--dry-run' => true])->expectsOutputToContain('7 days ahead: 0 listing(s), 0 agent(s)')->assertSuccessful();
        $this->run_()->assertSuccessful();

        Mail::assertSent(AtsExpiryMailer::class, 1);
        $this->assertSame(1, DB::table('ats_reminder_log')->where('property_id', $property)->where('stage', 7)->count());

        // The next two days it is still inside the catch-up window, and still not repeated.
        Carbon::setTestNow(now()->addDay());
        $this->run_()->assertSuccessful();
        Mail::assertSent(AtsExpiryMailer::class, 1);

        // Renewed: a new expiry date is a new ATS to remind about.
        DB::table('properties')->where('id', $property)->update(['ats_expiration_date' => now()->addDays(7)->toDateString()]);
        $this->run_()->assertSuccessful();
        Mail::assertSent(AtsExpiryMailer::class, 2);
    }

    public function test_a_missed_day_is_caught_up_within_two_days_and_no_further(): void
    {
        $d6 = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(6));
        $d5 = $this->seedOwnedListing(2, 'active', 'agent', false, $this->expiresIn(5));
        $d4 = $this->seedOwnedListing(3, 'active', 'agent', false, $this->expiresIn(4));
        $late = $this->seedOwnedListing(4, 'active', 'agent', false, $this->expiresIn(-2, 'expired'));   // expired two days ago, never told
        $tooLate = $this->seedOwnedListing(5, 'active', 'agent', false, $this->expiresIn(-3, 'expired'));

        $this->run_()->assertSuccessful();

        Mail::assertSent(AtsExpiryMailer::class, 3);
        foreach ([$d6, $d5, $late] as $owned) {
            Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($owned['email']));
        }
        foreach ([$d4, $tooLate] as $owned) {
            Mail::assertNotSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($owned['email']));
        }
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($late['email']) && $m->items[0]['days_left'] === -2 && str_contains($m->render(), 'Expired 2 days ago'));
    }

    public function test_when_two_stages_are_due_only_the_nearest_is_sent_and_both_are_marked(): void
    {
        config(['listings.ats_reminder_days' => '8,7']);
        $owned = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(7));
        $property = (int) DB::table('listings')->where('id', $owned['listing'])->value('property_id');

        $this->run_()->assertSuccessful();

        Mail::assertSent(AtsExpiryMailer::class, 1);
        $this->assertEqualsCanonicalizing([7, 8], DB::table('ats_reminder_log')->where('property_id', $property)->pluck('stage')->map(fn ($s) => (int) $s)->all());

        $this->run_()->assertSuccessful();
        Mail::assertSent(AtsExpiryMailer::class, 1);
    }

    public function test_a_run_stops_at_its_cap_and_the_next_one_sends_the_rest(): void
    {
        config(['listings.ats_reminder_max_emails' => 2]);
        $expired = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(0));
        $second = $this->seedOwnedListing(2, 'active', 'agent', false, $this->expiresIn(7));
        $third = $this->seedOwnedListing(3, 'active', 'agent', false, $this->expiresIn(7));

        $this->run_()
            ->expectsOutputToContain('1 agent(s) were left for the next run')
            ->assertSuccessful();

        Mail::assertSent(AtsExpiryMailer::class, 2);
        // The expired one is never the one left waiting.
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($expired['email']));
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($second['email']));

        $this->run_()->assertSuccessful();
        Mail::assertSent(AtsExpiryMailer::class, 3);
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($third['email']));
    }

    public function test_a_send_that_fails_gives_the_stage_back_for_the_next_run(): void
    {
        $owned = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(7));

        // A mailer that cannot send, in place of the fake, for one run.
        $fake = Mail::getFacadeRoot();
        Mail::swap(new class
        {
            public function to(mixed $address): never
            {
                throw new \RuntimeException('smtp down');
            }
        });
        $this->run_()->assertSuccessful();
        $this->assertSame(0, DB::table('ats_reminder_log')->count(), 'nothing is marked sent when nothing was');

        Mail::swap($fake);
        $this->run_()->assertSuccessful();
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($owned['email']));
        $this->assertSame(1, DB::table('ats_reminder_log')->count());
    }

    // ── Dry run; before the table exists ────────────────────────────────────

    public function test_a_dry_run_counts_per_stage_and_sends_and_writes_nothing(): void
    {
        config(['listings.ats_reminder_days' => '30,14,7']);
        $ana = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(30));
        $this->another($ana['agent'], $this->expiresIn(30));
        $this->another($ana['agent'], $this->expiresIn(0));
        $this->seedOwnedListing(2, 'active', 'agent', false, $this->expiresIn(7));
        $this->seedOwnedListing(3, 'resigned', 'agent', false, $this->expiresIn(7));
        $before = DB::table('properties')->pluck('ats_status', 'id')->all();

        $this->run_(['--dry-run' => true])
            ->expectsOutputToContain('30 days ahead: 2 listing(s), 1 agent(s)')
            ->expectsOutputToContain('14 days ahead: 0 listing(s), 0 agent(s)')
            ->expectsOutputToContain('7 days ahead: 1 listing(s), 1 agent(s)')
            ->expectsOutputToContain('expiry day: 1 listing(s), 1 agent(s)')
            ->expectsOutputToContain('Emails a real run would send: 2 (one per agent); skipped (agent not active): 1.')
            ->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('ats_reminder_log')->count());
        $this->assertSame($before, DB::table('properties')->pluck('ats_status', 'id')->all(), 'a count changes no property');
    }

    public function test_before_the_log_table_exists_it_works_as_it_always_did(): void
    {
        Schema::drop('ats_reminder_log');

        $week = $this->seedOwnedListing(1, 'active', 'agent', false, $this->expiresIn(7));
        $today = $this->seedOwnedListing(2, 'active', 'agent', false, $this->expiresIn(0));
        $six = $this->seedOwnedListing(3, 'active', 'agent', false, $this->expiresIn(6));            // no catch-up without the log
        $yesterday = $this->seedOwnedListing(4, 'active', 'agent', false, $this->expiresIn(-1, 'expired'));

        $this->run_()->assertSuccessful();

        Mail::assertSent(AtsExpiryMailer::class, 2);
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($week['email']));
        Mail::assertSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($today['email']));
        Mail::assertNotSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($six['email']));
        Mail::assertNotSent(AtsExpiryMailer::class, fn ($m) => $m->hasTo($yesterday['email']));

        $this->run_(['--dry-run' => true])->expectsOutputToContain('exact days only, no catch-up')->assertSuccessful();
    }
}
