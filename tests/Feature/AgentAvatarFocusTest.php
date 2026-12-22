<?php

namespace Tests\Feature;

use App\Http\Resources\AgentResource;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAuthTables;
use Tests\TestCase;

/**
 * The face position behind the public cards' head-and-shoulders crop: agents.avatar_focus, emitted by AgentResource
 * only while it was measured on the photo being emitted, and filled by agents:import-avatar-focus.
 */
class AgentAvatarFocusTest extends TestCase
{
    use CreatesAuthTables;

    private const PHOTO = 'https://filipinohomes123.s3.ap-southeast-1.amazonaws.com/filipinohomes-new/profiles/lindy.webp';

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthTables();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'agent']]);
        Schema::table('users', fn (Blueprint $table) => $table->text('avatar')->nullable());
        Schema::table('agents', fn (Blueprint $table) => $table->text('avatar')->nullable());
        (require database_path('migrations/2026_12_22_000001_add_avatar_focus_to_agents.php'))->up();
        // What AgentResource reads besides the agent (empty here).
        Schema::create('page_builder', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->string('slug')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('team_agents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('agent_id');
            $table->boolean('is_leader')->default(false);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        $this->file = tempnam(sys_get_temp_dir(), 'focus');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function agent(?string $rawAvatar, ?string $userAvatar = null): Agent
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Lindy Montero',
            'email' => uniqid('a', true).'@example.com',
            'password' => 'secret',
            'role_id' => 2,
            'avatar' => $userAvatar,
        ]);
        // Raw writes: the three formats the column holds in production (plain URL, ["url"], "url" as JSON).
        $id = DB::table('agents')->insertGetId([
            'user_id' => $userId,
            'first_name' => 'Lindy',
            'last_name' => 'Montero',
            'avatar' => $rawAvatar,
        ]);

        return Agent::with('user')->findOrFail($id);
    }

    private function emitted(Agent $agent): ?array
    {
        return (new AgentResource($agent->fresh('user')))->toArray(request())['avatar_focus'];
    }

    private function focus(array $extra = []): array
    {
        return array_merge(['x' => 0.491, 'y' => 0.199, 'w' => 0.139, 'ar' => 0.995, 'src' => self::PHOTO], $extra);
    }

    private function scan(array $rows): void
    {
        file_put_contents($this->file, json_encode($rows));
    }

    public function test_the_focus_is_emitted_for_the_photo_it_was_measured_on_in_every_stored_format(): void
    {
        foreach ([json_encode([self::PHOTO]), json_encode(self::PHOTO)] as $raw) {
            $agent = $this->agent($raw);
            DB::table('agents')->where('id', $agent->id)->update(['avatar_focus' => json_encode($this->focus())]);

            $this->assertSame(['x' => 0.491, 'y' => 0.199, 'w' => 0.139, 'ar' => 0.995], $this->emitted($agent), $raw);
        }

        // A plain-URL row decodes to null through the cast, so the user's photo is the one emitted.
        $agent = $this->agent(self::PHOTO, self::PHOTO);
        DB::table('agents')->where('id', $agent->id)->update(['avatar_focus' => json_encode($this->focus())]);
        $this->assertNotNull($this->emitted($agent));
    }

    public function test_a_new_photo_drops_the_old_focus(): void
    {
        $agent = $this->agent(json_encode([self::PHOTO]));
        DB::table('agents')->where('id', $agent->id)->update(['avatar_focus' => json_encode($this->focus())]);

        $agent->fresh()->update(['avatar' => ['https://filipinohomes123.s3.ap-southeast-1.amazonaws.com/filipinohomes-new/profiles/new.webp']]);

        $this->assertNull($this->emitted($agent));
    }

    public function test_no_focus_or_a_bad_one_emits_null(): void
    {
        $agent = $this->agent(json_encode([self::PHOTO]));
        $this->assertNull($this->emitted($agent));

        foreach ([['x' => 1.4], ['w' => 0], ['ar' => 9], ['y' => 'top']] as $bad) {
            DB::table('agents')->where('id', $agent->id)->update(['avatar_focus' => json_encode($this->focus($bad))]);
            $this->assertNull($this->emitted($agent), json_encode($bad));
        }
    }

    public function test_the_import_reports_without_force_and_writes_only_where_the_photo_still_matches(): void
    {
        $same = $this->agent(json_encode([self::PHOTO]));
        $changed = $this->agent(json_encode(['https://filipinohomes123.s3.ap-southeast-1.amazonaws.com/filipinohomes-new/profiles/other.webp']));
        $this->scan([
            ['agent_id' => $same->id, ...$this->focus()],
            ['agent_id' => $changed->id, ...$this->focus()],
            ['agent_id' => 999999, ...$this->focus()],
            ['agent_id' => $same->id + 1000, 'x' => 2] + $this->focus(),
        ]);

        $this->artisan('agents:import-avatar-focus', ['--file' => $this->file])->assertSuccessful();
        $this->assertNull(DB::table('agents')->where('id', $same->id)->value('avatar_focus'));

        $this->artisan('agents:import-avatar-focus', ['--file' => $this->file, '--force' => true])
            ->expectsOutputToContain('Stored the face position for 1 agents.')
            ->assertSuccessful();

        $this->assertSame(['x' => 0.491, 'y' => 0.199, 'w' => 0.139, 'ar' => 0.995], $this->emitted($same));
        $this->assertNull(DB::table('agents')->where('id', $changed->id)->value('avatar_focus'));
        $this->assertSame(0, DB::table('audits')->count());
    }

    public function test_running_the_import_again_writes_nothing_new(): void
    {
        $agent = $this->agent(json_encode([self::PHOTO]));
        $this->scan([['agent_id' => $agent->id, ...$this->focus()]]);

        $this->artisan('agents:import-avatar-focus', ['--file' => $this->file, '--force' => true])->assertSuccessful();
        $this->artisan('agents:import-avatar-focus', ['--file' => $this->file, '--force' => true])
            ->expectsOutputToContain('Stored the face position for 0 agents.')
            ->assertSuccessful();
    }

    public function test_the_import_refuses_before_the_migration(): void
    {
        Schema::table('agents', fn (Blueprint $table) => $table->dropColumn('avatar_focus'));
        $this->scan([]);

        $this->artisan('agents:import-avatar-focus', ['--file' => $this->file])->assertFailed();
    }
}
