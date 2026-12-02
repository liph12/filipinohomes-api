<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpInstructions;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Models\McpConnection;
use App\Models\Setting;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpOAuth\OAuthClients;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * What the AI may do beyond reading numbers: the switches (Capability, CapabilitySwitch), the record of a switch being
 * moved, and the one place a link to the website is built (McpLinks).
 */
class McpCapabilityTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->createExecutiveReportTables();

        // A System Logs row has more columns than the report's fixture keeps.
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

        $this->adminId = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
    }

    public function test_a_capability_is_listed_for_the_admin_only_once_a_tool_is_built_on_it(): void
    {
        $this->assertSame([Capability::More, Capability::Records, Capability::Actions], Capability::shippedOnes());
        $this->assertSame(['fh_agent_status_prepare', 'fh_inquiry_moderation_prepare', 'fh_reactivation_prepare', 'fh_event_prepare', 'fh_actions', 'my_event_prepare', 'event_cover_upload_link', 'event_cover_photo', 'event_cover_from_app', 'my_save_reply_draft', 'my_listing_change_prepare', 'my_actions'], Capability::Actions->tools());
        $this->assertSame(['fh_site_guide', 'fh_find', 'fh_today', 'fh_system_status'], Capability::More->tools());
        $this->assertSame('fhmcp.cap.more', Capability::More->key());
        $this->assertSame('More answers', Capability::More->title());

        foreach (Capability::cases() as $capability) {
            $this->assertNotSame('', $capability->summary());
        }
    }

    public function test_every_switch_starts_off_for_everyone(): void
    {
        foreach (Capability::cases() as $capability) {
            $this->assertSame('off', CapabilitySwitch::mode($capability));

            foreach (McpRole::cases() as $role) {
                $this->assertFalse(CapabilitySwitch::allows($capability, $role));
            }
        }
    }

    public function test_the_config_says_where_a_switch_starts_until_someone_sets_it(): void
    {
        config(['fhmcp.capabilities.more' => 'admins']);

        $this->assertSame('admins', CapabilitySwitch::mode(Capability::More));
        $this->assertTrue(CapabilitySwitch::allows(Capability::More, McpRole::Admin));
        $this->assertFalse(CapabilitySwitch::allows(Capability::More, McpRole::Agent));

        // The database wins over the config, and a mode nobody knows is off.
        Setting::set(Capability::More->key(), 'on');
        $this->assertSame('on', CapabilitySwitch::mode(Capability::More));

        Setting::set(Capability::More->key(), 'everybody');
        $this->assertSame('off', CapabilitySwitch::mode(Capability::More));
    }

    public function test_admins_only_lets_an_admin_in_and_everyone_lets_every_role_in(): void
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS);

        $this->assertTrue(CapabilitySwitch::allows(Capability::More, McpRole::Admin));
        $this->assertFalse(CapabilitySwitch::allows(Capability::More, McpRole::TeamLeader));
        $this->assertFalse(CapabilitySwitch::allows(Capability::More, McpRole::Agent));

        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ON);

        foreach (McpRole::cases() as $role) {
            $this->assertTrue(CapabilitySwitch::allows(Capability::More, $role));
        }

        // One capability's switch is not another's.
        $this->assertFalse(CapabilitySwitch::allows(Capability::Records, McpRole::Admin));
        $this->assertFalse(CapabilitySwitch::allows(Capability::Actions, McpRole::Admin));
    }

    public function test_the_records_and_the_changes_are_claudes_alone_and_the_answers_about_the_website_are_any_ais(): void
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ON);
        CapabilitySwitch::set(Capability::Records, CapabilitySwitch::ON);
        CapabilitySwitch::set(Capability::Actions, CapabilitySwitch::ON);

        // A key, and a person who signed in through Claude: offered all of it.
        foreach ([null, OAuthClients::HOSTED, OAuthClients::LOOPBACK] as $client) {
            request()->attributes->set('mcp.connection', $client === null ? null : (new McpConnection)->forceFill(['client_id' => $client]));

            foreach (Capability::cases() as $capability) {
                $this->assertTrue(CapabilitySwitch::allows($capability, McpRole::Agent), ($client ?? 'key').' '.$capability->value);
            }
        }

        // A person who signed in through ChatGPT: only what is not personal data.
        request()->attributes->set('mcp.connection', (new McpConnection)->forceFill(['client_id' => OAuthClients::CHATGPT]));

        $this->assertTrue(CapabilitySwitch::allows(Capability::More, McpRole::Admin));
        $this->assertFalse(CapabilitySwitch::allows(Capability::Records, McpRole::Admin));
        $this->assertFalse(CapabilitySwitch::allows(Capability::Actions, McpRole::Admin));
        $this->assertSame('on', CapabilitySwitch::mode(Capability::Records), 'the switch itself is untouched');

        request()->attributes->remove('mcp.connection');
    }

    public function test_moving_a_switch_puts_who_and_from_what_to_what_on_record_and_leaving_it_does_not(): void
    {
        $admin = User::query()->findOrFail($this->adminId);

        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS, $admin);
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS, $admin);
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ON, $admin);

        $rows = DB::table('audits')->orderBy('id')->get();

        $this->assertCount(2, $rows, 'only a change is on record');
        $this->assertSame('system', $rows[0]->category);
        $this->assertSame('mcp_switch', $rows[0]->source);
        $this->assertSame($this->adminId, (int) $rows[0]->user_id);
        $this->assertSame('The Boss', $rows[0]->user_name);
        $this->assertSame('AI access: More answers', $rows[0]->subject_label);
        $this->assertSame('"More answers" for AI assistants was moved from Off to Admins only.', $rows[0]->description);
        $this->assertSame('"More answers" for AI assistants was moved from Admins only to Everyone.', $rows[1]->description);
        $this->assertSame(['setting' => 'fhmcp.cap.more', 'mode' => 'Everyone'], json_decode((string) $rows[1]->new_values, true));
    }

    public function test_a_switch_that_cannot_be_recorded_still_moves(): void
    {
        Schema::drop('audits');

        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ON);

        $this->assertSame('on', CapabilitySwitch::mode(Capability::More));
    }

    public function test_the_server_tells_an_agent_of_their_own_records_only_while_leads_and_inquiries_is_on_for_everyone(): void
    {
        $agent = User::query()->findOrFail($this->makeUser(self::AGENT));
        $this->makeAgentRowFor($agent);
        $admin = User::query()->findOrFail($this->adminId);

        $off = McpInstructions::for($agent);
        $this->assertStringNotContainsString('my_inbox', $off);

        // Admins only: the admin is told of the admin tools, the agent of nothing.
        CapabilitySwitch::set(Capability::Records, CapabilitySwitch::ADMINS);
        $this->assertSame($off, McpInstructions::for($agent));
        $this->assertStringContainsString('fh_leads', McpInstructions::for($admin));
        $this->assertStringNotContainsString('my_inbox', McpInstructions::for($admin));

        CapabilitySwitch::set(Capability::Records, CapabilitySwitch::ON);
        $on = McpInstructions::for($agent);
        $this->assertStringContainsString('my_inbox', $on);
        $this->assertStringContainsString('my_find_listings', $on);
        $this->assertStringContainsString('never given a client\'s phone number', $on);
        $this->assertStringNotContainsString('team_inbox', $on, 'a team is a team leader\'s');
        $this->assertStringNotContainsString('fh_leads', $on);
    }

    public function test_the_server_tells_an_admin_about_more_answers_only_while_the_switch_lets_them_have_them(): void
    {
        $admin = User::query()->findOrFail($this->adminId);
        $agent = User::query()->findOrFail($this->makeUser(self::AGENT));
        $this->makeAgentRowFor($agent);

        $off = McpInstructions::for($admin);
        $this->assertStringNotContainsString('fh_site_guide', $off);
        $this->assertStringNotContainsString('fh_today', $off);

        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS);

        $on = McpInstructions::for($admin);
        $this->assertStringContainsString('fh_site_guide', $on);
        $this->assertStringContainsString('fh_find', $on);
        $this->assertStringContainsString('fh_today', $on);
        $this->assertStringStartsWith(explode("\n", $off)[0], $on, 'what everyone is told comes first, unchanged');

        // Nobody else is told of tools they are not shown, whatever the switch says.
        $this->assertSame($off, McpInstructions::for($agent));
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ON);
        $this->assertSame($off, McpInstructions::for($agent));
        $this->assertStringContainsString('fh_today', McpInstructions::for($admin));

        // Nobody signed in is told nothing of it.
        $this->assertSame($off, McpInstructions::for(null));
    }

    private function makeAgentRowFor(User $user): void
    {
        DB::table('agents')->insert(['user_id' => $user->id, 'first_name' => 'A', 'last_name' => 'Gent', 'status' => 'active', 'region' => 'cebu', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_links_are_built_on_the_websites_own_address_and_nowhere_else(): void
    {
        config(['fhmcp.consent_url' => 'https://example.test/connect/claude']);

        $this->assertSame('https://example.test', McpLinks::site());
        $this->assertSame('https://example.test/some-listing-slug', McpLinks::listing('some-listing-slug'));
        $this->assertSame('https://example.test/agents/maria-santos-12', McpLinks::agent('maria-santos-12'));
        $this->assertSame('https://example.test/projects/mantra', McpLinks::project('mantra'));
        $this->assertSame('https://example.test/inbox/some-listing-slug-77', McpLinks::thread('some-listing-slug', 77));
        $this->assertSame('https://example.test/inbox/chat-77', McpLinks::thread(null, 77));
        $this->assertSame('https://example.test/admin/create-listing?edit=5', McpLinks::listingEdit(McpRole::Admin, 5));
        $this->assertSame('https://example.test/agent/create-listing?edit=5', McpLinks::listingEdit(McpRole::TeamLeader, 5));
        $this->assertSame('https://example.test/admin/agents/9', McpLinks::agentPage(McpRole::Admin, 9));

        // A local setup that points the consent page at its own website points every link too.
        config(['fhmcp.consent_url' => 'http://localhost:3131/connect/claude']);
        $this->assertSame('http://localhost:3131/x', McpLinks::listing('x'));

        // A slug is one path segment: it cannot add one, or a query.
        $this->assertSame('http://localhost:3131/a%2Fb%3Fc', McpLinks::listing('a/b?c'));
    }
}
