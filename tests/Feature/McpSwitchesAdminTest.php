<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesListingDraftTables;
use Tests\TestCase;

/**
 * The switches under System Settings > AI access that are about what the AI may do (docs/mcp.md, "What the AI can
 * do"): admins only, a list that says what each opens, and every move of any switch on that card (the sign-in
 * master, ChatGPT's, prepared listings, these) put on record with who and from what to what.
 */
class McpSwitchesAdminTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesListingDraftTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila'));
        $this->createExecutiveReportTables();
        $this->createListingDraftTables();
        // The sign-in switch's page also counts the connections people hold.
        (require database_path('migrations/2026_11_24_000004_create_mcp_oauth_tables.php'))->up();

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

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
        $this->id['secretary'] = $this->makeUser(self::SECRETARY, ['name' => 'Sec']);
        $this->id['editor'] = $this->makeUser(self::EDITOR, ['name' => 'Ed']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    /** @return list<object> */
    private function audits(): array
    {
        return DB::table('audits')->orderBy('id')->get()->all();
    }

    public function test_only_an_admin_can_reach_the_list_or_a_switch(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/admin/mcp-capabilities')->assertUnauthorized();

        foreach (['u1', 'secretary', 'editor'] as $who) {
            $this->as($this->id[$who]);
            $this->getJson('/api/admin/mcp-capabilities')->assertForbidden();
            $this->putJson('/api/admin/mcp-capabilities/more', ['mode' => 'on'])->assertForbidden();
        }

        $this->assertSame('off', CapabilitySwitch::mode(Capability::More));
        $this->assertSame([], $this->audits());
    }

    public function test_the_list_has_each_capability_that_has_tools_with_its_switch_and_use(): void
    {
        DB::table('mcp_calls')->insert([
            ['user_id' => $this->id['admin'], 'role' => 'admin', 'tool' => 'fh_find', 'outcome' => 'ok', 'created_at' => now()->subDay()],
            ['user_id' => $this->id['admin'], 'role' => 'admin', 'tool' => 'fh_find', 'outcome' => 'ok', 'created_at' => now()->subDays(8)],
            ['user_id' => $this->id['admin'], 'role' => 'admin', 'tool' => 'fh_metric', 'outcome' => 'ok', 'created_at' => now()->subDay()],
            ['user_id' => $this->id['admin'], 'role' => 'admin', 'tool' => 'fh_today', 'outcome' => 'denied', 'created_at' => now()->subDay()],
        ]);

        $this->as($this->id['admin']);

        $rows = $this->getJson('/api/admin/mcp-capabilities')->assertOk()->json('data');

        // Each capability that has a tool built on it (all four do now).
        $this->assertSame(['more', 'records', 'actions', 'replies'], array_column($rows, 'key'));
        $this->assertSame('Changes', $rows[2]['title']);
        $this->assertSame(Capability::Actions->tools(), $rows[2]['tools']);
        $this->assertSame('off', $rows[2]['mode']);
        $this->assertSame(0, $rows[2]['calls_7d']);
        $this->assertSame('Leads and inquiries', $rows[1]['title']);
        $this->assertSame(Capability::Records->tools(), $rows[1]['tools']);
        $this->assertContains('my_inbox', $rows[1]['tools']);
        $this->assertContains('team_today', $rows[1]['tools']);
        $this->assertSame(0, $rows[1]['calls_7d']);
        $this->assertSame('more', $rows[0]['key']);
        $this->assertSame('More answers', $rows[0]['title']);
        $this->assertSame('off', $rows[0]['mode']);
        $this->assertSame(['fh_site_guide', 'fh_find', 'fh_today', 'fh_system_status'], $rows[0]['tools']);
        $this->assertSame(1, $rows[0]['calls_7d'], 'only its own tools, only the last seven days, and not a call to a tool that was not offered');
        $this->assertNotSame('', $rows[0]['summary']);
        $this->assertSame(Capability::Actions->tools(), $rows[2]['tools']);
        $this->assertContains('fh_agent_status_prepare', $rows[2]['tools']);
        $this->assertSame('off', $rows[2]['mode']);
    }

    public function test_an_admin_moves_a_switch_and_it_is_on_record_once_per_move(): void
    {
        $this->as($this->id['admin']);

        $this->putJson('/api/admin/mcp-capabilities/more', ['mode' => 'admins'])->assertOk()->assertJsonPath('data.mode', 'admins');
        $this->putJson('/api/admin/mcp-capabilities/more', ['mode' => 'admins'])->assertOk();
        $this->putJson('/api/admin/mcp-capabilities/more', ['mode' => 'on'])->assertOk()->assertJsonPath('data.mode', 'on');

        $this->assertSame('on', CapabilitySwitch::mode(Capability::More));

        $rows = $this->audits();
        $this->assertCount(2, $rows);
        $this->assertSame($this->id['admin'], (int) $rows[0]->user_id);
        $this->assertSame('The Boss', $rows[0]->user_name);
        $this->assertSame('admin', $rows[0]->user_role);
        $this->assertSame('system', $rows[0]->category);
        $this->assertStringContainsString('from Off to Admins only', (string) $rows[0]->description);
        $this->assertStringContainsString('from Admins only to Everyone', (string) $rows[1]->description);
    }

    public function test_an_unknown_capability_and_a_mode_nobody_knows_are_refused(): void
    {
        $this->as($this->id['admin']);

        $this->putJson('/api/admin/mcp-capabilities/nonsense', ['mode' => 'on'])->assertNotFound();
        $this->putJson('/api/admin/mcp-capabilities/more', ['mode' => 'everybody'])->assertUnprocessable();
        $this->putJson('/api/admin/mcp-capabilities/more', [])->assertUnprocessable();

        $this->assertSame('off', CapabilitySwitch::mode(Capability::More));
        $this->assertSame('off', CapabilitySwitch::mode(Capability::Records));
        $this->assertSame('off', CapabilitySwitch::mode(Capability::Actions));
        $this->assertSame([], $this->audits());
    }

    public function test_the_sign_in_page_is_given_the_link_for_the_owner_of_a_claude_workspace(): void
    {
        config(['fhmcp.public_url' => 'https://api.example.test']);
        $this->as($this->id['admin']);

        $link = $this->getJson('/api/admin/mcp-oauth')->assertOk()->json('owner_link');

        $this->assertStringStartsWith('https://claude.ai/admin-settings/connectors?modal=add-custom-connector&connectorName=Filipino%20Homes&connectorUrl=', $link);
        $this->assertStringContainsString(rawurlencode('https://api.example.test/mcp/filipinohomes'), $link);
    }

    public function test_every_other_switch_on_the_card_is_on_record_too(): void
    {
        $this->as($this->id['admin']);

        $this->putJson('/api/admin/mcp-oauth', ['mode' => 'admins'])->assertOk();
        $this->putJson('/api/admin/mcp-oauth', ['mode' => 'admins'])->assertOk();
        $this->putJson('/api/admin/mcp-oauth/providers/chatgpt', ['mode' => 'admins'])->assertOk();
        $this->putJson('/api/admin/mcp-drafts', ['mode' => 'on'])->assertOk();

        $descriptions = array_map(fn (object $row): string => (string) $row->description, $this->audits());

        $this->assertSame([
            '"People connect their own AI" for AI assistants was moved from Off to Admins only.',
            '"ChatGPT" for AI assistants was moved from Off to Admins only.',
            '"Claude prepares listings" for AI assistants was moved from Off to Everyone.',
        ], $descriptions);

        foreach ($this->audits() as $row) {
            $this->assertSame($this->id['admin'], (int) $row->user_id);
            $this->assertSame('mcp_switch', $row->source);
        }
    }
}
