<?php

namespace Tests\Feature;

use App\Mcp\Servers\FilipinoHomesServer;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpOutput;
use App\Mcp\Support\SiteKnowledge;
use App\Mcp\Tools\Admin\FhSiteGuide;
use App\Mcp\Tools\FhTool;
use App\Models\Agent;
use App\Models\CompanyEvent;
use App\Models\User;
use App\Services\FhOne\BreakdownService;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\Reports\Executive\MetricRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Laravel\Mcp\Server\Attributes\Name;
use ReflectionClass;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The guide to how the admin website works (fh_site_guide, App\Mcp\Support\SiteKnowledge): who is offered it, that
 * every topic answers inside its size, that every page it names is a page of the website and every link is on the
 * website's own address, that no contact detail is anywhere in it, and that what it says it reads from the code.
 *
 * Runs on the Executive Report's fixture (seedExecutiveScenario()): "admin" is an admin, a1 leads team Alpha (a team
 * leader) and a3 is a plain agent.
 */
class FhSiteGuideTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    private const TOOL = 'fh_site_guide';

    /** What an index may weigh, and a topic: the sizes the guide is written to. */
    private const INDEX_BYTES = 3 * 1024;

    private const TOPIC_BYTES = 6 * 1024;

    /** @var array<string, int> */
    private array $id = [];

    private string $adminKey;

    private string $leaderKey;

    private string $agentKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');

        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila'));
        $this->createExecutiveReportTables();

        foreach (['2026_11_24_000001_create_mcp_keys_and_calls_tables.php', '2026_11_24_000002_add_who_to_mcp_keys_table.php', '2026_11_24_000003_let_mcp_keys_be_permanent.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);

        $this->adminKey = $this->keyFor($this->id['admin']);
        $this->leaderKey = $this->keyFor($this->id['u1']);
        $this->agentKey = $this->keyFor($this->id['u3']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function keyFor(int $userId): string
    {
        return McpKeys::issue(User::query()->findOrFail($userId), 'test')['key'];
    }

    private function rpc(string $method, array $params = [], ?string $key = null): TestResponse
    {
        // Each call is its own request: no one stays signed in from the one before.
        $this->app['auth']->forgetGuards();

        $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18'];

        if ($key !== null) {
            $headers['Authorization'] = 'Bearer '.$key;
        }

        return $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === [] ? [] : ['params' => $params]), $headers);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{rpc_error: string|null, is_error: bool, text: string, data: array<string, mixed>|null}
     */
    private function tool(string $tool, array $arguments, string $key): array
    {
        $response = $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $key);
        $text = (string) $response->json('result.content.0.text');

        return [
            'rpc_error' => $response->json('error.message'),
            'is_error' => (bool) $response->json('result.isError'),
            'text' => $text,
            'data' => json_decode($text, true),
        ];
    }

    /** @return list<string> */
    private function toolsFor(string $key): array
    {
        $names = collect($this->rpc('tools/list', [], $key)->json('result.tools'))->pluck('name')->all();
        sort($names);

        return $names;
    }

    /**
     * Whether a call was turned away: a tool that is not offered to the caller is not there to be called.
     *
     * @param  array{rpc_error: string|null, is_error: bool}  $answer
     */
    private function refused(array $answer): bool
    {
        return $answer['is_error'] || $answer['rpc_error'] !== null;
    }

    /** One topic, as an admin's AI is given it. */
    private function guide(?string $topic = null): array
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS);

        $answer = $this->tool(self::TOOL, $topic === null ? [] : ['topic' => $topic], $this->adminKey);

        $this->assertNull($answer['rpc_error'], (string) $answer['rpc_error']);
        $this->assertFalse($answer['is_error'], $answer['text']);

        return $answer;
    }

    /** @return list<string> the page routes of the website's admin side, as `npm run routes:admin` lists them */
    private function websiteRoutes(): array
    {
        $json = json_decode((string) file_get_contents(base_path('tests/Fixtures/admin-routes.json')), true);

        $this->assertIsArray($json);
        $this->assertNotEmpty($json['generated_by'], 'the file says what made it');
        $this->assertIsArray($json['paths']);

        return $json['paths'];
    }

    /**
     * Whether the website serves this address. A route is found as it is written; a dynamic one ("/admin/agents/[id]")
     * also takes any value in its place, unless the script listed the values it accepts as pages of their own (a hub's
     * tiles): then only those are pages, and a tile that was renamed is missed here instead of passing as "any value".
     *
     * @param  list<string>  $routes
     */
    private function served(string $path, array $routes): bool
    {
        if (in_array($path, $routes, true)) {
            return true;
        }

        $wanted = explode('/', $path);

        foreach ($routes as $route) {
            $segments = explode('/', $route);

            if (count($segments) !== count($wanted) || ! str_contains($route, '[') || str_contains($route, '[[')) {
                continue;
            }

            // A hub's [tile] page: its ids are listed as pages of their own, so it is not a wildcard.
            $parent = implode('/', array_slice($segments, 0, -1)).'/';
            $expanded = array_filter($routes, fn (string $other): bool => str_starts_with($other, $parent) && ! str_contains($other, '[') && substr_count($other, '/') === count($segments) - 1);

            if ($expanded !== []) {
                continue;
            }

            foreach ($segments as $i => $segment) {
                if (preg_match('/^\[[A-Za-z0-9_]+\]$/', $segment) !== 1 && $segment !== $wanted[$i]) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /** @return list<array<string, mixed>> every topic in full */
    private function everyTopic(): array
    {
        return array_map(SiteKnowledge::topic(...), SiteKnowledge::keys());
    }

    // ── Who is offered it ───────────────────────────────────────────────────

    public function test_with_the_switch_off_the_guide_is_not_listed_and_cannot_be_called_by_anyone(): void
    {
        $this->assertSame('off', CapabilitySwitch::mode(Capability::More));
        $before = DB::table('mcp_calls')->count();

        foreach (['an admin' => $this->adminKey, 'a team leader' => $this->leaderKey, 'an agent' => $this->agentKey] as $who => $key) {
            $this->assertNotContains(self::TOOL, $this->toolsFor($key), $who);
            $this->assertTrue($this->refused($this->tool(self::TOOL, [], $key)), $who);
        }

        // Nothing ran, so nothing is on record as run: the three attempts are on record as denied (RecordedCallTool).
        $this->assertSame($before + 3, DB::table('mcp_calls')->count());
        $this->assertSame(['denied', 'denied', 'denied'], DB::table('mcp_calls')->orderByDesc('id')->limit(3)->pluck('outcome')->all());
    }

    public function test_for_admins_only_an_admin_is_offered_it_and_a_team_leader_and_an_agent_are_not(): void
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS);

        $this->assertContains(self::TOOL, $this->toolsFor($this->adminKey));
        $this->assertFalse($this->refused($this->tool(self::TOOL, [], $this->adminKey)));

        foreach ([$this->leaderKey, $this->agentKey] as $key) {
            $this->assertNotContains(self::TOOL, $this->toolsFor($key));
            $this->assertTrue($this->refused($this->tool(self::TOOL, [], $key)));
        }
    }

    public function test_for_everyone_it_is_still_only_the_admins_because_it_describes_the_admin_side(): void
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ON);

        $this->assertContains(self::TOOL, $this->toolsFor($this->adminKey));

        foreach ([$this->leaderKey, $this->agentKey] as $key) {
            $this->assertNotContains(self::TOOL, $this->toolsFor($key));
            $this->assertTrue($this->refused($this->tool(self::TOOL, [], $key)));
        }
    }

    public function test_turning_the_switch_off_again_takes_it_away_at_once_and_a_client_before_sign_in_is_never_shown_it(): void
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS);
        $this->assertContains(self::TOOL, $this->toolsFor($this->adminKey));

        // A client that has no key yet and is only doing the handshake cannot be known to be let in.
        config(['fhmcp.open_handshake' => true]);
        $this->assertNotContains(self::TOOL, collect($this->rpc('tools/list')->json('result.tools'))->pluck('name')->all());
        config(['fhmcp.open_handshake' => false]);

        CapabilitySwitch::set(Capability::More, CapabilitySwitch::OFF);

        $this->assertNotContains(self::TOOL, $this->toolsFor($this->adminKey));
        $this->assertTrue($this->refused($this->tool(self::TOOL, [], $this->adminKey)));
    }

    public function test_the_guide_is_a_read_only_tool_on_the_tool_base_with_one_optional_argument(): void
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS);

        $tool = collect($this->rpc('tools/list', [], $this->adminKey)->json('result.tools'))->firstWhere('name', self::TOOL);

        $this->assertNotNull($tool);
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertFalse($tool['annotations']['destructiveHint']);
        $this->assertSame('Filipino Homes: how the website works', $tool['title']);
        $this->assertSame(['topic'], array_keys($tool['inputSchema']['properties']));
        $this->assertSame(SiteKnowledge::keys(), $tool['inputSchema']['properties']['topic']['enum']);
        $this->assertArrayNotHasKey('required', $tool['inputSchema']);
        $this->assertTrue(is_subclass_of(FhSiteGuide::class, FhTool::class));
        $this->assertContains(FhSiteGuide::class, (new ReflectionClass(FilipinoHomesServer::class))->getDefaultProperties()['tools']);

        // It describes; it does not tell the model what to do.
        $this->assertDoesNotMatchRegularExpression('/\b(call it|you must|always|never|do not|don\'t)\b/i', $tool['description']);
        $this->assertStringContainsString('Read-only', $tool['description']);
    }

    // ── What it answers ─────────────────────────────────────────────────────

    public function test_without_a_topic_it_lists_every_topic_with_its_title_and_one_line_in_about_three_kilobytes(): void
    {
        $answer = $this->guide();
        $topics = $answer['data']['topics'];

        $this->assertSame(SiteKnowledge::keys(), array_column($topics, 'topic'));
        // The sixteen it had, and `open`: which page opens which record.
        $this->assertCount(17, $topics);

        foreach (['overview', 'where', 'links', 'leads', 'agents', 'teams', 'inquiries', 'listings', 'audit', 'events', 'inbox', 'insights', 'numbers', 'system', 'ai', 'tools', 'open'] as $topic) {
            $this->assertContains($topic, array_column($topics, 'topic'));
        }

        foreach ($topics as $row) {
            $this->assertNotSame('', $row['title'], $row['topic']);
            $this->assertNotSame('', $row['summary'], $row['topic']);
            $this->assertLessThanOrEqual(100, mb_strlen($row['summary']), "{$row['topic']}: one line");
        }

        $this->assertLessThan(self::INDEX_BYTES, strlen($answer['text']));
        $this->assertStringContainsString('topic', $answer['data']['next']);
    }

    public function test_every_topic_answers_in_full_inside_its_size_with_steps_pages_and_examples(): void
    {
        foreach (SiteKnowledge::keys() as $key) {
            $answer = $this->guide($key);
            $topic = $answer['data'];

            $this->assertSame($key, $topic['topic']);
            $this->assertLessThan(self::TOPIC_BYTES, strlen($answer['text']), "{$key} is too big");

            foreach (['title', 'summary'] as $field) {
                $this->assertNotSame('', $topic[$field], "{$key} {$field}");
            }

            $this->assertNotEmpty($topic['how'], $key);
            $this->assertNotEmpty($topic['pages'], $key);
            $this->assertNotEmpty($topic['ask'], $key);
            $this->assertSame(count($topic['how']), count(array_unique($topic['how'])), "{$key}: a line said twice");

            foreach ($topic['how'] as $line) {
                $this->assertIsString($line);
                $this->assertNotSame('', trim($line));
            }

            foreach ($topic['pages'] as $page) {
                $this->assertSame(['label', 'path', 'link', 'about'], array_keys($page), $key);
                $this->assertNotSame('', $page['about'], "{$key}: {$page['label']}");
            }

            foreach ($topic['see_also'] as $other) {
                $this->assertTrue(SiteKnowledge::has($other), "{$key} points to a topic that is not there: {$other}");
                $this->assertNotSame($key, $other);
            }
        }
    }

    public function test_the_tool_gives_what_the_guide_holds_and_the_output_lock_drops_nothing(): void
    {
        // Nothing is added on the way, and none of it is a field or a text the lock on the door would take out.
        foreach (SiteKnowledge::keys() as $key) {
            $answer = $this->guide($key);

            $this->assertSame(SiteKnowledge::topic($key), $answer['data'], $key);
            $this->assertSame(SiteKnowledge::topic($key), McpOutput::clean(SiteKnowledge::topic($key)), "{$key}: the output lock would change it");
        }
    }

    public function test_a_topic_that_does_not_exist_is_told_plainly_without_repeating_what_was_sent(): void
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS);

        foreach (['payroll', 'AGENTS ', '../../etc/passwd', 'agents; DROP TABLE users'] as $said) {
            $answer = $this->tool(self::TOOL, ['topic' => $said], $this->adminKey);

            $this->assertTrue($answer['is_error'], $said);
            $this->assertStringContainsString('not one of the topics', $answer['text']);
            $this->assertStringContainsString('overview, where, links, leads, agents', $answer['text']);
            $this->assertStringNotContainsString(trim($said), $answer['text']);
        }
    }

    public function test_an_unknown_argument_is_ignored_and_the_index_is_given(): void
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS);

        $answer = $this->tool(self::TOOL, ['page' => 'agents'], $this->adminKey);

        $this->assertFalse($answer['is_error'], $answer['text']);
        $this->assertArrayHasKey('topics', $answer['data']);
    }

    // ── Every page and link is real, and safe ───────────────────────────────

    public function test_every_page_the_guide_names_is_a_page_of_the_website(): void
    {
        $routes = $this->websiteRoutes();
        $paths = SiteKnowledge::paths();

        $this->assertGreaterThan(40, count($paths), 'the guide names the pages');
        $this->assertSame($paths, array_values(array_unique($paths)));

        foreach ($paths as $path) {
            $this->assertTrue($this->served($path, $routes), "{$path} is not a page of the website (run `npm run routes:admin` there if it was added)");
        }

        // The matching itself: a dynamic page takes any value, a hub's tiles only the ids it lists.
        $this->assertTrue($this->served('/admin/agents/12', $routes));
        $this->assertTrue($this->served('/admin/listings-projects/audit', $routes));
        $this->assertFalse($this->served('/admin/listings-projects/audt', $routes));
        $this->assertFalse($this->served('/admin/agent', $routes));
        $this->assertFalse($this->served('/agent/my-listings', $routes));
    }

    public function test_the_websites_routes_include_the_menus_pages_and_the_hubs_tiles(): void
    {
        $routes = $this->websiteRoutes();

        foreach (['/admin', '/admin/create-listing', '/admin/agents-teams/agents', '/admin/listings-projects/audit', '/admin/insights-analytics/ai-report/agents', '/admin/agents/[id]', '/admin/listing-inquiries', '/natcon/admin'] as $route) {
            $this->assertContains($route, $routes);
        }
    }

    public function test_every_link_is_on_the_websites_own_address_and_carries_nothing_but_a_tab_or_a_view(): void
    {
        $site = McpLinks::site();
        $links = 0;

        foreach ($this->everyTopic() as $topic) {
            foreach ($topic['pages'] as $page) {
                $links++;
                $parts = parse_url($page['link']);

                $this->assertStringStartsWith($site.'/', $page['link']);
                $this->assertSame($site.$page['path'], explode('?', $page['link'])[0], $page['link']);
                $this->assertArrayNotHasKey('fragment', $parts, $page['link']);
                $this->assertArrayNotHasKey('user', $parts, $page['link']);

                parse_str($parts['query'] ?? '', $query);
                $this->assertEmpty(array_diff(array_keys($query), ['tab', 'view']), $page['link']);
                $this->assertDoesNotMatchRegularExpression('/(key|token|secret|code|password|otp|auth|session)/i', (string) ($parts['query'] ?? ''), $page['link']);
            }
        }

        $this->assertGreaterThan(60, $links);
    }

    public function test_the_links_follow_the_websites_address_so_a_local_setup_points_every_one_at_its_own_site(): void
    {
        config(['fhmcp.consent_url' => 'http://localhost:3131/connect/claude']);

        foreach ($this->everyTopic() as $topic) {
            foreach ($topic['pages'] as $page) {
                $this->assertStringStartsWith('http://localhost:3131/', $page['link']);
            }
        }

        $this->assertSame('http://localhost:3131/admin/listing-inquiries?tab=messages', collect(SiteKnowledge::topic('inbox')['pages'])->firstWhere('label', 'Messages')['link']);
    }

    public function test_a_link_is_made_only_for_an_admin_page_and_only_with_plain_options(): void
    {
        config(['fhmcp.consent_url' => 'https://example.test/connect/claude']);

        $this->assertSame('https://example.test/admin', McpLinks::adminPage('/admin'));
        $this->assertSame('https://example.test/admin/agents-teams/agents', McpLinks::adminPage('/admin/agents-teams/agents'));
        $this->assertSame('https://example.test/natcon/admin', McpLinks::adminPage('/natcon/admin'));
        $this->assertSame('https://example.test/admin/listing-inquiries?tab=messages', McpLinks::adminPage('/admin/listing-inquiries', ['tab' => 'messages']));

        foreach (['/agent/my-listings', 'admin/agents', '/admin/', '/admin/Agents', '/admin/agents?x=1', '/admin/agents#top', '/admin/../etc', '/admin/agents/[id]', '/admin/agents/12 ', '//evil.test/admin', '/administrator', 'https://evil.test/admin'] as $path) {
            try {
                McpLinks::adminPage($path);
                $this->fail("{$path} was made into a link.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([['token' => 'abc'], ['tab' => 'abc123'], ['tab' => 'a b'], ['tab' => ''], ['Tab' => 'abc'], ['tab' => 'x']] as $options) {
            try {
                McpLinks::adminPage('/admin/listing-inquiries', $options);
                $this->fail('options '.json_encode($options).' were made into a link.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ── Nothing of a person is in it ────────────────────────────────────────

    public function test_no_email_address_and_no_mobile_number_is_anywhere_in_any_topic(): void
    {
        $everything = json_encode([SiteKnowledge::index(), $this->everyTopic()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->assertNotFalse($everything);
        $this->assertDoesNotMatchRegularExpression('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $everything, 'an email address');
        $this->assertDoesNotMatchRegularExpression('/(?<!\d)(?:\+?63[\s\-]?|0)?9\d{2}[\s\-]?\d{3}[\s\-]?\d{4}(?!\d)/', $everything, 'a mobile number');
        $this->assertStringNotContainsString('@', $everything);
        $this->assertDoesNotMatchRegularExpression('/\d{3}[\s\-]\d{3}[\s\-]\d{4}/', $everything, 'a phone number');
        $this->assertDoesNotMatchRegularExpression('/\(\+63\)|\+63/', $everything);

        // And it says so in no field that the output lock would drop: the keys are plain.
        $this->assertSame($this->everyTopic(), McpOutput::clean($this->everyTopic()));
    }

    // ── What it says is true to the code ────────────────────────────────────

    public function test_the_examples_name_real_numbers_splits_and_tools(): void
    {
        $tools = ['fh_guide', 'fh_metrics_catalog', 'fh_metric', 'fh_metric_breakdown', 'fh_metric_records', 'fh_lookup', 'fh_traffic', 'fh_ai_visibility', 'fh_sitemap_status', 'fh_clients', 'fh_site_guide', ...Capability::More->tools(), ...Capability::Records->tools()];
        $breakdown = app(BreakdownService::class);
        $seen = 0;

        foreach ($this->everyTopic() as $topic) {
            foreach ($topic['ask'] as $ask) {
                $seen++;
                $this->assertContains($ask['tool'], $tools, "{$topic['topic']}: {$ask['question']}");
                $this->assertNotSame('', trim($ask['question']));

                if (in_array($ask['tool'], ['fh_metric', 'fh_metric_breakdown', 'fh_metric_records'], true)) {
                    $this->assertTrue(MetricRegistry::has($ask['metric'] ?? ''), "{$topic['topic']}: {$ask['question']} names a number that is not in the catalog");
                } else {
                    $this->assertArrayNotHasKey('metric', $ask, "{$topic['topic']}: {$ask['question']}");
                }

                if ($ask['tool'] === 'fh_metric_breakdown') {
                    $this->assertContains($ask['by'] ?? '', $breakdown->dimensionsFor($ask['metric']), "{$topic['topic']}: {$ask['question']} splits a number the way it cannot be split");
                } else {
                    $this->assertArrayNotHasKey('by', $ask);
                }
            }
        }

        $this->assertGreaterThan(40, $seen);
    }

    public function test_every_example_that_is_a_number_runs_on_the_tool_it_names(): void
    {
        $admin = $this->adminKey;
        $ran = [];

        foreach ($this->everyTopic() as $topic) {
            foreach ($topic['ask'] as $ask) {
                if (! isset($ask['metric'])) {
                    continue;
                }

                $arguments = ['metric' => $ask['metric']] + (isset($ask['by']) ? ['by' => $ask['by']] : []);
                $signature = $ask['tool'].' '.json_encode($arguments);

                if (isset($ran[$signature])) {
                    continue;
                }

                $ran[$signature] = true;
                $answer = $this->tool($ask['tool'], $arguments, $admin);

                $this->assertNull($answer['rpc_error'], "{$signature}: {$answer['text']}");
                $this->assertFalse($answer['is_error'], "{$signature}: {$answer['text']}");
            }
        }

        $this->assertGreaterThan(20, count($ran));
    }

    public function test_the_tools_topic_names_every_admin_tool_the_server_has_and_the_ones_a_switch_opens(): void
    {
        $text = json_encode(SiteKnowledge::topic('tools')['how']);
        $named = [];

        foreach ((new ReflectionClass(FilipinoHomesServer::class))->getDefaultProperties()['tools'] as $class) {
            $name = (new ReflectionClass($class))->getAttributes(Name::class)[0]->newInstance()->value;

            if (str_starts_with($name, 'fh_')) {
                $named[] = $name;
                $this->assertStringContainsString($name, (string) $text, "the guide does not name {$name}");
            }
        }

        $this->assertContains(self::TOOL, $named);

        foreach (Capability::More->tools() as $name) {
            $this->assertStringContainsString($name, (string) $text);
        }

        $this->assertStringContainsString(Capability::More->title(), (string) $text);

        foreach (Capability::Records->tools() as $name) {
            $this->assertStringContainsString($name, (string) $text);
        }

        $this->assertStringContainsString(Capability::Records->title(), (string) $text);
    }

    public function test_what_the_code_holds_in_a_constant_or_in_config_is_read_from_there(): void
    {
        $agents = implode(' ', SiteKnowledge::topic('agents')['how']);

        foreach (Agent::STATUSES as $status) {
            $this->assertStringContainsString($status, $agents);
        }

        $this->assertStringContainsString(User::DORMANT_DAYS.' days', $agents);
        $this->assertStringContainsString('(dormant '.User::DORMANT_DAYS.'d)', $agents);

        // The two words of an event's status are the model's own (this code is kept clear of class names the write scan
        // would read as a facade, so the guide spells them out and the test holds it to the constants).
        $events = implode(' ', SiteKnowledge::topic('events')['how']);
        $this->assertStringContainsString('from '.CompanyEvent::STATUS_ACTIVE.' to '.CompanyEvent::STATUS_DELETED, $events);

        $numbers = implode(' ', SiteKnowledge::topic('numbers')['how']);

        foreach (MetricRegistry::DATA_SINCE as $day) {
            $this->assertStringContainsString($day, $numbers);
        }

        // Change what the code says and the guide changes with it.
        config([
            'briefs.buyer.steps' => [['id' => 'one', 'title' => 'A changed step', 'keys' => []]],
            'briefs.grade.labels' => ['priority' => ['label' => 'Top', 'why' => 'Something else']],
        ]);

        $links = implode(' ', SiteKnowledge::topic('links')['how']);
        $leads = implode(' ', SiteKnowledge::topic('leads')['how']);

        $this->assertStringContainsString('A changed step', $links);
        $this->assertStringContainsString('Top (something else)', $leads);
        $this->assertStringNotContainsString('Buying profile', $links);
    }

    public function test_the_guide_has_the_brief_steps_the_grades_and_the_statuses_the_website_uses(): void
    {
        $links = implode(' ', SiteKnowledge::topic('links')['how']);
        $leads = implode(' ', SiteKnowledge::topic('leads')['how']);

        foreach (['Your details', 'Buying profile', 'Preferences', 'Financials', 'The property', 'Status & price', 'Your plans'] as $step) {
            $this->assertStringContainsString($step, $links);
        }

        foreach (['Priority', 'Qualified', 'Nurture', 'Information'] as $grade) {
            $this->assertStringContainsString($grade, $leads);
        }

        $audit = implode(' ', SiteKnowledge::topic('audit')['how']);

        foreach (['Verified', 'Fully Verified', 'Flagged', 'Pending Re-audit', 'Not Audited', 'Pending', 'Approved', 'Expired', 'Rejected', 'Not Approved'] as $word) {
            $this->assertStringContainsString($word, $audit);
        }
    }

    // ── What a call can and cannot do ───────────────────────────────────────

    public function test_calling_it_writes_nothing_but_the_audit_and_the_keys_last_used_stamp(): void
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS);

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $rows = fn (): array => array_map(fn (string $t): int => DB::table($t)->count(), ['users', 'agents', 'listings', 'properties', 'teams', 'team_agents', 'chats', 'messages', 'settings']);
        $before = $rows();

        foreach ([[], ['topic' => 'agents'], ['topic' => 'nonsense']] as $arguments) {
            $this->tool(self::TOOL, $arguments, $this->adminKey);
        }

        $this->assertNotEmpty($writes, 'the audit is written');

        foreach ($writes as $sql) {
            $this->assertSame(1, preg_match('/^\s*(?:insert(?:\s+or\s+\w+)?\s+into|update(?:\s+or\s+\w+)?|delete\s+from|replace\s+into)\s+[`"\[]?(\w+)/i', $sql, $target), $sql);
            $this->assertContains($target[1], ['mcp_calls', 'mcp_keys'], 'a call wrote somewhere it should not: '.$sql);
        }

        $this->assertSame($before, $rows());
    }

    public function test_a_call_is_on_record_with_the_topic_asked_and_nothing_else(): void
    {
        CapabilitySwitch::set(Capability::More, CapabilitySwitch::ADMINS);

        $this->tool(self::TOOL, ['topic' => 'audit'], $this->adminKey);
        $row = DB::table('mcp_calls')->where('tool', self::TOOL)->latest('id')->first();

        $this->assertSame('ok', $row->outcome);
        $this->assertSame('admin', $row->role);
        $this->assertSame(['topic' => 'audit'], json_decode((string) $row->arguments, true));
        $this->assertGreaterThan(500, (int) $row->bytes);
    }
}
