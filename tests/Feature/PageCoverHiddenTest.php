<?php

namespace Tests\Feature;

use App\Http\Resources\PageBuilderResource;
use App\Models\PageBuilder;
use App\Services\Listing\AgentAwardCertificatesService;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAuthTables;
use Tests\TestCase;

/**
 * "Hide cover on AgentPages": an admin keeps a poster or screenshot full of text off the /page/agents card. The
 * flag rides on the page's resource, only an admin can set it, and the agent's next banner clears it.
 */
class PageCoverHiddenTest extends TestCase
{
    use CreatesAuthTables;

    private PageBuilder $page;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.frontend.url' => '', 'services.frontend.revalidation_secret' => '', 'audit.console' => true]);

        $this->createAuthTables();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'agent']]);
        Schema::table('users', fn (Blueprint $table) => $table->text('avatar')->nullable());
        Schema::table('agents', fn (Blueprint $table) => $table->text('avatar')->nullable());
        Schema::create('page_builder', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->string('title')->nullable();
            $table->string('slug')->nullable();
            $table->json('banner')->nullable();
            $table->integer('clicks')->default(0);
            $table->integer('impressions')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        (require database_path('migrations/2026_12_22_000002_add_cover_hidden_to_page_builder.php'))->up();
        // The resource's award certificates rank every agent's listings; not what this test is about.
        $this->mock(AgentAwardCertificatesService::class)->shouldReceive('forAgent')->andReturn([]);

        $this->owner = $this->user(2);
        $agentId = DB::table('agents')->insertGetId(['user_id' => $this->owner->id, 'first_name' => 'Maria', 'last_name' => 'Buena']);
        $pageId = DB::table('page_builder')->insertGetId([
            'agent_id' => $agentId,
            'title' => 'JMVI Prime Properties',
            'slug' => 'jmvi-prime',
            'banner' => json_encode(['https://example.com/poster.webp']),
        ]);
        $this->page = PageBuilder::findOrFail($pageId);
    }

    private function user(int $roleId): User
    {
        return User::forceCreate([
            'name' => 'Person '.uniqid(),
            'email' => uniqid('u', true).'@example.com',
            'password' => 'secret',
            'role_id' => $roleId,
        ]);
    }

    public function test_an_admin_hides_and_shows_the_cover_and_each_change_is_logged(): void
    {
        Sanctum::actingAs($this->user(1));

        $this->patchJson("/api/admin/page/agents/{$this->page->id}/cover", ['hidden' => true])
            ->assertOk()
            ->assertJsonPath('data.cover_hidden', true);
        $this->assertTrue($this->page->fresh()->cover_hidden);

        $this->patchJson("/api/admin/page/agents/{$this->page->id}/cover", ['hidden' => false])
            ->assertOk()
            ->assertJsonPath('data.cover_hidden', false);

        $this->assertSame(
            ['Cover hidden on AgentPages', 'Cover shown on AgentPages'],
            DB::table('audits')->where('source', 'admin_cover_switch')->orderBy('id')->pluck('description')->all(),
        );
    }

    public function test_an_agent_cannot_hide_a_cover(): void
    {
        Sanctum::actingAs($this->owner);

        $this->patchJson("/api/admin/page/agents/{$this->page->id}/cover", ['hidden' => true])->assertForbidden();
        $this->assertFalse($this->page->fresh()->cover_hidden);
    }

    public function test_the_value_is_required(): void
    {
        Sanctum::actingAs($this->user(1));

        $this->patchJson("/api/admin/page/agents/{$this->page->id}/cover", [])->assertUnprocessable();
    }

    public function test_the_resource_carries_the_flag(): void
    {
        $this->assertFalse((new PageBuilderResource($this->page->fresh()))->toArray(request())['cover_hidden'] ?? null);

        DB::table('page_builder')->where('id', $this->page->id)->update(['cover_hidden' => true]);
        $this->assertTrue($this->page->fresh()->cover_hidden);
    }

    public function test_a_new_banner_from_the_agent_brings_the_cover_back(): void
    {
        DB::table('page_builder')->where('id', $this->page->id)->update(['cover_hidden' => true]);
        Sanctum::actingAs($this->owner);

        // Saving other fields keeps it hidden ...
        $this->patchJson("/api/page/agents/{$this->page->id}", ['title' => 'JMVI Prime'])->assertOk();
        $this->assertTrue($this->page->fresh()->cover_hidden);

        // ... a new banner shows it again.
        $this->patchJson("/api/page/agents/{$this->page->id}", ['banner' => ['https://example.com/clear-photo.webp']])->assertOk();
        $this->assertFalse($this->page->fresh()->cover_hidden);
    }
}
