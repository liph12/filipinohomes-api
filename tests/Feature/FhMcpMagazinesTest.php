<?php

namespace Tests\Feature;

use App\Jobs\ReadMagazineText;
use App\Mcp\Apps\MagazinesApp;
use App\Models\Magazine;
use App\Services\Magazines\MagazineText;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Tests\Concerns\CallsOwnMcpTools;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The magazines on FH's MCP server: the published issues by city, year and words, the pages whose words match
 * (read from the PDFs by MagazineText), an issue's contents and a page's words, each with the link that opens the
 * reader there. Every role is offered it; it writes nothing but the call's record.
 */
final class FhMcpMagazinesTest extends TestCase
{
    use CallsOwnMcpTools;
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    private string $adminKey;

    private string $agentKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');

        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        $this->createExecutiveReportTables();
        foreach (['2026_11_24_000001_create_mcp_keys_and_calls_tables.php', '2026_11_24_000002_add_who_to_mcp_keys_table.php', '2026_11_24_000003_let_mcp_keys_be_permanent.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        Schema::create('magazines', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('slug')->nullable();
            $table->json('cover_photo')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('city_id')->nullable();
            $table->json('pdf_file')->nullable();
            $table->unsignedSmallInteger('publish_year')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_05_000001_create_magazine_text_tables.php'))->up();
        // What the agents table has beyond the fixture: a middle name, for matching a name in a magazine.
        Schema::table('agents', fn (Blueprint $table) => $table->string('middle_name')->nullable());
        // And what the live-listings query reads (PublicListings): soft deletes on the properties' attributes.
        foreach (['property_attributes', 'properties'] as $table) {
            if (! Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, fn (Blueprint $t) => $t->softDeletes());
            }
        }

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
        $this->adminKey = $this->keyFor($this->id['admin']);
        $this->agentKey = $this->keyFor($this->id['u3']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<int, string>  $pages  page => words */
    private function magazine(string $title, string $city, string $province, int $year, array $pages = [], ?string $description = null): int
    {
        $provinceId = DB::table('provinces')->where('name', $province)->value('id') ?? DB::table('provinces')->insertGetId(['name' => $province]);
        $cityId = DB::table('cities')->where('name', $city)->value('id') ?? DB::table('cities')->insertGetId(['name' => $city, 'province_id' => $provinceId]);
        $id = Magazine::query()->create(['title' => $title, 'description' => $description ?? $title, 'city_id' => $cityId, 'publish_year' => $year, 'cover_photo' => ["https://cdn.test/{$year}.webp"], 'pdf_file' => ["https://cdn.test/{$year}-".md5($title).'.pdf']])->id;
        if ($pages !== []) {
            foreach ($pages as $page => $text) {
                DB::table('magazine_pages')->insert(['magazine_id' => $id, 'page' => $page, 'text' => $text]);
            }
            DB::table('magazine_texts')->insert(['magazine_id' => $id, 'pdf_url' => "https://cdn.test/{$year}-".md5($title).'.pdf', 'pages' => count($pages), 'chars' => 100, 'read_at' => now()]);
        }

        return $id;
    }

    private function issues(): array
    {
        return [
            'bohol' => $this->magazine('Bohol Bets on Boardrooms', 'Tagbilaran City', 'Bohol', 2026, [
                1 => 'SEPTEMBER 2026 DUMAGUETE-BOHOL ISSUE',
                4 => 'MARKET UPDATE Bohol bets on boardrooms: the island MICE push and Costa Mira Panglao by Cebu Landmasters.',
                16 => 'FEATURED DEVELOPER Investing in island living at Costa Mira. Costa Mira Panglao rises near the airport; Costa Mira has two towers.',
            ]),
            'davao' => $this->magazine('Why Davao\'s economy is built for the long cycle', 'Davao City', 'Davao del Sur', 2026, [
                1 => 'DAVAO CITY ISSUE',
                7 => 'GRILLED TUNA PANGA, the ultimate Davao experience, and the mira of the gulf.',
            ]),
            'gensan' => $this->magazine('GenSan\'s Next Big Catch', 'Gen. Santos City', 'South Cotabato', 2025),
        ];
    }

    public function test_every_role_is_offered_it_and_told_of_it(): void
    {
        foreach ([$this->adminKey, $this->agentKey] as $key) {
            $tool = collect($this->rpc('tools/list', [], $key)->json('result.tools'))->firstWhere('name', 'magazines');
            $this->assertNotNull($tool);
            $this->assertTrue($tool['annotations']['readOnlyHint']);
        }
        $this->assertStringContainsString('call magazines', (string) $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']], $this->agentKey)->json('result.instructions'));
        $this->assertContains('Magazines', array_column($this->tool('my_guide', [], $this->agentKey)['data']['sections'], 'title'));
        $this->assertContains('Magazines', array_column($this->tool('fh_guide', [], $this->adminKey)['data']['sections'], 'title'));
    }

    public function test_the_issues_newest_first_by_city_province_and_year_each_with_its_link(): void
    {
        $id = $this->issues();

        $all = $this->tool('magazines', [], $this->agentKey)['data'];
        $this->assertSame(3, $all['total']);
        $this->assertSame([$id['davao'], $id['bohol'], $id['gensan']], array_column($all['magazines'], 'id'), '2026 first, the last added first within it.');
        $bohol = $all['magazines'][1];
        $this->assertSame(['Tagbilaran City, Bohol', 2026, 3, 'read', 'https://cdn.test/2026.webp'], [$bohol['city'], $bohol['year'], $bohol['pages'], $bohol['words'], $bohol['cover']]);
        $this->assertStringEndsWith('/magazine/bohol-bets-on-boardrooms', $bohol['link']);
        $this->assertSame('not read yet', $all['magazines'][2]['words']);
        $this->assertStringContainsString('The words of 2 of the 3 issues are read so far', implode(' ', $all['notes']));

        $this->assertSame([$id['davao']], array_column($this->tool('magazines', ['city' => 'Davao'], $this->agentKey)['data']['magazines'], 'id'));
        $this->assertSame([$id['gensan']], array_column($this->tool('magazines', ['city' => 'South Cotabato'], $this->agentKey)['data']['magazines'], 'id'), 'By its province too.');
        $this->assertSame([$id['gensan']], array_column($this->tool('magazines', ['year' => 2025], $this->agentKey)['data']['magazines'], 'id'));
        $none = $this->tool('magazines', ['city' => 'Cebu'], $this->agentKey)['data'];
        $this->assertSame(0, $none['total']);
        $this->assertStringContainsString('No issue matches', implode(' ', $none['notes']));
    }

    public function test_words_find_the_pages_that_have_them_the_whole_phrase_first_with_a_link_to_the_page(): void
    {
        $id = $this->issues();

        $d = $this->tool('magazines', ['text' => 'Which issue talks about Costa Mira?'], $this->adminKey)['data'];

        $this->assertSame(['costa', 'mira'], $d['searched_for'], 'The words that say nothing are left out.');
        $this->assertSame([$id['bohol']], array_column($d['magazines'], 'id'), 'Davao has "mira" but not "costa".');
        $this->assertSame([[$id['bohol'], 16], [$id['bohol'], 4]], array_map(fn (array $p) => [$p['magazine_id'], $p['page']], $d['found_in_pages']), 'The page with the most mentions first.');
        $this->assertSame(6, $d['found_in_pages'][0]['mentions']);
        $this->assertStringContainsString('Costa Mira', $d['found_in_pages'][0]['snippet']);
        $this->assertStringEndsWith('/magazine/bohol-bets-on-boardrooms?page=16', $d['found_in_pages'][0]['link']);
        $this->assertSame('Bohol Bets on Boardrooms', $d['found_in_pages'][0]['title']);

        // A word in a title (an issue whose words are not read yet) is found too.
        $this->assertSame([$id['gensan']], array_column($this->tool('magazines', ['text' => 'catch'], $this->adminKey)['data']['magazines'], 'id'));
        // Within a city only.
        $this->assertSame([], $this->tool('magazines', ['text' => 'tuna', 'city' => 'Bohol'], $this->adminKey)['data']['found_in_pages']);
    }

    public function test_an_issue_has_its_contents_and_a_page_its_words(): void
    {
        $id = $this->issues();

        $issue = $this->tool('magazines', ['magazine_id' => $id['bohol']], $this->agentKey)['data'];
        $this->assertSame('Bohol Bets on Boardrooms', $issue['magazine']['title']);
        $this->assertSame([1, 4, 16], array_column($issue['contents'], 'page'));
        $this->assertStringStartsWith('MARKET UPDATE Bohol bets on boardrooms', $issue['contents'][1]['begins']);
        $this->assertStringEndsWith('?page=4', $issue['contents'][1]['link']);

        $page = $this->tool('magazines', ['magazine_id' => $id['bohol'], 'page' => 16], $this->agentKey)['data']['page'];
        $this->assertStringContainsString('Costa Mira Panglao rises near the airport', $page['words']);
        $this->assertStringEndsWith('?page=16', $page['link']);

        $missing = $this->tool('magazines', ['magazine_id' => $id['bohol'], 'page' => 99], $this->agentKey);
        $this->assertTrue($missing['is_error']);
        $this->assertStringContainsString('pages 1 to 16', $missing['text']);
        $this->assertStringContainsString('not read yet', $this->tool('magazines', ['magazine_id' => $id['gensan'], 'page' => 2], $this->agentKey)['text']);
        $this->assertTrue($this->tool('magazines', ['magazine_id' => 999], $this->agentKey)['is_error']);
        $this->assertTrue($this->tool('magazines', ['page' => 2], $this->agentKey)['is_error']);
    }

    public function test_claude_shows_the_answer_as_a_box_of_covers_that_only_loads_images_from_our_storage(): void
    {
        config(['filesystems.disks.s3.url' => 'https://covers.example.com/', 'filesystems.disks.s3.bucket' => 'fh-bucket', 'filesystems.disks.s3.region' => 'ap-southeast-1']);

        $tool = collect($this->rpc('tools/list', [], $this->agentKey)->json('result.tools'))->firstWhere('name', 'magazines');
        $this->assertSame('ui://filipinohomes/magazines', $tool['_meta']['ui']['resourceUri']);
        $this->assertSame(['model', 'app'], $tool['_meta']['ui']['visibility']);

        $page = $this->rpc('resources/read', ['uri' => 'ui://filipinohomes/magazines'], $this->agentKey);
        $this->assertSame('text/html;profile=mcp-app', $page->json('result.contents.0.mimeType'));
        // The box's own script, after the library's SDK (which can call tools; the box does not).
        $mine = Str::after((string) $page->json('result.contents.0.text'), '<script type="module">');
        $this->assertStringContainsString('onToolResult', $mine);
        $this->assertStringNotContainsString('callServerTool', $mine, 'It draws the answer and opens links; it calls no tool.');
        $this->assertStringNotContainsString('innerHTML', $mine, 'Every value goes in as text.');

        $meta = app(MagazinesApp::class)->resolvedAppMeta();
        $this->assertSame(['https://covers.example.com', 'https://fh-bucket.s3.ap-southeast-1.amazonaws.com'], $meta['csp']['resourceDomains']);
        $this->assertArrayNotHasKey('connectDomains', $meta['csp'], 'It fetches nothing.');
        $this->assertArrayNotHasKey('domain', $meta, 'As for the event box: a domain from the API host would not match the connector address.');
        $this->assertSame(['ttlMs' => 3_600_000, 'cacheScope' => 'public'], app(MagazinesApp::class)->cacheable()?->toArray());
    }

    public function test_a_word_counts_only_where_it_starts_a_word(): void
    {
        $id = $this->issues();
        DB::table('magazine_pages')->insert(['magazine_id' => $id['davao'], 'page' => 9, 'text' => 'Fortunately the market held, and tunas are landed daily.']);

        $pages = $this->tool('magazines', ['text' => 'tuna'], $this->agentKey)['data']['found_in_pages'];

        $this->assertSame([[$id['davao'], 7], [$id['davao'], 9]], array_map(fn (array $p) => [$p['magazine_id'], $p['page']], $pages), '"tunas" counts, "Fortunately" does not.');
        $this->assertSame(1, $pages[1]['mentions']);
    }

    /** a1 leads team Alpha (a1, a2); a3 is a plain agent; a6 is named like someone else. Returns the issue's id. */
    private function features(): int
    {
        foreach (['a1' => ['Victor', 'V', 'Apa'], 'a2' => ['Cheralyn', null, 'Alimurung'], 'a3' => ['Belinda', null, 'Estonia'], 'a6' => ['Jay Neil', null, 'Roiles']] as $agent => [$first, $middle, $last]) {
            DB::table('agents')->where('id', $this->id[$agent])->update(['first_name' => $first, 'middle_name' => $middle, 'last_name' => $last]);
        }

        return $this->magazine('Real Estate Superstars', 'Tagbilaran City', 'Bohol', 2026, [
            11 => 'REAL ESTATE SUPERSTAR Rising Through Real Estate. Driven by a mother\'s devotion, Belinda Estonia entered real estate. Today Belinda Estonia leads a team in Bohol.',
            12 => 'Thank you to our agents: Belinda Estonia, Victor V. Apa, Jay Kent Roiles and Cheralyn Alimurung.',
            16 => 'FEATURED DEVELOPER Costa Mira Panglao by Cebu Landmasters rises near the airport.',
        ]);
    }

    public function test_was_i_featured_an_agent_their_own_pages_a_team_leader_their_members_an_admin_anyone(): void
    {
        $issue = $this->features();

        $mine = $this->tool('magazines', ['featured' => true], $this->agentKey)['data'];
        $this->assertSame(['Belinda Estonia'], array_column($mine['featured'], 'name'));
        $belinda = $mine['featured'][0];
        $this->assertTrue($belinda['yours']);
        $this->assertStringEndsWith('/agents/belinda-estonia-'.$this->id['a3'], $belinda['profile']);
        $this->assertSame([[11, 'feature'], [12, 'mention']], array_map(fn (array $p) => [$p['page'], $p['kind']], $belinda['pages']), 'The page about her first, then her name in a list.');
        $this->assertStringEndsWith('/magazine/real-estate-superstars?page=11', $belinda['pages'][0]['link']);
        $this->assertSame('Real Estate Superstars', $belinda['pages'][0]['title']);

        // A team leader: themselves and their members (Victor V. Apa is Victor Apa); not another team's.
        $leader = $this->tool('magazines', ['featured' => true], $this->keyFor($this->id['u1']))['data'];
        $this->assertSame(['Cheralyn Alimurung', 'Victor Apa'], array_column($leader['featured'], 'name'));

        // An admin: anyone, the most features first; "Jay Kent Roiles" is not Jay Neil Roiles.
        $all = $this->tool('magazines', ['featured' => true], $this->adminKey)['data'];
        $this->assertSame(['Belinda Estonia', 'Cheralyn Alimurung', 'Victor Apa'], array_column($all['featured'], 'name'));
        $this->assertSame(['Victor Apa'], array_column($this->tool('magazines', ['featured' => true, 'text' => 'victor'], $this->adminKey)['data']['featured'], 'name'));

        $none = $this->tool('magazines', ['featured' => true], $this->keyFor($this->id['u6']))['data'];
        $this->assertSame([], $none['featured']);
        $this->assertStringContainsString('You are not named in the magazines yet', $none['notes'][0]);
        $this->assertGreaterThan(0, $issue);
    }

    public function test_was_i_featured_for_anyone_an_admin_by_their_agent_profile_or_their_own_name(): void
    {
        $this->features();
        $this->magazine('Publisher', 'Tagbilaran City', 'Bohol', 2025, [
            1 => 'PUBLISHER\'S MESSAGE Welcome home. Filipino Homes CEO Anthony Leuterio says the market is strong. Anthony Gerard O. Leuterio, Publisher',
        ]);

        // An admin with no agent profile: their account's own name.
        DB::table('users')->where('id', $this->id['admin'])->update(['name' => 'Anthony Leuterio']);
        $mine = $this->tool('magazines', ['featured' => true, 'mine' => true], $this->adminKey)['data']['featured'];
        $this->assertSame(['Anthony Leuterio'], array_column($mine, 'name'));
        $this->assertTrue($mine[0]['yours']);
        $this->assertNull($mine[0]['profile']);
        $this->assertSame('feature', $mine[0]['pages'][0]['kind'], 'Named twice on the page.');

        // An admin who has an agent profile, an inactive one: that profile's name, middle names and all.
        $founder = $this->makeUser(self::ADMIN, ['name' => 'AGL']);
        $agent = DB::table('agents')->insertGetId(['user_id' => $founder, 'first_name' => 'Anthony Gerard', 'last_name' => 'Leuterio', 'status' => 'inactive']);
        $his = $this->tool('magazines', ['featured' => true, 'mine' => true], $this->keyFor($founder))['data']['featured'];
        $this->assertSame([$agent], array_column($his, 'agent_id'));
        $this->assertStringEndsWith('/agents/anthony-gerard-leuterio-'.$agent, $his[0]['profile']);

        // Without mine an admin gets everyone (active agents); with it, an agent gets themselves only.
        $this->assertNotContains($agent, array_column($this->tool('magazines', ['featured' => true], $this->adminKey)['data']['featured'], 'agent_id'));
        $this->assertSame(['Victor Apa'], array_column($this->tool('magazines', ['featured' => true, 'mine' => true], $this->keyFor($this->id['u1']))['data']['featured'], 'name'), 'A team leader asking about themselves: not their members.');
        $this->assertSame('You are not named in the magazines yet.', $this->tool('magazines', ['featured' => true, 'mine' => true], $this->keyFor($this->id['u6']))['data']['notes'][0]);
    }

    public function test_listings_in_the_developments_an_issue_names(): void
    {
        $issue = $this->features();
        $province = DB::table('provinces')->insertGetId(['name' => 'Bohol Province']);
        $city = DB::table('cities')->insertGetId(['name' => 'Panglao', 'province_id' => $province]);
        $costa = DB::table('projects')->insertGetId(['name' => 'Costa Mira Panglao', 'slug' => 'costa-mira-panglao', 'city_id' => $city, 'prov_id' => $province]);
        $grand = DB::table('projects')->insertGetId(['name' => 'Grand Residences', 'slug' => 'grand-residences']);
        $live = $this->makeListing($this->id['a1'], ['project' => $costa, 'name' => 'Costa Mira 1BR, sea view', 'price' => 3_500_000]);
        $this->makeListing($this->id['a1'], ['project' => $costa, 'visibility' => 'private']);
        $this->makeListing($this->id['a5'], ['project' => $costa]); // an inactive agent's
        $this->makeListing($this->id['a2'], ['project' => $grand]);

        $d = $this->tool('magazines', ['magazine_id' => $issue, 'listings' => true], $this->agentKey)['data'];

        $this->assertSame('Real Estate Superstars', $d['magazine']['title']);
        $this->assertCount(1, $d['projects'], 'Grand Residences is named on no page.');
        $p = $d['projects'][0];
        $this->assertSame(['Costa Mira Panglao', 'Panglao, Bohol Province', 1], [$p['project'], $p['where'], $p['listings_total']], 'The live one only.');
        $this->assertStringEndsWith('/projects/costa-mira-panglao', $p['link']);
        $this->assertSame([['magazine_id' => $issue, 'page' => 16]], $p['named_on']);
        $this->assertSame($live, $p['listings'][0]['id']);
        $this->assertSame('Costa Mira 1BR, sea view', $p['listings'][0]['title']['text'], 'Boxed: an agent wrote it.');
        $this->assertSame(3500000, $p['listings'][0]['price']);
        $this->assertStringEndsWith('/'.DB::table('listings')->where('id', $live)->value('slug'), $p['listings'][0]['link'], 'its public page: a live listing is on the website');

        // A page address the output lock would blank a number in is not given: the row says it has no link rather than a broken one.
        DB::table('listings')->where('id', $live)->update(['slug' => 'costa-mira-call-0917-123-4567']);
        $broken = $this->tool('magazines', ['magazine_id' => $issue, 'listings' => true], $this->agentKey);
        $this->assertNull($broken['data']['projects'][0]['listings'][0]['link']);
        $this->assertStringNotContainsString('[number removed]', $broken['text']);
        DB::table('listings')->where('id', $live)->update(['slug' => 'costa-mira-1br-sea-view']);

        $byWords = $this->tool('magazines', ['text' => 'Costa Mira', 'listings' => true], $this->agentKey)['data'];
        $this->assertSame(['Costa Mira Panglao'], array_column($byWords['projects'], 'project'));
        $this->assertTrue($this->tool('magazines', ['listings' => true], $this->agentKey)['is_error']);
    }

    public function test_the_magazine_check_is_for_admins(): void
    {
        $id = $this->issues();
        DB::table('magazine_texts')->update(['chars' => 9000]);
        DB::table('magazine_texts')->where('magazine_id', $id['davao'])->update(['chars' => 120]);
        $copy = Magazine::query()->create(['title' => 'Bohol Again', 'publish_year' => 2026, 'cover_photo' => ['https://cdn.test/again.webp'], 'pdf_file' => ['https://cdn.test/again.pdf']])->id;
        foreach (DB::table('magazine_pages')->where('magazine_id', $id['bohol'])->get(['page', 'text']) as $p) {
            DB::table('magazine_pages')->insert(['magazine_id' => $copy, 'page' => $p->page, 'text' => $p->text]);
        }
        DB::table('magazine_texts')->insert(['magazine_id' => $copy, 'pdf_url' => 'https://cdn.test/again.pdf', 'pages' => 3, 'chars' => 9000, 'read_at' => now()]);

        $d = $this->tool('magazines', ['health' => true], $this->adminKey)['data'];

        $h = $d['health'];
        $this->assertSame(4, $h['issues']);
        $this->assertSame([$copy], array_column($h['no_city'], 'id'));
        $this->assertSame([[$id['bohol'], $copy]], array_map(fn (array $g) => array_column($g, 'id'), $h['same_words']), 'One PDF for two issues.');
        $this->assertSame([$id['davao']], array_column($h['pictures_only'], 'id'));
        $this->assertSame([$id['gensan']], array_column($h['not_read'], 'id'));
        $this->assertStringEndsWith('/admin/company-ecosystem/magazines', $d['dashboard']);

        $agent = $this->tool('magazines', ['health' => true], $this->agentKey);
        $this->assertTrue($agent['is_error']);
        $this->assertStringContainsString('for admins', $agent['text']);
        $this->assertSame('refused', DB::table('mcp_calls')->orderByDesc('id')->value('outcome'));
    }

    public function test_calling_it_writes_nothing_but_the_record_of_the_call(): void
    {
        $id = $this->issues();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        foreach ([[], ['text' => 'Costa Mira'], ['city' => 'Davao', 'year' => 2026], ['magazine_id' => $id['bohol']], ['magazine_id' => $id['bohol'], 'page' => 4]] as $arguments) {
            $this->assertFalse($this->tool('magazines', $arguments, $this->agentKey)['is_error']);
        }

        $this->assertNotEmpty($writes);
        foreach ($writes as $sql) {
            $this->assertSame(1, preg_match('/^\s*(?:insert\s+into|update|delete\s+from)\s+[`"\[]?(\w+)/i', $sql, $target), $sql);
            $this->assertContains($target[1], ['mcp_calls', 'mcp_keys'], $sql);
        }
    }

    public function test_the_words_are_read_from_the_pdf_page_by_page_and_read_again_when_the_pdf_changes(): void
    {
        if ((new ExecutableFinder)->find(env('GHOSTSCRIPT_BINARY', 'gs')) === null) {
            $this->markTestSkipped('Ghostscript is not installed here.');
        }
        // A fresh response each time (one canned response's body is read once); gone.pdf is not there.
        Http::fake(fn (Request $r) => str_contains($r->url(), 'gone.pdf')
            ? Http::response('', 404)
            : Http::response((string) file_get_contents(base_path('tests/Fixtures/magazine-two-pages.pdf')), 200, ['Content-Type' => 'application/pdf']));
        $id = $this->magazine('September Issue', 'Tagbilaran City', 'Bohol', 2026);
        $text = app(MagazineText::class);

        $this->assertSame([$id], $text->stale());
        ReadMagazineText::dispatchSync($id);

        $this->assertSame(['BOHOL BETS ON BOARDROOMS Costa Mira Panglao opens its second tower.', 'Dumaguete: Simplicity, Sea, and Serenity'], DB::table('magazine_pages')->where('magazine_id', $id)->orderBy('page')->pluck('text')->all());
        $row = DB::table('magazine_texts')->where('magazine_id', $id)->first();
        $this->assertSame([2, null], [(int) $row->pages, $row->error]);
        $this->assertSame([], $text->stale(), 'Read: nothing to do.');

        // A new PDF: read again on the next run.
        Magazine::query()->whereKey($id)->update(['pdf_file' => ['https://cdn.test/new.pdf']]);
        $this->assertSame([$id], $text->stale());
        $this->assertSame(0, Artisan::call('magazines:read-text'));
        $this->assertStringContainsString('September Issue: 2 pages', Artisan::output());
        $this->assertSame('https://cdn.test/new.pdf', DB::table('magazine_texts')->where('magazine_id', $id)->value('pdf_url'));

        // A PDF that cannot be fetched is kept as failed, and tried again only a day later.
        Magazine::query()->whereKey($id)->update(['pdf_file' => ['https://cdn.test/gone.pdf']]);
        Artisan::call('magazines:read-text');
        $this->assertStringContainsString('could not be fetched', (string) DB::table('magazine_texts')->where('magazine_id', $id)->value('error'));
        $this->assertSame(2, DB::table('magazine_pages')->where('magazine_id', $id)->count(), 'The words read before stay.');
        $this->assertSame([], $text->stale());
        Carbon::setTestNow(now()->addDay()->addMinute());
        $this->assertSame([$id], $text->stale());
    }
}
