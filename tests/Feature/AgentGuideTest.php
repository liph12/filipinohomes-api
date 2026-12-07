<?php

namespace Tests\Feature;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\TeamLeaderPolicy;
use App\Mcp\Servers\FilipinoHomesServer;
use App\Mcp\Support\AgentKnowledge;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpOutput;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\McpUrl;
use App\Models\Agent;
use App\Models\User;
use App\Services\FhOne\BreakdownService;
use App\Services\ListingDrafts\DraftSwitch;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpGuide\OwnBriefLink;
use App\Services\Reports\Executive\MetricRegistry;
use App\Services\Reports\Executive\ReportRange;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The guide to how the agent side of the website works (the "topic" of my_guide and team_guide,
 * App\Mcp\Support\AgentKnowledge): who is offered it and when, that every topic answers inside its size, that every
 * page it names is a page of the website and every link is on the website's own address, that no contact detail is
 * anywhere in it, that "your links" only ever reads a link that exists, and that what it says it reads from the code.
 *
 * Runs on the Executive Report's fixture (seedExecutiveScenario()): a1 leads team Alpha (a team leader), a3 is a plain
 * agent and the admin has no agent portal at all.
 */
class AgentGuideTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    /** What an index may weigh (about two kilobytes), and a topic (about five and a half). */
    private const INDEX_BYTES = 2500;

    private const TOPIC_BYTES = 5632;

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

        Schema::create('brief_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable();
            $t->foreignId('agent_id')->nullable()->unique();
            $t->string('slug', 80)->unique();
            $t->string('code', 12)->unique();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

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

    /** The guide tool of a person: my_guide for an agent, team_guide for a team leader. */
    private function guideTool(string $key): string
    {
        return $key === $this->leaderKey ? 'team_guide' : 'my_guide';
    }

    private function openTheSite(string $mode = CapabilitySwitch::ON): void
    {
        CapabilitySwitch::set(Capability::More, $mode);
    }

    /**
     * One answer of a guide, with the "More answers" switch open for everyone.
     *
     * @return array{rpc_error: string|null, is_error: bool, text: string, data: array<string, mixed>|null}
     */
    private function guide(string $key, ?string $topic = null): array
    {
        $this->openTheSite();

        $answer = $this->tool($this->guideTool($key), $topic === null ? [] : ['topic' => $topic], $key);

        $this->assertNull($answer['rpc_error'], (string) $answer['rpc_error']);
        $this->assertFalse($answer['is_error'], $answer['text']);

        return $answer;
    }

    private function role(string $key): McpRole
    {
        return $key === $this->leaderKey ? McpRole::TeamLeader : McpRole::Agent;
    }

    /** @return list<string> the page routes of the website's agent portal and the public pages it uses, as `npm run routes:agent` lists them */
    private function websiteRoutes(): array
    {
        $json = json_decode((string) file_get_contents(base_path('tests/Fixtures/agent-routes.json')), true);

        $this->assertIsArray($json);
        $this->assertNotEmpty($json['generated_by'], 'the file says what made it');
        $this->assertIsArray($json['paths']);

        return $json['paths'];
    }

    /**
     * Whether the website serves this address. A route is found as it is written; a dynamic one ("/agent/agents/[id]")
     * also takes any value in its place, unless the script listed the values it accepts as pages of their own (a hub's
     * tiles, the sections of the team-activity hub): then only those are pages, and a tile that was renamed is missed
     * here instead of passing as "any value".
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

    /**
     * Every topic in full, as a person with the guide open is given it (the "More answers" switch is open).
     *
     * @return list<array<string, mixed>>
     */
    private function everyTopic(McpRole $role): array
    {
        return array_map(fn (string $topic): array => AgentKnowledge::topic($topic, $role), AgentKnowledge::keys($role));
    }

    /** A Buyers & Sellers Link made the way the website makes one (a plain insert: the test never goes through the page). */
    private function makeLink(array $attributes): int
    {
        static $n = 0;
        $n++;

        return DB::table('brief_links')->insertGetId($attributes + [
            'slug' => 'agent-link-'.$n,
            'code' => 'code'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ── Who is offered it, and when ─────────────────────────────────────────

    public function test_with_the_switch_off_the_guides_answer_what_they_always_did_and_turn_a_topic_away(): void
    {
        $this->assertSame('off', CapabilitySwitch::mode(Capability::More));

        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            $answer = $this->tool($this->guideTool($key), [], $key);

            $this->assertFalse($answer['is_error'], $answer['text']);
            $this->assertSame(['for', 'present_it', 'dates', 'splits', 'sections', 'for_any_number', 'cannot'], array_keys($answer['data']));
            $this->assertArrayNotHasKey('site_topics', $answer['data']);

            $asked = $this->tool($this->guideTool($key), ['topic' => 'listings'], $key);

            $this->assertTrue($asked['is_error']);
            $this->assertStringContainsString('not open to your account', $asked['text']);
            $this->assertStringNotContainsString('listings', $asked['text']);
        }

        $row = DB::table('mcp_calls')->where('tool', 'my_guide')->latest('id')->first();
        $this->assertSame('refused', $row->outcome);
    }

    public function test_for_admins_only_an_agent_still_has_no_topics_because_an_agent_is_not_an_admin(): void
    {
        $this->openTheSite(CapabilitySwitch::ADMINS);

        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            $answer = $this->tool($this->guideTool($key), [], $key);

            $this->assertArrayNotHasKey('site_topics', $answer['data']);
            $this->assertTrue($this->tool($this->guideTool($key), ['topic' => 'overview'], $key)['is_error']);
        }
    }

    public function test_with_the_switch_open_the_guides_keep_their_answer_and_add_the_list_of_topics(): void
    {
        $this->openTheSite();

        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            $answer = $this->tool($this->guideTool($key), [], $key);
            $old = array_slice($answer['data'], 0, 7, true);

            $this->assertSame(['for', 'present_it', 'dates', 'splits', 'sections', 'for_any_number', 'cannot'], array_keys($old));
            $this->assertSame(AgentKnowledge::index($this->role($key)), $answer['data']['site_topics']);
            $this->assertStringNotContainsString('fh_', $answer['text'], 'an agent is told nothing of the admin tools');
        }
    }

    public function test_the_admin_guide_has_no_topic_and_is_what_it_was(): void
    {
        $this->openTheSite();

        $tool = collect($this->rpc('tools/list', [], $this->adminKey)->json('result.tools'))->firstWhere('name', 'fh_guide');
        $answer = $this->tool('fh_guide', [], $this->adminKey);

        $this->assertSame([], (array) ($tool['inputSchema']['properties'] ?? []));
        $this->assertArrayNotHasKey('site_topics', $answer['data']);
    }

    public function test_the_guides_are_read_only_tools_with_one_optional_topic_argument_and_the_list_stays_small(): void
    {
        foreach ([[$this->agentKey, 'my_guide', McpRole::Agent], [$this->leaderKey, 'team_guide', McpRole::TeamLeader]] as [$key, $name, $role]) {
            $response = $this->rpc('tools/list', [], $key);
            $tool = collect($response->json('result.tools'))->firstWhere('name', $name);

            $this->assertNotNull($tool);
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $this->assertFalse($tool['annotations']['destructiveHint']);
            $this->assertSame(['topic'], array_keys($tool['inputSchema']['properties']));
            $this->assertSame(AgentKnowledge::keys($role), $tool['inputSchema']['properties']['topic']['enum']);
            $this->assertArrayNotHasKey('required', $tool['inputSchema']);
            $this->assertStringContainsString('Read-only', $tool['description']);

            $this->assertLessThan(60 * 1024, strlen((string) $response->getContent()), 'tools/list stays small for '.$name);
        }
    }

    public function test_a_team_leader_has_the_team_topic_and_an_agent_does_not(): void
    {
        $agent = AgentKnowledge::keys(McpRole::Agent);
        $leader = AgentKnowledge::keys(McpRole::TeamLeader);

        $this->assertNotContains('team', $agent);
        $this->assertSame([...$agent, 'team'], $leader);
        // The ten it had, and `open`: which page opens which record.
        $this->assertSame(11, count($agent));
        $this->assertContains('open', $agent);

        $this->openTheSite();

        // An agent asking for it is told it is not one of the topics, and the topics do not include it.
        $asked = $this->tool('my_guide', ['topic' => 'team'], $this->agentKey);
        $this->assertTrue($asked['is_error']);
        $this->assertStringContainsString('not one of the topics', $asked['text']);
        $this->assertStringNotContainsString('team,', $asked['text']);

        $team = $this->guide($this->leaderKey, 'team')['data'];
        $this->assertSame('team', $team['topic']);
        $this->assertContains('/agent/team-activity', array_column($team['pages'], 'path'));
    }

    // ── What it answers ─────────────────────────────────────────────────────

    public function test_the_index_lists_every_topic_with_its_title_and_one_line_in_about_two_kilobytes(): void
    {
        foreach ([McpRole::Agent, McpRole::TeamLeader] as $role) {
            $index = AgentKnowledge::index($role);

            $this->assertSame(AgentKnowledge::keys($role), array_column($index, 'topic'));

            foreach (['overview', 'listings', 'inquiries', 'leads', 'links', 'events', 'resources', 'numbers', 'ai', 'tools', 'open'] as $topic) {
                $this->assertContains($topic, array_column($index, 'topic'));
            }

            foreach ($index as $row) {
                $this->assertNotSame('', $row['title'], $row['topic']);
                $this->assertNotSame('', $row['summary'], $row['topic']);
                $this->assertLessThanOrEqual(100, mb_strlen($row['summary']), "{$row['topic']}: one line");
            }

            $this->assertLessThan(self::INDEX_BYTES, strlen((string) json_encode($index)));
        }
    }

    public function test_every_topic_answers_in_full_inside_its_size_with_steps_pages_and_examples(): void
    {
        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            $role = $this->role($key);

            foreach (AgentKnowledge::keys($role) as $topicKey) {
                $answer = $this->guide($key, $topicKey);
                $topic = $answer['data'];

                $this->assertSame($topicKey, $topic['topic']);
                $this->assertLessThan(self::TOPIC_BYTES, strlen($answer['text']), "{$topicKey} for {$role->value} is too big (".strlen($answer['text']).' bytes)');

                foreach (['title', 'summary'] as $field) {
                    $this->assertNotSame('', $topic[$field], "{$topicKey} {$field}");
                }

                $this->assertNotEmpty($topic['how'], $topicKey);
                $this->assertNotEmpty($topic['pages'], $topicKey);
                $this->assertNotEmpty($topic['ask'], "{$topicKey} has no example the person's tools answer");
                $this->assertSame(count($topic['how']), count(array_unique($topic['how'])), "{$topicKey}: a line said twice");

                foreach ($topic['how'] as $line) {
                    $this->assertIsString($line);
                    $this->assertNotSame('', trim($line));
                }

                foreach ($topic['pages'] as $page) {
                    $this->assertSame(['label', 'path', 'link', 'about'], array_keys($page), $topicKey);
                    $this->assertNotSame('', $page['about'], "{$topicKey}: {$page['label']}");
                }

                foreach ($topic['see_also'] as $other) {
                    $this->assertTrue(AgentKnowledge::has($other, $role), "{$topicKey} points to a topic that is not there: {$other}");
                    $this->assertNotSame($topicKey, $other);
                }
            }
        }
    }

    public function test_the_tool_gives_what_the_guide_holds_and_the_output_lock_drops_nothing(): void
    {
        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            $role = $this->role($key);

            foreach (AgentKnowledge::keys($role) as $topicKey) {
                if ($topicKey === 'links' || $topicKey === 'tools') {
                    continue; // these two say something about the person: they have tests of their own
                }

                $answer = $this->guide($key, $topicKey);

                $this->assertSame(AgentKnowledge::topic($topicKey, $role), $answer['data'], $topicKey);
                $this->assertSame(AgentKnowledge::topic($topicKey, $role), McpOutput::clean(AgentKnowledge::topic($topicKey, $role)), "{$topicKey}: the output lock would change it");
            }
        }
    }

    public function test_a_topic_that_does_not_exist_is_told_plainly_without_repeating_what_was_sent(): void
    {
        $this->openTheSite();

        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            foreach (['payroll', 'LISTINGS ', '../../etc/passwd', 'agents; DROP TABLE users', 'fh_site_guide'] as $said) {
                $answer = $this->tool($this->guideTool($key), ['topic' => $said], $key);

                $this->assertTrue($answer['is_error'], $said);
                $this->assertStringContainsString('not one of the topics', $answer['text']);
                $this->assertStringContainsString('overview, listings, inquiries, leads, links', $answer['text']);
                $this->assertStringNotContainsString(trim($said), $answer['text']);
            }
        }

        // And what is on record is that a topic was asked, as for any other call with a bad argument, not a secret.
        $this->assertSame('error', DB::table('mcp_calls')->where('tool', 'my_guide')->latest('id')->value('outcome'));
    }

    public function test_an_unknown_argument_is_ignored_and_the_list_of_topics_is_given(): void
    {
        $this->openTheSite();

        $answer = $this->tool('my_guide', ['page' => 'listings'], $this->agentKey);

        $this->assertFalse($answer['is_error'], $answer['text']);
        $this->assertArrayHasKey('site_topics', $answer['data']);
    }

    // ── Every page and link is real, and safe ───────────────────────────────

    public function test_every_page_the_guide_names_is_a_page_of_the_website(): void
    {
        $routes = $this->websiteRoutes();

        foreach ([McpRole::Agent, McpRole::TeamLeader] as $role) {
            $paths = AgentKnowledge::paths($role);

            $this->assertGreaterThan(15, count($paths), 'the guide names the pages');
            $this->assertSame($paths, array_values(array_unique($paths)));

            foreach ($paths as $path) {
                $this->assertTrue($this->served($path, $routes), "{$path} is not a page of the website (run `npm run routes:agent` there if it was added)");
            }

            // Every page an answer gives is among them.
            foreach ($this->everyTopic($role) as $topic) {
                foreach ($topic['pages'] as $page) {
                    $this->assertContains($page['path'], $paths);
                }
            }
        }

        // The matching itself: a dynamic page takes any value, a hub's sections only the ids it lists.
        $this->assertTrue($this->served('/agent/agents/12', $routes));
        $this->assertTrue($this->served('/agent/team-activity/team-members', $routes));
        $this->assertFalse($this->served('/agent/team-activity/team-member', $routes));
        $this->assertFalse($this->served('/agent/my-listing', $routes));
        $this->assertFalse($this->served('/agent/business-card', $routes), 'the Business Card is a window, not a page');
        $this->assertFalse($this->served('/admin/agents-teams/agents', $routes));
    }

    public function test_the_websites_routes_include_the_menus_pages_the_team_pages_and_the_public_pages_it_uses(): void
    {
        $routes = $this->websiteRoutes();

        foreach (['/agent', '/agent/create-listing', '/agent/my-listings', '/agent/listing-inquiries', '/agent/buyers-link', '/agent/events', '/agent/team-activity', '/agent/team-activity/team-inquiries', '/agent/listing-audit-queue', '/agent/team-listings', '/agent/agents', '/agent/listing-insights', '/events', '/buy-with/[slug]', '/sell-with/[slug]'] as $route) {
            $this->assertContains($route, $routes);
        }
    }

    public function test_every_link_is_on_the_websites_own_address_and_carries_nothing_but_a_tab_a_scope_or_a_view(): void
    {
        $site = McpLinks::site();
        $links = 0;

        foreach ([McpRole::Agent, McpRole::TeamLeader] as $role) {
            foreach ($this->everyTopic($role) as $topic) {
                foreach ($topic['pages'] as $page) {
                    $links++;
                    $parts = parse_url($page['link']);

                    $this->assertStringStartsWith($site.'/', $page['link']);
                    $this->assertSame($site.$page['path'], explode('?', $page['link'])[0], $page['link']);
                    $this->assertArrayNotHasKey('fragment', $parts, $page['link']);
                    $this->assertArrayNotHasKey('user', $parts, $page['link']);

                    parse_str($parts['query'] ?? '', $query);
                    $this->assertEmpty(array_diff(array_keys($query), ['tab', 'view', 'scope', 'verification']), $page['link']);
                    $this->assertDoesNotMatchRegularExpression('/(key|token|secret|code|password|otp|auth|session)/i', (string) ($parts['query'] ?? ''), $page['link']);
                }
            }
        }

        $this->assertGreaterThan(60, $links);
    }

    public function test_the_links_follow_the_websites_address_so_a_local_setup_points_every_one_at_its_own_site(): void
    {
        config(['fhmcp.consent_url' => 'http://localhost:3131/connect/claude']);

        foreach ($this->everyTopic(McpRole::TeamLeader) as $topic) {
            foreach ($topic['pages'] as $page) {
                $this->assertStringStartsWith('http://localhost:3131/', $page['link']);
            }
        }

        $this->assertSame('http://localhost:3131/agent/listing-inquiries?tab=messages&scope=mine', collect(AgentKnowledge::topic('inquiries', McpRole::Agent)['pages'])->firstWhere('label', 'My Messages')['link']);
    }

    public function test_a_link_is_made_only_for_an_agent_page_a_public_page_or_a_links_own_slug_and_only_with_plain_options(): void
    {
        config(['fhmcp.consent_url' => 'https://example.test/connect/claude']);

        $this->assertSame('https://example.test/agent', McpLinks::agentPortalPage('/agent'));
        $this->assertSame('https://example.test/agent/my-listings?verification=pending_review', McpLinks::agentPortalPage('/agent/my-listings', ['verification' => 'pending_review']));
        $this->assertSame('https://example.test/agent/listing-inquiries?tab=inquiries&scope=moderating', McpLinks::agentPortalPage('/agent/listing-inquiries', ['tab' => 'inquiries', 'scope' => 'moderating']));
        $this->assertSame('https://example.test/events', McpLinks::publicPage('/events'));
        $this->assertSame('https://example.test/buy-with/maria-santos-2', McpLinks::buyWith('maria-santos-2'));
        $this->assertSame('https://example.test/sell-with/maria-santos-2', McpLinks::sellWith('maria-santos-2'));

        foreach (['/admin', '/admin/agents', 'agent/my-listings', '/agent/', '/agent/My-Listings', '/agent/my-listings?x=1', '/agent/my-listings#top', '/agent/../etc', '/agent/agents/[id]', '/agent/agents/12 ', '//evil.test/agent', '/agents', '/agentx', 'https://evil.test/agent'] as $path) {
            try {
                McpLinks::agentPortalPage($path);
                $this->fail("{$path} was made into a link.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([['token' => 'abc'], ['tab' => 'abc123'], ['tab' => 'a b'], ['tab' => ''], ['Tab' => 'abc'], ['tab' => 'x'], ['scope' => 'mine_'], ['verification' => '1']] as $options) {
            try {
                McpLinks::agentPortalPage('/agent/my-listings', $options);
                $this->fail('options '.json_encode($options).' were made into a link.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['/events/5', '/admin', '/buy-with', 'events', '/events?x=1', 'https://evil.test/events'] as $path) {
            try {
                McpLinks::publicPage($path);
                $this->fail("{$path} was made into a public link.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // A slug cut at its length limit can end in a dash, and is still the link's own.
        $this->assertSame(McpUrl::site().'/buy-with/maria-', McpLinks::buyWith('maria-'));

        foreach (['', 'Maria', 'maria santos', 'maria/../x', '-x', 'a--b', 'x?y=1', str_repeat('a', 81)] as $slug) {
            try {
                McpLinks::buyWith($slug);
                $this->fail("{$slug} was made into a link.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ── "Your links" reads a link that exists and never makes one ───────────

    public function test_a_person_with_no_link_is_told_so_and_nothing_is_made(): void
    {
        $this->openTheSite();
        $before = DB::table('brief_links')->count();

        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            $answer = $this->tool($this->guideTool($key), ['topic' => 'links'], $key);

            $this->assertFalse($answer['is_error'], $answer['text']);
            $this->assertFalse($answer['data']['your_links']['made']);
            $this->assertStringContainsString('no Buyers & Sellers Link yet', $answer['data']['your_links']['note']);
            $this->assertArrayNotHasKey('for_buyers', $answer['data']['your_links']);
        }

        $this->assertSame($before, DB::table('brief_links')->count(), 'asking for "your links" never makes a link');
        $this->assertSame(0, DB::table('brief_links')->count());
    }

    public function test_a_person_with_a_link_is_given_its_two_public_addresses_and_whether_it_works(): void
    {
        $this->openTheSite();
        $this->makeLink(['user_id' => $this->id['u3'], 'agent_id' => $this->id['a3'], 'slug' => 'agent-three', 'code' => 'secret99']);

        $answer = $this->tool('my_guide', ['topic' => 'links'], $this->agentKey);
        $links = $answer['data']['your_links'];

        $this->assertTrue($links['made']);
        $this->assertTrue($links['works']);
        $this->assertSame(McpLinks::buyWith('agent-three'), $links['for_buyers']);
        $this->assertSame(McpLinks::sellWith('agent-three'), $links['for_sellers']);
        $this->assertStringEndsWith('/buy-with/agent-three', $links['for_buyers']);
        $this->assertStringNotContainsString('secret99', $answer['text'], 'the link\'s internal code is never read');

        DB::table('brief_links')->update(['is_active' => 0]);
        $off = $this->tool('my_guide', ['topic' => 'links'], $this->agentKey)['data']['your_links'];

        $this->assertTrue($off['made']);
        $this->assertFalse($off['works']);
    }

    public function test_a_link_made_for_the_agent_row_before_links_had_owners_is_found_and_someone_elses_is_not_shown(): void
    {
        $this->openTheSite();
        $this->makeLink(['user_id' => null, 'agent_id' => $this->id['a1'], 'slug' => 'old-leader-link']);
        $this->makeLink(['user_id' => $this->id['u3'], 'agent_id' => null, 'slug' => 'agent-three']);

        $leader = $this->tool('team_guide', ['topic' => 'links'], $this->leaderKey);
        $agent = $this->tool('my_guide', ['topic' => 'links'], $this->agentKey);

        $this->assertStringEndsWith('/buy-with/old-leader-link', $leader['data']['your_links']['for_buyers']);
        $this->assertStringNotContainsString('agent-three', $leader['text']);
        $this->assertStringEndsWith('/sell-with/agent-three', $agent['data']['your_links']['for_sellers']);
        $this->assertStringNotContainsString('old-leader-link', $agent['text']);
    }

    public function test_the_other_topics_do_not_look_for_a_link_and_the_reader_has_no_way_to_make_one(): void
    {
        $this->openTheSite();

        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = strtolower($query->sql);
        });

        $this->tool('my_guide', ['topic' => 'listings'], $this->agentKey);
        $this->assertSame([], array_filter($statements, fn (string $sql): bool => str_contains($sql, 'brief_links')));

        $this->tool('my_guide', ['topic' => 'links'], $this->agentKey);
        $links = array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'brief_links')));

        $this->assertNotEmpty($links);

        foreach ($links as $sql) {
            $this->assertStringStartsWith('select', $sql);
            $this->assertStringNotContainsString('"code"', $sql, 'the internal code is not read');
        }

        $this->assertNull(OwnBriefLink::of(User::query()->findOrFail($this->id['u3'])));

        // The reader, and the guide, hold no code that writes.
        foreach ([app_path('Services/McpGuide/OwnBriefLink.php'), app_path('Mcp/Support/AgentKnowledge.php')] as $file) {
            $this->assertDoesNotMatchRegularExpression('/(->save\(|->saveQuietly|->update\(|->updateQuietly|->delete\(|->insert|->create\(|->forceDelete|->firstOrCreate|->updateOrCreate|->touch\(|::create\(|::firstOrCreate|::updateOrCreate|DB::|Cache::(?:put|forever|add|increment|flush|remember)|Briefs::(?:mintCode|slugFor)\()/', (string) file_get_contents($file), basename($file));
        }
    }

    // ── Nothing of a person is in it ────────────────────────────────────────

    public function test_no_email_address_and_no_mobile_number_is_anywhere_in_any_topic(): void
    {
        foreach ([McpRole::Agent, McpRole::TeamLeader] as $role) {
            $everything = json_encode([AgentKnowledge::index($role), $this->everyTopic($role)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $this->assertNotFalse($everything);
            $this->assertDoesNotMatchRegularExpression('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $everything, 'an email address');
            $this->assertDoesNotMatchRegularExpression('/(?<!\d)(?:\+?63[\s\-]?|0)?9\d{2}[\s\-]?\d{3}[\s\-]?\d{4}(?!\d)/', $everything, 'a mobile number');
            $this->assertStringNotContainsString('@', $everything);
            $this->assertDoesNotMatchRegularExpression('/\d{3}[\s\-]\d{3}[\s\-]\d{4}/', $everything, 'a phone number');
            $this->assertDoesNotMatchRegularExpression('/\(\+63\)|\+63/', $everything);
            $this->assertStringNotContainsString('fh_', $everything, 'an agent is told nothing of the admin tools');

            // And it says so in no field that the output lock would drop: the keys are plain.
            $this->assertSame($this->everyTopic($role), McpOutput::clean($this->everyTopic($role)));
        }
    }

    public function test_what_the_guide_says_of_the_assistant_never_includes_the_office_number(): void
    {
        $text = json_encode($this->everyTopic(McpRole::Agent), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('180 minutes', (string) $text);
        $this->assertStringNotContainsString('977', (string) $text);
    }

    // ── What it says is true to the code ────────────────────────────────────

    public function test_the_examples_name_real_numbers_splits_and_tools(): void
    {
        $this->openTheSite();
        $breakdown = app(BreakdownService::class);
        $server = FilipinoHomesServer::toolNames();
        $seen = 0;

        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            $role = $this->role($key);

            foreach (AgentKnowledge::keys($role) as $topicKey) {
                foreach ($this->tool($this->guideTool($key), ['topic' => $topicKey], $key)['data']['ask'] as $ask) {
                    $seen++;
                    $this->assertContains($ask['tool'], $server, "{$topicKey}: {$ask['question']}");
                    $this->assertContains($ask['tool'], $this->toolsFor($key), "{$topicKey}: {$ask['question']} names a tool this person is not shown");
                    $this->assertNotSame('', trim($ask['question']));

                    if (in_array($ask['tool'], ['my_metric', 'my_metric_breakdown', 'my_metric_records', 'team_metric', 'team_metric_breakdown', 'team_metric_records'], true)) {
                        $policy = str_starts_with($ask['tool'], 'team_') ? new TeamLeaderPolicy : new AgentPolicy;

                        $this->assertTrue(MetricRegistry::has($ask['metric'] ?? ''), "{$topicKey}: {$ask['question']} names a number that is not in the catalog");
                        $this->assertTrue($policy->allowsMetric($ask['metric']), "{$topicKey}: {$ask['question']} names a number this person's tool refuses");
                    } else {
                        $this->assertArrayNotHasKey('metric', $ask, "{$topicKey}: {$ask['question']}");
                    }

                    if (str_ends_with($ask['tool'], '_metric_breakdown')) {
                        $policy = str_starts_with($ask['tool'], 'team_') ? new TeamLeaderPolicy : new AgentPolicy;

                        $this->assertContains($ask['by'] ?? '', $breakdown->dimensionsFor($ask['metric']), "{$topicKey}: {$ask['question']} splits a number the way it cannot be split");
                        $this->assertContains($ask['by'], $policy->dimensions(), "{$topicKey}: {$ask['question']} splits a number the way this person cannot");
                    } else {
                        $this->assertArrayNotHasKey('by', $ask);
                    }
                }
            }
        }

        $this->assertGreaterThan(30, $seen);
    }

    public function test_every_example_that_is_a_number_runs_on_the_tool_it_names(): void
    {
        $this->openTheSite();
        $ran = [];

        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            foreach (AgentKnowledge::keys($this->role($key)) as $topicKey) {
                foreach ($this->tool($this->guideTool($key), ['topic' => $topicKey], $key)['data']['ask'] as $ask) {
                    if (! isset($ask['metric'])) {
                        continue;
                    }

                    $arguments = ['metric' => $ask['metric']] + (isset($ask['by']) ? ['by' => $ask['by']] : []);
                    $signature = $ask['tool'].' '.json_encode($arguments);

                    if (isset($ran[$signature])) {
                        continue;
                    }

                    $ran[$signature] = true;
                    $answer = $this->tool($ask['tool'], $arguments, $key);

                    $this->assertNull($answer['rpc_error'], "{$signature}: {$answer['text']}");
                    $this->assertFalse($answer['is_error'], "{$signature}: {$answer['text']}");
                }
            }
        }

        $this->assertGreaterThan(10, count($ran));
    }

    public function test_the_tools_the_guide_lists_are_the_agent_side_tools_the_server_has_and_none_is_missed(): void
    {
        $constant = (new ReflectionClass(AgentKnowledge::class))->getConstant('TOOLS');
        $server = FilipinoHomesServer::toolNames();

        // Every tool of the agent side that the server carries is one the guide knows how to describe (a tool added
        // later has to be added to AgentKnowledge::TOOLS, or this fails and says which).
        foreach ($server as $name) {
            if (preg_match('/^(?:my|team)_/', $name) === 1 || $name === 'save_listing_draft') {
                $this->assertArrayHasKey($name, $constant, "{$name} is on the server and the agent guide does not describe it: add it to AgentKnowledge::TOOLS");
            }
        }

        // And what it names is on the server: a tool built elsewhere is left out until the server has it.
        foreach ([McpRole::Agent, McpRole::TeamLeader] as $role) {
            foreach (array_keys(AgentKnowledge::toolsOnServer($role)) as $name) {
                $this->assertContains($name, $server);
            }
        }

        $this->assertSame([], array_diff(array_keys(AgentKnowledge::toolsOnServer(McpRole::TeamLeader)), $server));
        $this->assertArrayNotHasKey('my_guide', AgentKnowledge::toolsOnServer(McpRole::TeamLeader), 'a team leader has team_guide in its place');
        $this->assertArrayNotHasKey('team_roster', AgentKnowledge::toolsOnServer(McpRole::Agent));
    }

    public function test_the_tools_topic_says_which_tools_are_open_to_this_person_right_now_and_why_the_others_are_not(): void
    {
        $this->openTheSite();

        $closed = $this->tool('my_guide', ['topic' => 'tools'], $this->agentKey)['data']['how'];
        $text = implode(' ', $closed);

        $this->assertStringContainsString('Open to you right now:', $text);
        $this->assertStringContainsString('my_metric (', $text);
        $this->assertStringContainsString('Not open to you right now:', $text);
        $this->assertStringContainsString('my_event_prepare, my_save_reply_draft, my_listing_change_prepare, my_actions need the "'.Capability::Actions->title().'" switch set to Everyone (Claude only)', $text);
        $this->assertStringContainsString('save_listing_draft, my_listing_drafts need the "Claude prepares listings" switch set to Everyone (Claude only)', $text);
        $this->assertMatchesRegularExpression('/Open to you right now:[^.]*my_guide/', $text);
        $this->assertDoesNotMatchRegularExpression('/Open to you right now:[^.]*my_event_prepare/', $text);

        // The switches move the answer, and the tool list agrees with it (the draft tools build their schema from tables
        // this fixture does not have, so for them the answer alone is checked).
        CapabilitySwitch::set(Capability::Actions, CapabilitySwitch::ON);

        $open = implode(' ', $this->tool('my_guide', ['topic' => 'tools'], $this->agentKey)['data']['how']);
        $listed = $this->toolsFor($this->agentKey);

        $this->assertStringContainsString('my_event_prepare (', $open);
        $this->assertStringContainsString('save_listing_draft, my_listing_drafts need the "Claude prepares listings" switch', $open);
        $this->assertContains('my_event_prepare', $listed);

        DraftSwitch::set(DraftSwitch::ON);

        $open = implode(' ', $this->tool('my_guide', ['topic' => 'tools'], $this->agentKey)['data']['how']);

        $this->assertStringContainsString('save_listing_draft (', $open);
        $this->assertStringContainsString('my_listing_drafts (', $open);
        $this->assertStringNotContainsString('my_event_prepare need', $open);
        $this->assertStringNotContainsString('need the "Claude prepares listings"', $open);
    }

    public function test_a_records_tool_the_server_has_is_named_only_while_the_leads_and_inquiries_switch_lets_this_person_in(): void
    {
        // The tools built beside this guide (my_inbox, my_leads, my_listings, team_inbox, team_listings) are not on every
        // server yet: this holds each that is, and holds nothing for the rest.
        $built = array_values(array_intersect(['my_inbox', 'my_leads', 'my_listings'], FilipinoHomesServer::toolNames()));

        foreach ($built as $name) {
            $this->openTheSite();
            CapabilitySwitch::set(Capability::Records, CapabilitySwitch::OFF);

            $off = implode(' ', $this->tool('my_guide', ['topic' => 'tools'], $this->agentKey)['data']['how']);

            $this->assertMatchesRegularExpression('/Not open to you right now:[^.]*'.$name.'/', $off, $name);
            $this->assertStringContainsString('need the "'.Capability::Records->title().'" switch set to Everyone (Claude only)', $off);
            $this->assertDoesNotMatchRegularExpression('/Open to you right now:[^.]*'.$name.' \(/', $off, $name);

            CapabilitySwitch::set(Capability::Records, CapabilitySwitch::ON);

            $on = implode(' ', $this->tool('my_guide', ['topic' => 'tools'], $this->agentKey)['data']['how']);

            $this->assertMatchesRegularExpression('/Open to you right now:[^.]*'.$name.' \(/', $on, $name);
        }

        $this->assertTrue(true);
    }

    public function test_a_team_leader_is_told_of_the_team_tools_and_an_agent_is_not(): void
    {
        $this->openTheSite();

        $leader = implode(' ', $this->tool('team_guide', ['topic' => 'tools'], $this->leaderKey)['data']['how']);
        $agent = implode(' ', $this->tool('my_guide', ['topic' => 'tools'], $this->agentKey)['data']['how']);

        $this->assertStringContainsString('team_roster (', $leader);
        $this->assertStringContainsString('team_guide (', $leader);
        $this->assertStringNotContainsString('my_guide', $leader, 'a team leader has team_guide in its place');
        $this->assertStringNotContainsString('team_', $agent);
    }

    public function test_every_tool_named_in_any_topic_is_a_tool_the_server_has(): void
    {
        $this->openTheSite();
        CapabilitySwitch::set(Capability::Actions, CapabilitySwitch::ON);
        DraftSwitch::set(DraftSwitch::ON);
        $server = FilipinoHomesServer::toolNames();

        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            foreach (AgentKnowledge::keys($this->role($key)) as $topicKey) {
                $text = $this->tool($this->guideTool($key), ['topic' => $topicKey], $key)['text'];

                preg_match_all('/\b(?:my|team)_[a-z][a-z_]*\b|\bsave_listing_draft\b/', $text, $named);

                foreach ($named[0] as $name) {
                    // A metric id is not a tool: "team_id" and the like are not named in these texts.
                    $this->assertContains($name, $server, "{$topicKey} names {$name}");
                }
            }
        }
    }

    public function test_the_ai_topic_says_what_the_records_tools_need(): void
    {
        $ai = implode(' ', AgentKnowledge::topic('ai', McpRole::Agent)['how']);

        $this->assertStringContainsString('"'.Capability::Records->title().'" switch', $ai);
        $this->assertStringContainsString('set to Everyone', $ai);
        $this->assertStringContainsString('Claude\'s alone', $ai);
        $this->assertStringContainsString('Claude prepares listings', $ai);
        $this->assertStringNotContainsString('team_', $ai, 'an agent is not told of the team tools');
        $this->assertStringContainsString('team_ ones', implode(' ', AgentKnowledge::topic('ai', McpRole::TeamLeader)['how']));
    }

    public function test_what_the_code_holds_in_a_constant_or_in_config_is_read_from_there(): void
    {
        $overview = implode(' ', AgentKnowledge::topic('overview', McpRole::Agent)['how']);

        foreach (array_diff(Agent::STATUSES, ['active']) as $status) {
            $this->assertStringContainsString($status, $overview);
        }

        $numbers = implode(' ', AgentKnowledge::topic('numbers', McpRole::Agent)['how']);

        foreach (MetricRegistry::DATA_SINCE as $day) {
            $this->assertStringContainsString($day, $numbers);
        }

        $this->assertStringContainsString(ReportRange::TZ, $numbers);
        $this->assertStringContainsString(ReportRange::MAX_DAYS.' days', $numbers);

        // An agent splits their own numbers by place, project, type and category, not by agent or team; a team leader also by member.
        $this->assertStringContainsString('project, town / city, province, category or property type', $numbers);
        $this->assertStringNotContainsString('agent', explode('Your numbers can be split by', $numbers)[1]);
        $this->assertStringContainsString('also by agent, project', implode(' ', AgentKnowledge::topic('numbers', McpRole::TeamLeader)['how']));

        // Change what the code says and the guide changes with it.
        config([
            'briefs.buyer.steps' => [['id' => 'one', 'title' => 'A changed step', 'keys' => []]],
            'briefs.grade.labels' => ['priority' => ['label' => 'Top', 'why' => 'Something else']],
        ]);

        $links = implode(' ', AgentKnowledge::topic('links', McpRole::Agent)['how']);
        $leads = implode(' ', AgentKnowledge::topic('leads', McpRole::Agent)['how']);

        $this->assertStringContainsString('A changed step', $links);
        $this->assertStringContainsString('Top (something else)', $leads);
        $this->assertStringNotContainsString('Buying profile', $links);
    }

    public function test_the_guide_has_the_brief_steps_the_grades_and_the_statuses_the_website_uses(): void
    {
        $links = implode(' ', AgentKnowledge::topic('links', McpRole::Agent)['how']);
        $leads = implode(' ', AgentKnowledge::topic('leads', McpRole::Agent)['how']);

        foreach (['Your details', 'Buying profile', 'Preferences', 'Financials', 'The property', 'Status & price', 'Your plans'] as $step) {
            $this->assertStringContainsString($step, $links);
        }

        foreach (['Priority', 'Qualified', 'Nurture', 'Information'] as $grade) {
            $this->assertStringContainsString($grade, $leads);
        }

        $listings = implode(' ', AgentKnowledge::topic('listings', McpRole::Agent)['how']);

        foreach (['Active', 'Sold', 'Rented', 'Leased', 'Public', 'Private', 'Verified', 'Fully Verified', 'Flagged', 'Pending Re-audit', 'Not Audited', 'Pending', 'Approved', 'Expired', 'Rejected', 'For Sale', 'For Rent', 'Foreclosed', 'Assume Balance'] as $word) {
            $this->assertStringContainsString($word, $listings);
        }

        $inquiries = implode(' ', AgentKnowledge::topic('inquiries', McpRole::Agent)['how']);

        foreach (['pending', 'accepted', 'rejected', 'closed', 'Unanswered', 'hanging'] as $word) {
            $this->assertStringContainsString($word, $inquiries);
        }
    }

    public function test_a_team_leader_gets_the_team_pages_and_an_agent_does_not(): void
    {
        $teamRoutes = ['/agent/team-activity', '/agent/listing-audit-queue', '/agent/team-listings', '/agent/agents', '/agent/listing-insights'];
        $agentPaths = AgentKnowledge::paths(McpRole::Agent);
        $leaderPaths = AgentKnowledge::paths(McpRole::TeamLeader);

        foreach ($teamRoutes as $route) {
            $this->assertNotContains($route, $agentPaths, "an agent is not told of {$route}");
            $this->assertContains($route, $leaderPaths, "a team leader is told of {$route}");
        }

        $agentText = json_encode($this->everyTopic(McpRole::Agent), JSON_UNESCAPED_SLASHES);
        $leaderText = json_encode($this->everyTopic(McpRole::TeamLeader), JSON_UNESCAPED_SLASHES);

        $this->assertStringNotContainsString('scope=moderating', (string) $agentText);
        $this->assertStringNotContainsString('Team Activity', (string) $agentText);
        $this->assertStringContainsString('scope=moderating', (string) $leaderText);
        $this->assertStringContainsString('Team Activity', (string) $leaderText);

        // The team leader's overview adds the Team group and its hub.
        $this->assertContains('Team Activity', array_column(AgentKnowledge::topic('overview', McpRole::TeamLeader)['pages'], 'label'));
        $this->assertNotContains('Team Activity', array_column(AgentKnowledge::topic('overview', McpRole::Agent)['pages'], 'label'));
    }

    // ── What a call can and cannot do ───────────────────────────────────────

    public function test_asking_for_a_topic_writes_nothing_but_the_audit_and_the_keys_last_used_stamp(): void
    {
        $this->openTheSite();
        $this->makeLink(['user_id' => $this->id['u3'], 'agent_id' => $this->id['a3'], 'slug' => 'agent-three']);

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $rows = fn (): array => array_map(fn (string $t): int => DB::table($t)->count(), ['users', 'agents', 'listings', 'properties', 'teams', 'team_agents', 'chats', 'messages', 'settings', 'brief_links']);
        $before = $rows();
        $stamp = DB::table('brief_links')->first();

        foreach ([[$this->agentKey, 'my_guide'], [$this->leaderKey, 'team_guide']] as [$key, $tool]) {
            foreach ([[], ['topic' => 'links'], ['topic' => 'tools'], ['topic' => 'nonsense']] as $arguments) {
                $this->tool($tool, $arguments, $key);
            }
        }

        $this->assertNotEmpty($writes, 'the audit is written');

        foreach ($writes as $sql) {
            $this->assertSame(1, preg_match('/^\s*(?:insert(?:\s+or\s+\w+)?\s+into|update(?:\s+or\s+\w+)?|delete\s+from|replace\s+into)\s+[`"\[]?(\w+)/i', $sql, $target), $sql);
            $this->assertContains($target[1], ['mcp_calls', 'mcp_keys'], 'a call wrote somewhere it should not: '.$sql);
        }

        $this->assertSame($before, $rows());
        $this->assertEquals($stamp, DB::table('brief_links')->first(), 'the link was not touched, not even its updated_at');
    }

    public function test_a_call_is_on_record_with_the_topic_asked_and_nothing_else(): void
    {
        $this->openTheSite();

        $this->tool('my_guide', ['topic' => 'links'], $this->agentKey);
        $row = DB::table('mcp_calls')->where('tool', 'my_guide')->latest('id')->first();

        $this->assertSame('ok', $row->outcome);
        $this->assertSame('agent', $row->role);
        $this->assertSame(['topic' => 'links'], json_decode((string) $row->arguments, true));
        $this->assertGreaterThan(500, (int) $row->bytes);
    }

    public function test_the_knowledge_and_the_reader_stay_out_of_the_code_scans_the_fence_makes(): void
    {
        // The same words the fence (FhMcpTest) looks for in app/Mcp, held to AgentKnowledge so that a failure names it here.
        $code = (string) file_get_contents(app_path('Mcp/Support/AgentKnowledge.php'));

        $this->assertDoesNotMatchRegularExpression('/(DB::|Setting::|\bCapabilitySwitch::set\(|DraftSwitch::set\(|->save\(|->update\(|->delete\(|->create\(|Cache::|Http::|Storage::|dispatch\()/', $code);

        $scanned = 0;

        foreach ((new Finder)->files()->in(app_path('Services/McpGuide'))->name('*.php') as $file) {
            $scanned++;
            $this->assertDoesNotMatchRegularExpression('/(->save\(|->update\(|->delete\(|->insert|->create\(|::create\(|->firstOrCreate|->updateOrCreate|->touch\(|->increment|Cache::|Http::|Mail::|Storage::|dispatch\(|DB::(?:statement|unprepared|insert|update|delete))/', $file->getContents(), $file->getFilename());
        }

        $this->assertSame(1, $scanned);
    }
}
