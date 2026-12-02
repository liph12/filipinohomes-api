<?php

namespace Tests\Feature;

use App\Models\Listing;
use App\Models\Property;
use App\Models\User;
use App\Services\ExpoPushService;
use App\Services\Listing\ListingStatusChanger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\Concerns\CreatesListingChangeFixtures;
use Tests\TestCase;

/**
 * PATCH /api/listings/{listing}/status: marking a listing active, sold, rented or leased on the website. What it
 * saves, what the audit says, who is let in, and the push to the owning agent when somebody else closes the deal.
 * It pins today's behaviour, so that the service the endpoint now calls (and that the change Claude prepares calls too)
 * cannot drift from it.
 */
class ListingStatusUpdateTest extends TestCase
{
    use CreatesListingChangeFixtures;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00', 'Asia/Manila')->utc());
        $this->createListingChangeFixtures();

        [$this->id['maria'], $this->id['maria_user']] = $this->makeAgent(['first_name' => 'Maria', 'last_name' => 'Santos'], ['name' => 'Maria Santos']);
        [$this->id['pedro'], $this->id['pedro_user']] = $this->makeAgent(['first_name' => 'Pedro', 'last_name' => 'Reyes'], ['name' => 'Pedro Reyes']);
        $this->id['boss'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);
        $this->id['listing'] = $this->makeListing($this->id['maria'], ['name' => 'Lahug Townhouse']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    /** @param  array<string, mixed>  $body */
    private function mark(array $body, ?int $listing = null)
    {
        return $this->patchJson('/api/listings/'.($listing ?? $this->id['listing']).'/status', $body);
    }

    private function property(): object
    {
        return $this->propertyOf($this->id['listing']);
    }

    private function expectNoPush(): void
    {
        $this->mock(ExpoPushService::class)->shouldNotReceive('notify');
    }

    // ── What it saves ───────────────────────────────────────────────────────

    public function test_the_owner_marks_a_listing_sold_and_the_property_keeps_the_status_the_day_and_the_remark(): void
    {
        $this->expectNoPush();
        $this->as($this->id['maria_user']);

        $response = $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-01', 'status_remark' => 'Sold to a family from Mandaue']);

        $response->assertOk()->assertJsonPath('status', 'sold')->assertJsonPath('status_remark', 'Sold to a family from Mandaue');
        $this->assertStringStartsWith('2026-12-01', (string) $response->json('status_change_date'));

        $property = $this->property();
        $this->assertSame('sold', $property->status);
        $this->assertStringStartsWith('2026-12-01', (string) $property->status_change_date);
        $this->assertSame('Sold to a family from Mandaue', $property->status_remark);
        $this->assertSame($this->id['maria_user'], (int) $property->updated_by);
    }

    public function test_each_of_the_four_statuses_is_accepted_and_active_puts_a_closed_listing_back(): void
    {
        $this->expectNoPush();
        $this->as($this->id['maria_user']);

        foreach (['rented', 'leased', 'sold', 'active'] as $status) {
            $this->mark(['status' => $status, 'status_change_date' => '2026-12-02'])->assertOk()->assertJsonPath('status', $status);
            $this->assertSame($status, $this->property()->status);
        }
    }

    public function test_a_remark_that_is_not_sent_is_left_as_it_was_and_one_sent_empty_clears_it(): void
    {
        $this->expectNoPush();
        $this->as($this->id['maria_user']);

        $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-01', 'status_remark' => 'Closed'])->assertOk();
        $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-02'])->assertOk()->assertJsonPath('status_remark', 'Closed');
        $this->assertSame('Closed', $this->property()->status_remark);

        $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-02', 'status_remark' => null])->assertOk()->assertJsonPath('status_remark', null);
        $this->assertNull($this->property()->status_remark);
    }

    public function test_the_listings_own_row_is_not_touched(): void
    {
        $this->expectNoPush();
        $before = (array) DB::table('listings')->where('id', $this->id['listing'])->first();
        $this->as($this->id['maria_user']);

        $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-01'])->assertOk();

        $this->assertSame($before, (array) DB::table('listings')->where('id', $this->id['listing'])->first());
    }

    // ── What the audit says ─────────────────────────────────────────────────

    public function test_the_audit_is_on_the_property_with_the_status_change_source_and_says_who_changed_what(): void
    {
        $this->expectNoPush();
        $this->as($this->id['maria_user']);

        $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-01'])->assertOk();

        $rows = $this->auditRows(Property::class);

        $this->assertCount(1, $rows);
        $this->assertSame('updated', $rows[0]->event);
        $this->assertSame('status_change', $rows[0]->source);
        $this->assertSame('listings', $rows[0]->category);
        $this->assertSame('Maria Santos changed Lahug Townhouse status to sold', $rows[0]->description);
        $this->assertSame('Maria Santos', $rows[0]->user_name);
        $this->assertSame('agent', $rows[0]->user_role);
        $this->assertNull($rows[0]->tags, 'a change made on the website itself is not tagged as an AI action');
        $this->assertSame('active', json_decode($rows[0]->old_values, true)['status']);
        $this->assertSame('sold', json_decode($rows[0]->new_values, true)['status']);
        $this->assertSame([], $this->auditRows(Listing::class), 'the listing itself was not changed');
    }

    // ── Who is let in ───────────────────────────────────────────────────────

    public function test_another_agent_is_refused_and_nothing_changes(): void
    {
        $this->expectNoPush();
        $this->as($this->id['pedro_user']);

        $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-01'])->assertForbidden();

        $this->assertSame('active', $this->property()->status);
        $this->assertSame([], $this->auditRows(Property::class));
    }

    public function test_a_visitor_who_is_not_signed_in_is_refused(): void
    {
        $this->expectNoPush();

        $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-01'])->assertUnauthorized();

        $this->assertSame('active', $this->property()->status);
    }

    public function test_an_admin_may_mark_anyones_listing(): void
    {
        $this->mock(ExpoPushService::class)->shouldReceive('notify')->once();
        $this->as($this->id['boss']);

        $this->mark(['status' => 'rented', 'status_change_date' => '2026-12-01'])->assertOk()->assertJsonPath('status', 'rented');

        $this->assertSame('rented', $this->property()->status);
        $this->assertSame('The Boss changed Lahug Townhouse status to rented', $this->auditRows(Property::class)[0]->description);
    }

    // ── What it checks ──────────────────────────────────────────────────────

    public function test_a_status_that_is_not_one_of_the_four_and_a_missing_or_wrong_day_are_refused(): void
    {
        $this->expectNoPush();
        $this->as($this->id['maria_user']);

        $this->mark(['status' => 'deleted', 'status_change_date' => '2026-12-01'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->mark(['status_change_date' => '2026-12-01'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->mark(['status' => 'sold'])->assertStatus(422)->assertJsonValidationErrors('status_change_date');
        $this->mark(['status' => 'sold', 'status_change_date' => 'last friday-ish'])->assertStatus(422)->assertJsonValidationErrors('status_change_date');
        $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-01', 'status_remark' => ['a']])->assertStatus(422)->assertJsonValidationErrors('status_remark');

        $this->assertSame('active', $this->property()->status);
        $this->assertSame([], $this->auditRows(Property::class));
    }

    // ── The push to the owning agent ────────────────────────────────────────

    public function test_when_somebody_else_closes_the_deal_the_owning_agent_is_pushed_once_with_the_verb_of_the_status(): void
    {
        foreach (['sold' => 'sold', 'rented' => 'rented', 'leased' => 'leased'] as $status => $verb) {
            $this->mock(ExpoPushService::class)->shouldReceive('notify')->once()->with(
                Mockery::on(fn (User $user): bool => $user->id === $this->id['maria_user']),
                'listing_status',
                'Listing '.$verb.' 🎉',
                "“Lahug Townhouse” was marked {$verb}. Congratulations on closing the deal!",
                ['type' => 'listing_status', 'id' => $this->id['listing'], 'status' => $status],
            );
            $this->as($this->id['boss']);

            $this->mark(['status' => $status, 'status_change_date' => '2026-12-01'])->assertOk();

            Mockery::close();
        }
    }

    public function test_reactivating_a_listing_pushes_nobody(): void
    {
        $this->expectNoPush();
        DB::table('properties')->where('id', $this->property()->id)->update(['status' => 'sold']);
        $this->as($this->id['boss']);

        $this->mark(['status' => 'active', 'status_change_date' => '2026-12-01'])->assertOk()->assertJsonPath('status', 'active');
    }

    public function test_the_agent_who_marks_their_own_listing_is_not_pushed(): void
    {
        $this->expectNoPush();
        $this->as($this->id['maria_user']);

        $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-01'])->assertOk();
    }

    public function test_a_push_that_fails_does_not_fail_the_change(): void
    {
        $this->mock(ExpoPushService::class)->shouldReceive('notify')->once()->andThrow(new RuntimeException('Expo is down'));
        $this->as($this->id['boss']);

        $this->mark(['status' => 'sold', 'status_change_date' => '2026-12-01'])->assertOk()->assertJsonPath('status', 'sold');

        $this->assertSame('sold', $this->property()->status);
        $this->assertCount(1, $this->auditRows(Property::class));
    }

    // ── The service inside a transaction (what a change Claude prepared runs in) ────

    public function test_inside_a_transaction_the_push_waits_for_the_commit(): void
    {
        $level = null;
        $this->mock(ExpoPushService::class)->shouldReceive('notify')->once()->andReturnUsing(function () use (&$level): void {
            $level = DB::transactionLevel();
        });
        $listing = Listing::query()->findOrFail($this->id['listing']);

        DB::transaction(function () use ($listing): void {
            app(ListingStatusChanger::class)->change($listing, ['status' => 'sold', 'status_change_date' => '2026-12-01'], User::query()->findOrFail($this->id['boss']));

            $this->assertSame(1, DB::transactionLevel(), 'nothing was sent yet');
        });

        $this->assertSame(0, $level, 'it was sent once the transaction was over');
    }

    public function test_a_transaction_that_is_undone_pushes_nobody_and_keeps_nothing(): void
    {
        $this->mock(ExpoPushService::class)->shouldNotReceive('notify');
        $listing = Listing::query()->findOrFail($this->id['listing']);

        DB::beginTransaction();
        app(ListingStatusChanger::class)->change($listing, ['status' => 'sold', 'status_change_date' => '2026-12-01'], User::query()->findOrFail($this->id['boss']));
        DB::rollBack();

        $this->assertSame('active', $this->property()->status);
        $this->assertSame([], $this->auditRows(Property::class));
    }
}
