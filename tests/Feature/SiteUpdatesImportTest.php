<?php

namespace Tests\Feature;

use App\Models\SiteUpdate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesSiteUpdateTables;
use Tests\TestCase;

/**
 * updates:import — bundles in the repository become DRAFT entries; nothing is ever published, a second run is safe, and a
 * bundle the site would damage is refused whole.
 */
class SiteUpdatesImportTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesSiteUpdateTables;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->createExecutiveReportTables();
        $this->createSiteUpdateTables();
        // The fixture's audits table is trimmed: the import's own row uses these.
        Schema::table('audits', function (Blueprint $table) {
            $table->string('category', 64)->nullable();
            $table->string('user_role', 32)->nullable();
            $table->string('subject_label')->nullable();
            $table->string('description', 500)->nullable();
        });

        $this->root = sys_get_temp_dir().'/site-updates-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function png(string $path, int $w = 600, int $h = 900, int $shade = 120): void
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, $shade, 200, 220));
        imagepng($im, $path);
    }

    /** A bundle on disk. */
    private function bundle(string $name, array $entry = [], array $pictures = ['01-phone.png' => 120]): string
    {
        $dir = $this->root.'/'.$name;
        File::makeDirectory($dir);
        foreach ($pictures as $file => $shade) {
            $this->png($dir.'/'.$file, 600, 900, $shade);
        }

        File::put($dir.'/entry.json', json_encode($entry + [
            'title' => 'Mark a listing sold in one tap',
            'summary' => 'Close a listing from its card.',
            'what_changed' => 'Each active card has a Mark sold button.',
            'where_to_find' => 'My Listings',
            'what_to_do' => 'Nothing.',
            'kind' => 'new',
            'area' => 'listings',
            'audience' => ['agent'],
            'try_path' => '/agent/my-listings',
            'feature_key' => 'mark_sold',
            'internal_notes' => 'api 0a37c2e6',
            'images' => array_map(fn ($file) => ['file' => $file, 'kind' => 'highlight', 'alt' => 'The Mark sold button, outlined', 'caption' => 'Tap it'], array_keys($pictures)),
        ]));

        return $name;
    }

    private function import(array $args = []): PendingCommand
    {
        return $this->artisan('updates:import', ['--path' => $this->root] + $args);
    }

    public function test_a_bundle_becomes_a_draft_with_its_pictures_and_an_audit_row(): void
    {
        $name = $this->bundle('2026-12-14-mark-sold');

        $this->import(['--all' => true])->assertExitCode(0)->expectsOutputToContain('created');

        $update = SiteUpdate::query()->where('import_key', $name)->firstOrFail();
        $this->assertSame('draft', $update->status, 'an import never publishes');
        $this->assertNull($update->published_at);
        $this->assertSame(['agent'], $update->audience);
        $this->assertSame('mark_sold', $update->feature_key);
        $this->assertSame('api 0a37c2e6', $update->internal_notes);

        $image = DB::table('site_update_images')->first();
        $this->assertSame('The Mark sold button, outlined', $image->alt);
        $this->assertSame(sha1_file($this->root.'/'.$name.'/01-phone.png'), $image->source_hash);
        $this->assertStringEndsWith('.webp', $image->image_url);
        Storage::disk('s3')->assertExists($image->s3_key);

        $audit = DB::table('audits')->where('category', 'updates')->first();
        $this->assertSame('created', $audit->event);
        $this->assertSame('updates_import', $audit->source);
        $this->assertSame($update->id, (int) $audit->auditable_id);
    }

    public function test_a_second_run_changes_nothing_and_uploads_nothing_again(): void
    {
        $this->bundle('2026-12-14-mark-sold');
        $this->import(['--all' => true])->assertExitCode(0);
        $files = count(Storage::disk('s3')->allFiles());

        $this->import(['--all' => true])->assertExitCode(0)->expectsOutputToContain('already there');

        $this->assertSame(1, DB::table('site_updates')->count());
        $this->assertSame(1, DB::table('site_update_images')->count());
        $this->assertSame($files, count(Storage::disk('s3')->allFiles()));
    }

    public function test_an_untouched_draft_follows_the_bundle_and_a_new_picture_is_added(): void
    {
        $name = $this->bundle('2026-12-14-mark-sold');
        $this->import(['--all' => true])->assertExitCode(0);

        $this->png($this->root.'/'.$name.'/02-second.png', 600, 900, 50);
        $entry = json_decode(File::get($this->root.'/'.$name.'/entry.json'), true);
        $entry['title'] = 'Close a sale in one tap';
        $entry['images'][] = ['file' => '02-second.png', 'kind' => 'plain', 'alt' => 'The undo bar'];
        File::put($this->root.'/'.$name.'/entry.json', json_encode($entry));

        $this->import(['--all' => true])->assertExitCode(0)->expectsOutputToContain('updated');

        $this->assertSame('Close a sale in one tap', SiteUpdate::query()->where('import_key', $name)->value('title'));
        $this->assertSame(2, DB::table('site_update_images')->count());
    }

    public function test_an_entry_an_admin_edited_or_published_is_left_alone_unless_forced(): void
    {
        $edited = $this->bundle('2026-12-14-edited');
        $published = $this->bundle('2026-12-14-published', ['title' => 'Second entry']);
        $this->import(['--all' => true])->assertExitCode(0);

        SiteUpdate::query()->where('import_key', $edited)->update(['title' => 'Admin wording', 'updated_by' => 7]);
        SiteUpdate::query()->where('import_key', $published)->update(['status' => 'published', 'published_at' => now()]);

        $this->import(['--all' => true])->assertExitCode(0)->expectsOutputToContain('Edited by an admin')->expectsOutputToContain('Already published');
        $this->assertSame('Admin wording', SiteUpdate::query()->where('import_key', $edited)->value('title'));
        $this->assertSame('Second entry', SiteUpdate::query()->where('import_key', $published)->value('title'));

        // Forced, the bundle wins again, and the published entry stays published.
        $this->import(['--all' => true, '--force' => true])->assertExitCode(0);
        $this->assertSame('Mark a listing sold in one tap', SiteUpdate::query()->where('import_key', $edited)->value('title'));
        $this->assertSame('published', SiteUpdate::query()->where('import_key', $published)->value('status'));
    }

    public function test_an_entry_deleted_on_the_page_is_not_brought_back(): void
    {
        $name = $this->bundle('2026-12-14-mark-sold');
        $this->import(['--all' => true])->assertExitCode(0);
        SiteUpdate::query()->where('import_key', $name)->firstOrFail()->delete();

        $this->import(['--all' => true])->assertExitCode(0)->expectsOutputToContain('deleted');
        $this->assertSame(0, SiteUpdate::query()->count());
    }

    public function test_text_the_site_would_cut_refuses_the_bundle_and_the_others_still_import(): void
    {
        $this->bundle('2026-12-14-bad', ['what_changed' => 'Tap <Mark sold> on the card']);
        $this->bundle('2026-12-14-good');

        $this->import(['--all' => true])->assertExitCode(1)->expectsOutputToContain('REFUSED');

        $this->assertSame(['2026-12-14-good'], SiteUpdate::query()->pluck('import_key')->all());
    }

    public function test_a_greater_than_sign_with_spaces_is_fine(): void
    {
        $this->bundle('2026-12-14-arrows', ['where_to_find' => 'Listings > My Listings', 'what_to_do' => 'Use price < 5M or > 1M (with spaces)']);

        $this->import(['--all' => true])->assertExitCode(0);

        $this->assertSame('Listings > My Listings', SiteUpdate::query()->value('where_to_find'));
    }

    public function test_bad_bundles_are_refused_whole(): void
    {
        $cases = [
            'bad-path' => ['try_path' => '//evil.example'],
            'bad-kind' => ['kind' => 'huge'],
            'bad-area' => ['area' => 'nowhere'],
            'bad-audience' => ['audience' => ['clients']],
            'no-title' => ['title' => ''],
            'bad-key' => ['feature_key' => 'Mark Sold!'],
            'too-long' => ['summary' => str_repeat('a', 501)],
        ];
        foreach ($cases as $name => $override) {
            $this->bundle($name, $override);
        }

        $this->import(['--all' => true])->assertExitCode(1);

        $this->assertSame(0, SiteUpdate::query()->count());
        $this->assertSame(0, DB::table('site_update_images')->count());
    }

    public function test_pictures_need_a_description_and_must_stay_inside_the_folder(): void
    {
        $this->bundle('no-alt', ['images' => [['file' => '01-phone.png']]]);
        $this->bundle('missing-file', ['images' => [['file' => 'nope.png', 'alt' => 'x']]]);
        $this->bundle('traversal', ['images' => [['file' => '../no-alt/01-phone.png', 'alt' => 'x']]]);
        $this->bundle('bad-picture-kind', ['images' => [['file' => '01-phone.png', 'alt' => 'x', 'kind' => 'gif']]]);

        $this->import(['--all' => true])->assertExitCode(1);

        $this->assertSame(0, SiteUpdate::query()->count());
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->bundle('2026-12-14-mark-sold');

        $this->import(['--all' => true, '--dry-run' => true])->assertExitCode(0)->expectsOutputToContain('would create');

        $this->assertSame(0, SiteUpdate::query()->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_a_named_bundle_only_and_an_unsafe_name_is_refused(): void
    {
        $this->bundle('2026-12-14-one');
        $this->bundle('2026-12-14-two');

        $this->import(['bundles' => ['2026-12-14-one']])->assertExitCode(0);
        $this->assertSame(['2026-12-14-one'], SiteUpdate::query()->pluck('import_key')->all());

        $this->import(['bundles' => ['../etc']])->assertExitCode(1)->expectsOutputToContain('Not a bundle folder name');
    }

    public function test_before_the_migration_it_does_nothing_and_exits_cleanly(): void
    {
        $this->bundle('2026-12-14-mark-sold');
        (require database_path('migrations/2026_12_14_000001_create_site_updates_tables.php'))->down();

        $this->import(['--all' => true])->assertExitCode(0)->expectsOutputToContain('do not exist yet');
    }

    public function test_the_audit_line_failing_does_not_undo_the_import(): void
    {
        $this->bundle('2026-12-14-mark-sold');
        Schema::drop('audits');

        $this->import(['--all' => true])->assertExitCode(0);

        $this->assertSame(1, SiteUpdate::query()->count());
    }
}
