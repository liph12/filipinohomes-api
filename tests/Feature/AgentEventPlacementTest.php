<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyGuestToken;
use App\Models\Agent;
use App\Models\User;
use App\Services\Agent\AgentStatusEffects;
use App\Services\Events\AgentEventPlacement;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesCompanyEventTables;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * Agents' events over the website's API: an agent needs a page of their own to make an event; each event appears on the
 * Filipino Homes events page, on the agent's own page, or both, depending on the site-wide setting and the agent's own choice; and
 * where it appears is worked out when a page is read, so a flip of the setting, a deactivated agent or a deleted page moves it at
 * once while the stored choices are kept. The MCP side is in EventPrepareTest.
 */
class AgentEventPlacementTest extends TestCase
{
    use CreatesCompanyEventTables;
    use CreatesExecutiveReportTables;

    private int $admin;

    private int $agentId;

    private int $agentUser;

    private int $phones = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        config(['audit.console' => true]);
        $this->createExecutiveReportTables();
        $this->createCompanyEventTables();
        $this->withoutMiddleware([ThrottleRequests::class, VerifyGuestToken::class]);

        // The activity log with the columns the audit trait and the settings card fill.
        Schema::dropIfExists('audits');
        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            $table->string('user_type')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event');
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->text('old_values')->nullable();
            $table->text('new_values')->nullable();
            $table->text('url')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent', 1023)->nullable();
            $table->string('tags')->nullable();
            $table->string('category', 64)->nullable();
            $table->string('source', 64)->nullable();
            $table->string('subject_label')->nullable();
            $table->string('user_role', 32)->nullable();
            $table->string('user_name', 191)->nullable();
            $table->string('description', 500)->nullable();
            $table->timestamps();
        });

        $this->admin = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);
        [$this->agentId, $this->agentUser] = $this->makeAgent(['first_name' => 'Juan', 'last_name' => 'Dela Cruz', 'avatar' => json_encode(['https://cdn.test/juan.jpg'])]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function as(int $userId): void
    {
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    private function mode(string $mode): void
    {
        app(AgentEventPlacement::class)->set($mode);
    }

    /** An event as the dashboard's form leaves it: an agent's when `$agent` is given. */
    private function event(string $title, ?int $agent = null, ?string $placement = null, array $more = []): int
    {
        return (int) DB::table('company_events')->insertGetId($more + [
            'title' => $title, 'slug' => str($title)->slug()->toString(), 'place' => 'Cebu Office', 'starts_at' => '2026-12-05 10:00:00', 'timezone' => 'Asia/Manila',
            'status' => 'active', 'is_public' => 1, 'registration_open' => 1, 'created_by' => $agent === null ? $this->admin : $this->agentUser,
            'agent_id' => $agent, 'placement' => $placement, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return list<string> the slugs the public events page lists */
    private function listed(): array
    {
        return collect($this->getJson('/api/events')->assertOk()->json('data'))->pluck('slug')->sort()->values()->all();
    }

    private function person(array $more = []): array
    {
        return $more + ['name' => 'Ana Reyes', 'phone' => '0917'.str_pad((string) ++$this->phones, 7, '0', STR_PAD_LEFT), 'email' => 'ana@example.com'];
    }

    private function basic(array $more = []): array
    {
        return $more + ['title' => 'Open House', 'place' => 'Mandaue', 'starts_at' => '2026-12-13T09:00'];
    }

    // ── The gate: an agent needs a page of their own to make an event ───────

    public function test_an_agent_without_a_page_is_told_to_make_one_and_nothing_is_saved(): void
    {
        $this->as($this->agentUser);

        $response = $this->postJson('/api/agent/events', $this->basic())->assertStatus(422);
        $this->assertSame('no_page', $response->json('code'));
        $this->assertSame(AgentEventPlacement::NO_PAGE_MESSAGE, $response->json('message'));
        $this->assertArrayNotHasKey('errors', $response->json(), 'the deployed editor shows `message` only when there is no `errors`');
        $this->assertSame(0, DB::table('company_events')->count());

        // A page that was deleted is no page.
        $page = $this->givePage($this->agentId, 'juan-agent');
        DB::table('page_builder')->where('id', $page)->update(['deleted_at' => now()]);
        $this->postJson('/api/agent/events', $this->basic())->assertStatus(422)->assertJsonPath('code', 'no_page');

        // An agent who is not active but has a page is not told to make one: their account is the problem.
        DB::table('page_builder')->where('id', $page)->update(['deleted_at' => null]);
        DB::table('agents')->where('id', $this->agentId)->update(['status' => 'inactive']);
        $inactive = $this->postJson('/api/agent/events', $this->basic())->assertStatus(422);
        $this->assertSame('agent_inactive', $inactive->json('code'));
        $this->assertSame(AgentEventPlacement::AGENT_INACTIVE_MESSAGE, $inactive->json('message'));
        $this->assertSame('Your account is not active, so events cannot be added right now.', $inactive->json('message'));
        $this->assertArrayNotHasKey('errors', $inactive->json());

        // Not active and no page either: the page is what they are told about (they need one whenever they are back).
        DB::table('page_builder')->where('id', $page)->update(['deleted_at' => now()]);
        $this->postJson('/api/agent/events', $this->basic())->assertStatus(422)->assertJsonPath('code', 'no_page');
        DB::table('page_builder')->where('id', $page)->update(['deleted_at' => null]);

        // A user who has no agent profile at all is told to make a page.
        [, $noProfile] = $this->makeAgent();
        DB::table('agents')->where('user_id', $noProfile)->delete();
        $this->as($noProfile);
        $this->postJson('/api/agent/events', $this->basic())->assertStatus(422)->assertJsonPath('code', 'no_page');
        $this->assertSame(0, DB::table('company_events')->count());

        // The same agent with an active profile and a page makes it, and it is theirs.
        DB::table('agents')->where('id', $this->agentId)->update(['status' => 'active']);
        $this->as($this->agentUser);
        $made = $this->postJson('/api/agent/events', $this->basic())->assertCreated()->json('data');
        $this->assertSame($this->agentId, (int) DB::table('company_events')->where('id', $made['id'])->value('agent_id'));
    }

    public function test_an_admins_event_is_a_company_event_with_no_page_needed(): void
    {
        $this->as($this->admin);

        $made = $this->postJson('/api/admin/events', $this->basic(['placement' => 'own_page']))->assertCreated()->json('data');
        $row = DB::table('company_events')->find($made['id']);

        $this->assertNull($row->agent_id);
        $this->assertNull($row->placement, 'a company event has no placement: what was sent is dropped');
        $this->assertNull($made['agent']);
        $this->assertSame(['value' => null, 'on_main' => true, 'on_agent_page' => false, 'can_change' => false, 'hidden_reason' => null], $made['placement']);
        $this->assertSame('/events/open-house', $made['public_path']);
        $this->assertNull($made['agent_page_path']);
    }

    public function test_an_agent_can_still_open_and_edit_an_event_they_already_made_without_a_page(): void
    {
        $id = $this->event('Open House', $this->agentId, 'both');
        $this->as($this->agentUser);

        $this->patchJson("/api/agent/events/{$id}", ['place' => 'Mandaue City'])->assertOk()->assertJsonPath('data.place', 'Mandaue City');
        $this->getJson('/api/agent/events')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.can_create', false)->assertJsonPath('meta.page', null);
    }

    public function test_the_list_tells_an_admin_the_rule_and_an_agent_the_rule_their_standing_and_their_page(): void
    {
        $this->as($this->admin);
        $this->assertSame(['agent_placement' => 'own_page'], $this->getJson('/api/admin/events')->assertOk()->json('meta'));

        $this->as($this->agentUser);
        $this->assertSame(['agent_placement' => 'own_page', 'can_choose_placement' => false, 'can_create' => false, 'page' => null], $this->getJson('/api/agent/events')->json('meta'));

        $this->givePage($this->agentId, 'juan-agent');
        $this->mode('choose');
        $this->assertSame(
            ['agent_placement' => 'choose', 'can_choose_placement' => true, 'can_create' => true, 'page' => ['slug' => 'juan-agent', 'path' => '/website/juan-agent']],
            $this->getJson('/api/agent/events')->json('meta'),
        );

        // An agent who is not active still has their page: it is the page the list names, and they cannot add an event now.
        DB::table('agents')->where('id', $this->agentId)->update(['status' => 'inactive']);
        $this->assertSame(
            ['agent_placement' => 'choose', 'can_choose_placement' => true, 'can_create' => false, 'page' => ['slug' => 'juan-agent', 'path' => '/website/juan-agent']],
            $this->getJson('/api/agent/events')->json('meta'),
        );
    }

    // ── Where a new or changed event is meant to appear ─────────────────────

    public function test_under_own_page_a_new_agent_event_is_on_their_page_whatever_was_sent_and_the_agent_never_comes_from_the_input(): void
    {
        $this->givePage($this->agentId, 'juan-agent');
        [$otherAgent] = $this->makeAgent();
        $this->as($this->agentUser);

        $made = $this->postJson('/api/agent/events', $this->basic(['placement' => 'both', 'agent_id' => $otherAgent, 'created_by' => 999]))->assertCreated()->json('data');
        $row = DB::table('company_events')->find($made['id']);

        $this->assertSame('own_page', $row->placement);
        $this->assertSame($this->agentId, (int) $row->agent_id);
        $this->assertSame($this->agentUser, (int) $row->created_by);
        $this->assertSame(['id' => $this->agentId, 'name' => 'Juan Dela Cruz', 'page_slug' => 'juan-agent'], $made['agent']);
        $this->assertSame(['value' => 'own_page', 'on_main' => false, 'on_agent_page' => true, 'can_change' => false, 'hidden_reason' => null], $made['placement']);
        $this->assertSame('/website/juan-agent/events/open-house', $made['public_path']);
        $this->assertSame('/website/juan-agent/events/open-house', $made['agent_page_path']);
    }

    public function test_when_agents_choose_the_event_goes_where_they_say_and_a_change_follows_the_same_rule(): void
    {
        $this->givePage($this->agentId, 'juan-agent');
        $this->mode('choose');
        $this->as($this->agentUser);

        $none = $this->postJson('/api/agent/events', $this->basic(['title' => 'Plain']))->assertCreated()->json('data');
        $this->assertSame('own_page', $none['placement']['value'], 'nothing said is their own page');

        $made = $this->postJson('/api/agent/events', $this->basic(['placement' => 'events_page']))->assertCreated()->json('data');
        $this->assertSame(['value' => 'events_page', 'on_main' => true, 'on_agent_page' => false, 'can_change' => true, 'hidden_reason' => null], $made['placement']);
        $this->assertSame('/events/open-house', $made['public_path']);
        $this->assertNull($made['agent_page_path']);

        $id = $made['id'];
        $this->patchJson("/api/agent/events/{$id}", ['placement' => 'both'])->assertOk()->assertJsonPath('data.placement.on_main', true)->assertJsonPath('data.placement.on_agent_page', true)
            ->assertJsonPath('data.public_path', '/events/open-house')->assertJsonPath('data.agent_page_path', '/website/juan-agent/events/open-house');
        $this->assertSame('both', DB::table('company_events')->where('id', $id)->value('placement'));

        // What the editor sends back with every save (its current choice) is no change; a value that is not one is refused under the field.
        $this->patchJson("/api/agent/events/{$id}", ['placement' => 'both', 'place' => 'Lahug'])->assertOk()->assertJsonPath('data.place', 'Lahug');
        $this->patchJson("/api/agent/events/{$id}", ['placement' => 'nowhere'])->assertStatus(422)->assertJsonValidationErrors('placement');
        $this->assertSame('both', DB::table('company_events')->where('id', $id)->value('placement'));
    }

    public function test_while_the_rule_is_own_page_a_stored_choice_is_kept_and_only_the_same_value_is_accepted(): void
    {
        $this->givePage($this->agentId, 'juan-agent');
        $id = $this->event('Open House', $this->agentId, 'both');
        $this->as($this->agentUser);

        // An editor from before the rule (or one that always sends its current choice, and even tries the owner) changes nothing it should not.
        $before = DB::table('company_events')->find($id);
        $this->patchJson("/api/agent/events/{$id}", ['placement' => 'both', 'place' => 'Lahug', 'agent_id' => 999, 'created_by' => 999])->assertOk();
        $after = DB::table('company_events')->find($id);
        $this->assertSame('Lahug', $after->place);
        $this->assertSame([$before->placement, $before->agent_id, $before->created_by, $before->slug], [$after->placement, $after->agent_id, $after->created_by, $after->slug]);

        // An admin's edit of an agent's event is the same: it does not move the event to them, or to a company event.
        $this->as($this->admin);
        $this->patchJson("/api/admin/events/{$id}", ['placement' => 'both', 'place' => 'Mandaue', 'agent_id' => null, 'created_by' => $this->admin])->assertOk()->assertJsonPath('data.agent.id', $this->agentId);
        $admins = DB::table('company_events')->find($id);
        $this->assertSame(['Mandaue', 'both', $this->agentId, $this->agentUser], [$admins->place, $admins->placement, (int) $admins->agent_id, (int) $admins->created_by]);
        $this->as($this->agentUser);

        $locked = $this->patchJson("/api/agent/events/{$id}", ['placement' => 'events_page'])->assertStatus(422);
        $this->assertArrayHasKey('placement', $locked->json('errors'));
        $this->assertSame('both', DB::table('company_events')->where('id', $id)->value('placement'));

        // The row says what is kept (both) and what is in effect (their page only).
        $row = $this->getJson('/api/agent/events')->json('data.0.placement');
        $this->assertSame(['value' => 'both', 'on_main' => false, 'on_agent_page' => true, 'can_change' => false, 'hidden_reason' => null], $row);
    }

    public function test_a_company_event_takes_no_placement_on_a_change(): void
    {
        $id = $this->event('Company Summit');
        $this->mode('choose');
        $this->as($this->admin);

        $refused = $this->patchJson("/api/admin/events/{$id}", ['placement' => 'own_page'])->assertStatus(422);
        $this->assertArrayHasKey('placement', $refused->json('errors'));
        $this->assertNull(DB::table('company_events')->where('id', $id)->value('placement'));

        // An admin may change where an agent's event appears while agents choose.
        $theirs = $this->event('Open House', $this->agentId, 'own_page');
        $this->patchJson("/api/admin/events/{$theirs}", ['placement' => 'both'])->assertOk()->assertJsonPath('data.placement.can_change', true);
        $this->assertSame('both', DB::table('company_events')->where('id', $theirs)->value('placement'));
    }

    public function test_a_row_says_why_no_page_shows_it_and_still_has_an_address_when_it_is_only_a_draft(): void
    {
        // Active agent, no page, the rule is own_page: nowhere. A draft has an address too (it is not "nowhere" for being a draft).
        $nowhere = $this->event('No Page', $this->agentId, 'own_page');
        $draft = $this->event('Draft Event', $this->agentId, 'own_page', ['is_public' => 0]);
        [$otherId, $otherUser] = $this->makeAgent();
        $this->givePage($otherId, 'maria-agent');
        $draftOnPage = $this->event('Maria Draft', $otherId, 'own_page', ['is_public' => 0, 'created_by' => $otherUser]);
        $this->as($this->admin);

        $rows = collect($this->getJson('/api/admin/events')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['value' => 'own_page', 'on_main' => false, 'on_agent_page' => false, 'can_change' => false, 'hidden_reason' => 'no_page'], $rows[$nowhere]['placement']);
        $this->assertNull($rows[$nowhere]['public_path'], 'reachable nowhere');
        $this->assertNull($rows[$draft]['public_path']);
        $this->assertSame('/website/maria-agent/events/maria-draft', $rows[$draftOnPage]['public_path'], 'a draft on a page has its address');

        // An agent who is not active: shown nowhere, whatever the placement, and the page slug is still the agent's.
        DB::table('agents')->where('id', $otherId)->update(['status' => 'inactive']);
        $row = collect($this->getJson('/api/admin/events')->json('data'))->firstWhere('id', $draftOnPage);
        $this->assertSame('agent_inactive', $row['placement']['hidden_reason']);
        $this->assertNull($row['public_path']);
        $this->assertSame('maria-agent', $row['agent']['page_slug']);
    }

    // ── The public pages ────────────────────────────────────────────────────

    public function test_the_events_page_lists_company_events_and_the_agent_events_placed_there_and_a_flip_keeps_what_was_chosen(): void
    {
        $this->givePage($this->agentId, 'juan-agent');
        $this->event('Company Summit');
        $this->event('Both Places', $this->agentId, 'both');
        $this->event('Main Only', $this->agentId, 'events_page');
        $this->event('Page Only', $this->agentId, 'own_page');
        $this->event('Private Draft', $this->agentId, 'both', ['is_public' => 0]);
        $this->event('Gone', $this->agentId, 'both', ['status' => 'deleted']);

        $this->assertSame(['company-summit'], $this->listed(), 'under "own page" agents\' events are not on the events page');

        $this->mode('choose');
        $this->assertSame(['both-places', 'company-summit', 'main-only'], $this->listed());

        // Back again: the same events as before, and nothing was rewritten.
        $this->mode('own_page');
        $this->assertSame(['company-summit'], $this->listed());
        $this->assertSame(['both', 'events_page', 'own_page', 'both', 'both'], DB::table('company_events')->whereNotNull('agent_id')->orderBy('id')->pluck('placement')->all());
    }

    public function test_an_agent_who_is_not_active_has_their_events_off_the_events_page_until_they_are_back(): void
    {
        $this->givePage($this->agentId, 'juan-agent');
        $this->event('Both Places', $this->agentId, 'both');
        $this->mode('choose');
        $this->assertSame(['both-places'], $this->listed());

        DB::table('agents')->where('id', $this->agentId)->update(['status' => 'deactivated']);
        $this->assertSame([], $this->listed());
        $this->getJson('/api/events/both-places')->assertNotFound();
        $this->postJson('/api/events/both-places/register', $this->person())->assertNotFound();
        $this->getJson('/api/page/agents/juan-agent/events')->assertNotFound();

        DB::table('agents')->where('id', $this->agentId)->update(['status' => 'active']);
        $this->assertSame(['both-places'], $this->listed());
        $this->getJson('/api/events/both-places')->assertOk();
        $this->postJson('/api/events/both-places/register', $this->person())->assertCreated();

        // A deleted agent is the same.
        DB::table('agents')->where('id', $this->agentId)->update(['deleted_at' => now()]);
        $this->assertSame([], $this->listed());
        $this->getJson('/api/events/both-places')->assertNotFound();
    }

    public function test_an_event_is_answered_at_either_address_while_any_page_shows_it_and_says_where(): void
    {
        $this->givePage($this->agentId, 'juan-agent');
        $this->event('Page Only', $this->agentId, 'own_page');
        $this->event('Company Summit');

        // On the agent's page only: /events/{slug} still answers (the site forwards from it), saying it is not on the events page.
        $shown = $this->getJson('/api/events/page-only')->assertOk()->json('data');
        $this->assertSame(['on_main' => false, 'on_agent_page' => true], $shown['placement']);
        $this->assertSame(['name' => 'Juan Dela Cruz', 'avatar' => 'https://cdn.test/juan.jpg', 'page_slug' => 'juan-agent'], $shown['host']);
        $this->assertSame('/website/juan-agent/events/page-only', $shown['canonical_path']);
        $this->assertSame('/website/juan-agent/events/page-only', $shown['agent_page_path']);
        $this->assertArrayNotHasKey('phone', $shown['host']);
        $this->postJson('/api/events/page-only/register', $this->person())->assertCreated();

        // A company event has no host, is on the events page, and that is its address.
        $company = $this->getJson('/api/events/company-summit')->assertOk()->json('data');
        $this->assertNull($company['host']);
        $this->assertSame(['on_main' => true, 'on_agent_page' => false], $company['placement']);
        $this->assertSame('/events/company-summit', $company['canonical_path']);
        $this->assertNull($company['agent_page_path']);

        // On both: the events page is the canonical address, the page's the second.
        $this->mode('choose');
        DB::table('company_events')->where('slug', 'page-only')->update(['placement' => 'both']);
        $both = $this->getJson('/api/events/page-only')->assertOk()->json('data');
        $this->assertSame(['on_main' => true, 'on_agent_page' => true], $both['placement']);
        $this->assertSame('/events/page-only', $both['canonical_path']);
        $this->assertSame('/website/juan-agent/events/page-only', $both['agent_page_path']);

        // On the events page only: the agent's address is not its own, but the page's slug is still named (the site forwards from it).
        DB::table('company_events')->where('slug', 'page-only')->update(['placement' => 'events_page']);
        $main = $this->getJson('/api/events/page-only')->assertOk()->json('data');
        $this->assertSame(['on_main' => true, 'on_agent_page' => false], $main['placement']);
        $this->assertSame('juan-agent', $main['host']['page_slug']);
        $this->assertSame('/events/page-only', $main['canonical_path']);
        $this->assertNull($main['agent_page_path']);
    }

    public function test_a_deleted_page_takes_an_event_off_it_and_a_restored_one_brings_it_back(): void
    {
        $page = $this->givePage($this->agentId, 'juan-agent');
        $this->event('Page Only', $this->agentId, 'own_page');
        $this->event('Both Places', $this->agentId, 'both');
        $this->mode('choose');

        // Only on a page that is not there: not shown anywhere, so 404 on the page and on the sign-up.
        DB::table('page_builder')->where('id', $page)->update(['deleted_at' => now()]);
        $this->getJson('/api/events/page-only')->assertNotFound();
        $this->postJson('/api/events/page-only/register', $this->person())->assertNotFound();

        // On both: still on the events page, and no longer on the agent's page (which has no slug to name).
        $both = $this->getJson('/api/events/both-places')->assertOk()->json('data');
        $this->assertSame(['on_main' => true, 'on_agent_page' => false], $both['placement']);
        $this->assertNull($both['host']['page_slug']);
        $this->assertSame('/events/both-places', $both['canonical_path']);

        DB::table('page_builder')->where('id', $page)->update(['deleted_at' => null]);
        $this->getJson('/api/events/page-only')->assertOk()->assertJsonPath('data.placement.on_agent_page', true);
        $this->postJson('/api/events/page-only/register', $this->person())->assertCreated();
    }

    /**
     * The events page is listed in SQL (CompanyEvent::scopeOnEventsPage) and each event says where it is shown in PHP
     * (AgentEventPlacement::effective): two statements of one rule, held together here across every combination that changes the
     * answer: the setting, the stored placement (even one that is not a value), the agent's status and whether they were deleted
     * or are not there at all, and the state of their page.
     */
    public function test_the_events_page_listing_and_the_effective_placement_agree_for_every_combination(): void
    {
        $this->event('Company Summit');
        $withPage = [];

        foreach (['active', 'inactive', 'deleted'] as $agentState) {
            foreach (['none', 'live', 'trashed'] as $pageState) {
                [$agent] = $this->makeAgent(['status' => $agentState === 'inactive' ? 'inactive' : 'active', 'deleted_at' => $agentState === 'deleted' ? now() : null]);

                if ($pageState !== 'none') {
                    $page = $this->givePage($agent, "page-{$agentState}-{$pageState}");
                    DB::table('page_builder')->where('id', $page)->update(['deleted_at' => $pageState === 'trashed' ? now() : null]);
                }

                foreach ([null, 'own_page', 'events_page', 'both', 'bogus'] as $placement) {
                    $this->event("E {$agentState} {$pageState} ".($placement ?? 'null'), $agent, $placement);
                }

                if ($agentState === 'active' && $pageState === 'live') {
                    $withPage[] = $agent;
                }
            }
        }

        // An event whose agent is not there at all.
        foreach (['own_page', 'events_page', 'both'] as $placement) {
            $this->event("E missing {$placement}", 99999, $placement);
        }

        $placement = app(AgentEventPlacement::class);

        foreach (['own_page', 'choose'] as $mode) {
            $listed = \App\Models\CompanyEvent::published()->onEventsPage($mode)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $effective = \App\Models\CompanyEvent::published()->withHost()->get()
                ->filter(fn (\App\Models\CompanyEvent $e): bool => $placement->effective($e, $mode)['on_main'])->pluck('id')->map(fn ($id): int => (int) $id)->all();

            $this->assertEqualsCanonicalizing($effective, $listed, "the events page and the effective placement disagree under '{$mode}'");
            $this->assertNotSame([], $listed, 'the company event is always there');
        }

        // Under "choose" the active agents' events placed on the events page are there, and none of the others'.
        $this->assertCount(1 + 3 * 2, \App\Models\CompanyEvent::published()->onEventsPage('choose')->get(), 'the company event, and the events_page and both events of the active agent in each of three page states');

        // The same for an agent's own page, for the agents whose page the public may open.
        foreach ($withPage as $agent) {
            foreach (['own_page', 'choose'] as $mode) {
                $listed = \App\Models\CompanyEvent::published()->onAgentPage($agent, $mode)->pluck('id')->map(fn ($id): int => (int) $id)->all();
                $effective = \App\Models\CompanyEvent::published()->withHost()->where('agent_id', $agent)->get()
                    ->filter(fn (\App\Models\CompanyEvent $e): bool => $placement->effective($e, $mode)['on_agent_page'])->pluck('id')->map(fn ($id): int => (int) $id)->all();

                $this->assertEqualsCanonicalizing($effective, $listed, "an agent's page and the effective placement disagree under '{$mode}'");
                $this->assertNotSame([], $listed);
            }
        }
    }

    // ── The events of one agent's page ──────────────────────────────────────

    public function test_an_agents_page_lists_its_events_upcoming_first_then_past_capped_and_only_the_ones_placed_there(): void
    {
        $this->givePage($this->agentId, 'juan-agent');
        [$otherId] = $this->makeAgent();
        $this->givePage($otherId, 'maria-agent');

        $this->event('Later', $this->agentId, 'own_page', ['starts_at' => '2026-12-20 10:00:00']);
        $this->event('Sooner', $this->agentId, 'own_page', ['starts_at' => '2026-11-20 10:00:00']);
        $this->event('Old One', $this->agentId, 'own_page', ['starts_at' => '2026-10-01 10:00:00']);
        $this->event('Older One', $this->agentId, 'own_page', ['starts_at' => '2026-09-01 10:00:00']);
        $this->event('Draft', $this->agentId, 'own_page', ['is_public' => 0]);
        $this->event('Main Only', $this->agentId, 'events_page', ['starts_at' => '2026-12-01 10:00:00']);
        $this->event('Marias', $otherId, 'own_page');
        $this->event('Company Summit');

        // Under "own page" everything of theirs is on their page, the draft aside (and nobody else's).
        $listed = $this->getJson('/api/page/agents/juan-agent/events')->assertOk();
        $this->assertSame(['sooner', 'main-only', 'later', 'old-one', 'older-one'], $listed->json('data.*.slug'), 'upcoming soonest first, then past newest first');
        $this->assertSame(['page_slug' => 'juan-agent', 'count' => 5], $listed->json('meta'));

        // When agents choose, an event only on the events page is not on the agent's page.
        $this->mode('choose');
        $this->assertSame(['sooner', 'later', 'old-one', 'older-one'], $this->getJson('/api/page/agents/juan-agent/events')->json('data.*.slug'));

        // A page with an event of its own lists it; one that has none lists none; a page that is not there is 404.
        $this->assertSame(['marias'], $this->getJson('/api/page/agents/maria-agent/events')->assertOk()->json('data.*.slug'));
        DB::table('company_events')->where('slug', 'marias')->update(['is_public' => 0]);
        $this->assertSame([], $this->getJson('/api/page/agents/maria-agent/events')->assertOk()->json('data'));
        $this->getJson('/api/page/agents/nobody/events')->assertNotFound();
    }

    public function test_an_agents_page_lists_at_most_24_events(): void
    {
        $this->givePage($this->agentId, 'juan-agent');

        foreach (range(1, 26) as $n) {
            $this->event("Event {$n}", $this->agentId, 'own_page', ['starts_at' => now()->addDays($n)->utc()->format('Y-m-d H:i:s')]);
        }

        $listed = $this->getJson('/api/page/agents/juan-agent/events')->assertOk();
        $this->assertCount(24, $listed->json('data'));
        $this->assertSame(24, $listed->json('meta.count'));
        $this->assertSame('event-1', $listed->json('data.0.slug'));
    }

    public function test_an_agents_page_that_the_public_may_not_open_has_no_events_page_either(): void
    {
        $page = $this->givePage($this->agentId, 'juan-agent');
        $this->event('Open House', $this->agentId, 'own_page');
        $this->getJson('/api/page/agents/juan-agent/events')->assertOk()->assertJsonCount(1, 'data');

        DB::table('agents')->where('id', $this->agentId)->update(['status' => 'inactive']);
        $this->getJson('/api/page/agents/juan-agent/events')->assertNotFound();

        DB::table('agents')->where('id', $this->agentId)->update(['status' => 'active']);
        DB::table('page_builder')->where('id', $page)->update(['deleted_at' => now()]);
        $this->getJson('/api/page/agents/juan-agent/events')->assertNotFound();
    }

    public function test_a_page_whose_slug_is_agent_is_not_taken_for_an_agent_id(): void
    {
        $this->givePage($this->agentId, 'agent');
        $this->event('Open House', $this->agentId, 'own_page');

        $this->getJson('/api/page/agents/agent/events')->assertOk()->assertJsonPath('meta.page_slug', 'agent')->assertJsonCount(1, 'data');
    }

    // ── The site-wide setting ───────────────────────────────────────────────

    public function test_the_setting_is_an_admins_and_answers_a_bare_object(): void
    {
        $this->as($this->agentUser);
        $this->getJson('/api/admin/event-settings')->assertForbidden();
        $this->putJson('/api/admin/event-settings', ['agent_placement' => 'choose'])->assertForbidden();

        $this->as($this->admin);
        $this->assertSame(['agent_placement' => 'own_page'], $this->getJson('/api/admin/event-settings')->assertOk()->json(), 'it ships on "own page"');
        $this->assertSame(['agent_placement' => 'choose'], $this->putJson('/api/admin/event-settings', ['agent_placement' => 'choose'])->assertOk()->json());
        $this->assertSame(['agent_placement' => 'choose'], $this->getJson('/api/admin/event-settings')->json());

        foreach ([['agent_placement' => 'everywhere'], [], ['agent_placement' => null]] as $bad) {
            $this->putJson('/api/admin/event-settings', $bad)->assertStatus(422)->assertJsonValidationErrors('agent_placement');
        }

        $this->assertSame('choose', DB::table('settings')->where('key', AgentEventPlacement::KEY)->value('value'));
    }

    public function test_a_change_of_the_setting_is_on_record_and_tells_the_site_once_and_no_change_does_neither(): void
    {
        config(['services.frontend.url' => 'https://site.test', 'services.frontend.revalidation_secret' => 'secret']);
        Http::fake();
        $this->as($this->admin);

        $this->putJson('/api/admin/event-settings', ['agent_placement' => 'choose'])->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['tags'] === ['company-events', 'agent-events']);

        $audit = DB::table('audits')->where('source', 'event_settings')->sole();
        $this->assertSame('system', $audit->category);
        $this->assertSame($this->admin, (int) $audit->user_id);
        $this->assertStringContainsString('agents choose', (string) $audit->description);
        $this->assertSame(['agent_placement' => 'own_page'], json_decode((string) $audit->old_values, true));
        $this->assertSame(['agent_placement' => 'choose'], json_decode((string) $audit->new_values, true));

        // The same value again changes nothing: no second record, no second purge.
        $this->putJson('/api/admin/event-settings', ['agent_placement' => 'choose'])->assertOk();
        Http::assertSentCount(1);
        $this->assertSame(1, DB::table('audits')->where('source', 'event_settings')->count());
    }

    // ── The site's cache: one purge for a write, and the lists when many events move ──

    public function test_an_agents_event_write_purges_once_with_its_pages_tag_and_a_company_events_does_not_carry_one(): void
    {
        config(['services.frontend.url' => 'https://site.test', 'services.frontend.revalidation_secret' => 'secret']);
        Http::fake();
        $this->givePage($this->agentId, 'juan-agent');

        $this->as($this->agentUser);
        $made = $this->postJson('/api/agent/events', $this->basic())->assertCreated()->json('data');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['tags'] === ['company-events', 'company-event-open-house', 'agent-events-juan-agent'] && $request['slug'] === 'events/open-house');

        $this->patchJson('/api/agent/events/'.$made['id'], ['place' => 'Lahug'])->assertOk();
        Http::assertSentCount(2);

        $this->as($this->admin);
        $this->postJson('/api/admin/events', $this->basic(['title' => 'Company Summit']))->assertCreated();
        Http::assertSentCount(3);
        Http::assertSent(fn ($request): bool => $request['tags'] === ['company-events', 'company-event-company-summit']);
    }

    public function test_a_photo_added_or_removed_in_the_editor_tells_the_site_once_and_names_the_agents_page(): void
    {
        config(['services.frontend.url' => 'https://site.test', 'services.frontend.revalidation_secret' => 'secret']);
        Http::fake();
        Storage::fake('s3');
        $this->givePage($this->agentId, 'juan-agent');
        $mine = $this->event('Open House', $this->agentId, 'own_page');
        $company = $this->event('Company Summit');

        // The agent's own photo: the list on their page (a ten minute window) is told, in the same single POST as for any other write.
        $this->as($this->agentUser);
        $photo = $this->postJson('/api/agent/events/photos', ['event_id' => $mine, 'photo' => UploadedFile::fake()->image('a.jpg', 800, 600)])->assertCreated()->json('data.id');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['tags'] === ['company-events', 'company-event-open-house', 'agent-events-juan-agent'] && $request['slug'] === 'events/open-house');

        $this->deleteJson("/api/agent/events/photos/{$photo}")->assertOk();
        Http::assertSentCount(2);

        // A company event's photo is told the same way, without an agent's page.
        $this->as($this->admin);
        $this->postJson('/api/admin/events/photos', ['event_id' => $company, 'photo' => UploadedFile::fake()->image('b.jpg', 800, 600)])->assertCreated();
        Http::assertSentCount(3);
        Http::assertSent(fn ($request): bool => $request['tags'] === ['company-events', 'company-event-company-summit']);

        // A refused upload (not an image) tells nobody.
        $this->postJson('/api/admin/events/photos', ['event_id' => $company, 'photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])->assertStatus(422);
        Http::assertSentCount(3);
    }

    public function test_a_page_that_is_deleted_or_restored_and_an_agent_who_changes_status_purge_the_lists_of_agents_events(): void
    {
        config(['services.frontend.url' => 'https://site.test', 'services.frontend.revalidation_secret' => 'secret']);
        Http::fake();
        $page = $this->givePage($this->agentId, 'juan-agent');
        $this->as($this->admin);

        $listsPurged = fn (): int => Http::recorded(fn ($request): bool => $request['tags'] === ['company-events', 'agent-events'])->count();

        $this->deleteJson("/api/page/agents/{$page}")->assertOk();
        $this->assertSame(1, $listsPurged());

        $this->postJson("/api/page/agents/{$page}/restore")->assertOk();
        $this->assertSame(2, $listsPurged());

        // Deactivating (or reactivating) an agent: the place their status really changes for the admin, Claude and a reactivation.
        app(AgentStatusEffects::class)->afterChange(Agent::query()->findOrFail($this->agentId));
        $this->assertSame(3, $listsPurged());
    }
}
