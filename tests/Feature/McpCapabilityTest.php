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
        $this->assertSame([Capability::More, Capability::Records, Capability::Actions, Capability::Replies], Capability::shippedOnes());
        $this->assertSame(['my_reply_prepare', 'my_reply_confirm', 'inquiry_reply_from_app'], Capability::Replies->tools());
        $this->assertSame('fhmcp.cap.replies', Capability::Replies->key());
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
        CapabilitySwitch::set(Capability::Replies, CapabilitySwitch::ON);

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
        $this->assertFalse(CapabilitySwitch::allows(Capability::Replies, McpRole::Admin));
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

    public function test_everyone_is_told_to_show_the_link_of_every_record_once_and_the_first_line_is_as_it_was(): void
    {
        $admin = User::query()->findOrFail($this->adminId);
        $agent = User::query()->findOrFail($this->makeUser(self::AGENT));
        $this->makeAgentRowFor($agent);

        $rule = 'Links: every record these tools return (a listing, an agent, an inquiry, a lead, an event, a team) comes with a `link`';

        // Whoever connects, and with every switch off: the rule is in what everyone is told.
        foreach (['nobody signed in' => null, 'an admin' => $admin, 'an agent' => $agent] as $who => $user) {
            $text = McpInstructions::for($user);

            $this->assertSame('Filipino Homes reporting, read-only.', explode("\n", $text)[0], "{$who}: the first line is unchanged");
            $this->assertSame(1, substr_count($text, $rule), "{$who} is told the rule once");
        }

        // The whole paragraph: what to show, where, and what never to do.
        preg_match('/^Links: .*$/m', McpInstructions::for(null), $found);
        $paragraph = $found[0] ?? '';

        foreach (['clickable link', 'name or code', 'in tables and lists too', 'Never leave the links out', 'never build or guess an address', 'has no page to open'] as $phrase) {
            $this->assertStringContainsString($phrase, $paragraph);
        }

        // It is told to everyone, so it names no tool of any role: nobody learns of a tool they are not shown.
        $this->assertDoesNotMatchRegularExpression('/\b(?:fh|my|team)_[a-z]/', $paragraph);
        $this->assertStringNotContainsString('admin', strtolower($paragraph));

        // With every switch open it is still said once: the sentence the admin's section used to carry is gone.
        foreach (Capability::cases() as $capability) {
            CapabilitySwitch::set($capability, CapabilitySwitch::ON);
        }

        foreach ([$admin, $agent] as $user) {
            $text = McpInstructions::for($user);

            $this->assertSame(1, substr_count($text, $rule));
            $this->assertStringNotContainsString('Every answer about a record has a link to its page', $text);
            $this->assertStringStartsWith('Filipino Homes reporting', $text);
        }
    }

    public function test_everyone_is_told_how_to_write_an_answer_in_plain_business_language_once_and_the_first_line_is_as_it_was(): void
    {
        $admin = User::query()->findOrFail($this->adminId);
        $agent = User::query()->findOrFail($this->makeUser(self::AGENT));
        $this->makeAgentRowFor($agent);

        $opening = 'How to write: answer the way a professional assistant to a real-estate business owner or agent would, in plain business language.';

        // Whoever connects, and with every switch off: it is in what everyone is told, after the first line, which is unchanged.
        foreach (['nobody signed in' => null, 'an admin' => $admin, 'an agent' => $agent] as $who => $user) {
            $text = McpInstructions::for($user);

            $this->assertSame('Filipino Homes reporting, read-only.', explode("\n", $text)[0], "{$who}: the first line is unchanged");
            $this->assertSame(1, substr_count($text, $opening), "{$who} is told how to write once");
            // The sentence the wider instructions are built on is still there to be built on.
            $this->assertStringContainsString('What you cannot do: change, create, delete, send or approve anything', $text);
        }

        preg_match('/^How to write: .*$/m', McpInstructions::for(null), $found);
        $paragraph = $found[0] ?? '';

        // What it asks for: the answer first, plain words, and nothing of how the answer was made.
        foreach ([
            'Lead with the answer, then the few details that matter, then what to do next',
            'a short table only when listing several records',
            'Never mention tool names, field or column names, record ids or internal codes the person did not ask for',
            'a listing\'s code only where that is how they refer to the listing',
            'or how the answer was found',
            '"not visible to the public yet"',
            '"waiting for your confirmation on the website"',
            'never "hidden", "draft", "is_public", "slug" or "payload"',
            'Never invent a fact to sound smooth',
            'say so kindly and say the one thing to do',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $paragraph);
        }

        // One short paragraph, told to everyone: it names no tool of any role, and says nothing about the assistant itself.
        $this->assertLessThan(900, strlen($paragraph));
        $this->assertDoesNotMatchRegularExpression('/\b(?:fh|my|team)_[a-z]/', $paragraph);
        $this->assertDoesNotMatchRegularExpression('/\b(?:Claude|ChatGPT|AI|model|admin)\b/i', $paragraph);

        // With every switch open it is still said once, and still before what each role is told of its own tools.
        foreach (Capability::cases() as $capability) {
            CapabilitySwitch::set($capability, CapabilitySwitch::ON);
        }

        foreach ([$admin, $agent] as $user) {
            $text = McpInstructions::for($user);

            $this->assertSame(1, substr_count($text, $opening));
            $this->assertStringStartsWith('Filipino Homes reporting', $text);
            $this->assertLessThan(strpos($text, 'What you cannot do'), strpos($text, $opening));
        }
    }

    public function test_the_whole_list_of_an_agents_or_a_towns_listings_is_pointed_to_the_records_tool_of_each_role(): void
    {
        $admin = User::query()->findOrFail($this->adminId);
        $agent = User::query()->findOrFail($this->makeUser(self::AGENT));
        $this->makeAgentRowFor($agent);

        // Told with the records, so only while "Leads and inquiries" lets the person in.
        $this->assertStringNotContainsString('listings.total', McpInstructions::for($admin));
        $this->assertStringNotContainsString('listings.total', McpInstructions::for($agent));

        CapabilitySwitch::set(Capability::Records, CapabilitySwitch::ON);

        $told = McpInstructions::for($admin);
        $this->assertStringContainsString('ask fh_metric_records for listings.total', $told);
        $this->assertStringContainsString('with agent_id and city_id', $told);
        $this->assertStringContainsString('a link on each row', $told);

        $own = McpInstructions::for($agent);
        $this->assertStringContainsString('ask my_metric_records for listings.total with city_id', $own);
        $this->assertStringNotContainsString('fh_metric_records', $own);
        $this->assertStringNotContainsString('team_metric_records', $own, 'the team\'s is a team leader\'s');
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
        // One listing open to read, whatever its visibility: an admin's audit view, and a team leader's for the team.
        $this->assertSame('https://example.test/admin/listing-audit-queue?listing=5', McpLinks::listingView(McpRole::Admin, 5));
        $this->assertSame('https://example.test/agent/listing-audit-queue?listing=5', McpLinks::listingView(McpRole::TeamLeader, 5));
        // A team has no page of its own: the Agents page, narrowed to it.
        $this->assertSame('https://example.test/admin/agents-teams/agents?team_id=3&team_name=Alpha%20Cebu', McpLinks::adminTeamAgents(3, 'Alpha Cebu'));
        $this->assertSame('https://example.test/admin/agents-teams/agents?team_id=3', McpLinks::adminTeamAgents(3));

        // A local setup that points the consent page at its own website points every link too.
        config(['fhmcp.consent_url' => 'http://localhost:3131/connect/claude']);
        $this->assertSame('http://localhost:3131/x', McpLinks::listing('x'));

        // A slug is one path segment: it cannot add one, or a query.
        $this->assertSame('http://localhost:3131/a%2Fb%3Fc', McpLinks::listing('a/b?c'));
    }
}
