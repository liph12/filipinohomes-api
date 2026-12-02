<?php

namespace Tests\Feature;

use App\Models\Listing;
use App\Models\Property;
use App\Models\User;
use App\Services\Agent\AgentCachePurger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Concerns\CreatesListingChangeFixtures;
use Tests\TestCase;

/**
 * PATCH /api/listings/{listing}/visibility: making a listing public or private on the website. What it saves, what the
 * audit says, who is let in, and what it tells the agent's cached pages. It pins today's behaviour, so that the service
 * the endpoint now calls (and that the change Claude prepares calls too) cannot drift from it.
 */
class ListingVisibilityUpdateTest extends TestCase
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

    private function set(string $visibility, ?int $listing = null)
    {
        return $this->patchJson('/api/listings/'.($listing ?? $this->id['listing']).'/visibility', ['visibility' => $visibility]);
    }

    private function visibility(): string
    {
        return (string) DB::table('listings')->where('id', $this->id['listing'])->value('visibility');
    }

    public function test_the_owner_makes_a_listing_private_and_public_again(): void
    {
        $this->as($this->id['maria_user']);

        $this->set('private')->assertOk()->assertExactJson(['visibility' => 'private']);
        $this->assertSame('private', $this->visibility());

        $this->set('public')->assertOk()->assertExactJson(['visibility' => 'public']);
        $this->assertSame('public', $this->visibility());
        $this->assertSame($this->id['maria_user'], (int) DB::table('listings')->where('id', $this->id['listing'])->value('updated_by'));
    }

    public function test_the_audit_is_on_the_listing_with_the_visibility_toggle_source_and_says_who_changed_what(): void
    {
        $this->as($this->id['maria_user']);

        $this->set('private')->assertOk();

        $rows = $this->auditRows(Listing::class, $this->id['listing']);

        $this->assertCount(1, $rows);
        $this->assertSame('updated', $rows[0]->event);
        $this->assertSame('visibility_toggle', $rows[0]->source);
        $this->assertSame('listings', $rows[0]->category);
        $this->assertSame('Maria Santos changed Lahug Townhouse visibility to private', $rows[0]->description);
        $this->assertSame('Maria Santos', $rows[0]->user_name);
        $this->assertSame('agent', $rows[0]->user_role);
        $this->assertNull($rows[0]->tags, 'a change made on the website itself is not tagged as an AI action');
        $this->assertSame('public', json_decode($rows[0]->old_values, true)['visibility']);
        $this->assertSame('private', json_decode($rows[0]->new_values, true)['visibility']);
        $this->assertSame([], $this->auditRows(Property::class), 'the property is not touched');
    }

    public function test_saying_what_it_already_is_changes_and_audits_nothing(): void
    {
        $this->as($this->id['maria_user']);

        $this->set('public')->assertOk()->assertExactJson(['visibility' => 'public']);

        $this->assertSame([], $this->auditRows(Listing::class));
    }

    public function test_a_change_of_visibility_tells_the_agents_cached_pages_and_the_directory(): void
    {
        $purger = $this->mock(AgentCachePurger::class);
        $purger->shouldReceive('purgeAgent')->with($this->id['maria'], true)->once();
        $this->as($this->id['maria_user']);

        $this->set('private')->assertOk();
    }

    public function test_another_agent_is_refused_and_nothing_changes(): void
    {
        $this->as($this->id['pedro_user']);

        $this->set('private')->assertForbidden();

        $this->assertSame('public', $this->visibility());
        $this->assertSame([], $this->auditRows(Listing::class));
    }

    public function test_a_visitor_who_is_not_signed_in_is_refused(): void
    {
        $this->set('private')->assertUnauthorized();

        $this->assertSame('public', $this->visibility());
    }

    public function test_an_admin_may_change_anyones_listing_and_the_audit_names_them(): void
    {
        $this->as($this->id['boss']);

        $this->set('private')->assertOk();

        $this->assertSame('private', $this->visibility());
        $this->assertSame('The Boss changed Lahug Townhouse visibility to private', $this->auditRows(Listing::class)[0]->description);
    }

    public function test_a_word_that_is_not_public_or_private_and_a_missing_one_are_refused(): void
    {
        $this->as($this->id['maria_user']);

        foreach (['hidden', 'PUBLIC', ''] as $word) {
            $this->patchJson('/api/listings/'.$this->id['listing'].'/visibility', ['visibility' => $word])->assertStatus(422)->assertJsonValidationErrors('visibility');
        }

        $this->patchJson('/api/listings/'.$this->id['listing'].'/visibility', [])->assertStatus(422)->assertJsonValidationErrors('visibility');
        $this->assertSame('public', $this->visibility());
        $this->assertSame([], $this->auditRows(Listing::class));
    }

    public function test_the_price_the_status_and_the_review_of_the_listing_are_left_alone(): void
    {
        DB::table('listings')->where('id', $this->id['listing'])->update(['verification_status' => 'verified']);
        $before = (array) DB::table('listings')->where('id', $this->id['listing'])->first();
        $property = (array) $this->property();
        $this->as($this->id['maria_user']);

        $this->set('private')->assertOk();

        $after = (array) DB::table('listings')->where('id', $this->id['listing'])->first();
        unset($before['visibility'], $after['visibility'], $before['updated_at'], $after['updated_at'], $before['updated_by'], $after['updated_by']);
        $this->assertSame($before, $after);
        $this->assertSame($property, (array) $this->property());
    }

    private function property(): object
    {
        return $this->propertyOf($this->id['listing']);
    }
}
