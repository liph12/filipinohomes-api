<?php

namespace App\Console\Commands;

use App\Http\Controllers\Admin\SiteUpdateAdminController;
use App\Models\Audit;
use App\Models\SiteUpdate;
use App\Models\SiteUpdateImage;
use App\Services\SiteUpdateImageService;
use App\Support\SiteUpdateSchema;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Turn the entry bundles kept in the repository into DRAFT "What's new" entries.
 *
 * Every feature that ships gets a bundle next to it: a folder `database/site-updates/<date>-<key>/` holding `entry.json`
 * (the text, the audience, the page "Try it" opens, the notes for admins) and the screenshots it names. This command
 * reads them and writes drafts; an admin reads each one on the Updates page and publishes it. Nothing here ever
 * publishes, so nothing reaches an agent without a person pressing the button.
 *
 *   php artisan updates:import --all           every bundle
 *   php artisan updates:import 2026-12-14-x    the named bundles
 *   --dry-run                                  check the bundles and say what would happen
 *   --force                                    also update an entry an admin has already edited or published
 *
 * A second run is safe: a bundle is found again by its folder name (`import_key`); a picture whose file is already on the
 * entry is not uploaded twice; and an entry that has been published, or that an admin has edited, is left alone unless
 * --force.
 *
 * A bundle with text the site would damage is refused whole. Every request to the API has its tags stripped, so the same
 * text typed in the editor would lose whatever follows a "<" and a letter; the importer holds bundles to that rule.
 * Pictures must carry a description (alt text), and nothing real (a client, a phone number) may be in one.
 */
class ImportSiteUpdates extends Command
{
    protected $signature = 'updates:import
        {bundles?* : Folder names under the bundles directory}
        {--all : Import every bundle}
        {--force : Also update an entry that was published or edited by an admin}
        {--dry-run : Check the bundles and report; write nothing}
        {--path= : The bundles directory (default database/site-updates)}';

    protected $description = 'Import "What\'s new" entry bundles from database/site-updates as drafts (never publishes).';

    private const TEXT_FIELDS = ['title', 'summary', 'what_changed', 'where_to_find', 'what_to_do', 'internal_notes', 'try_path', 'feature_key'];

    public function handle(SiteUpdateImageService $images): int
    {
        if (! SiteUpdateSchema::ready()) {
            $this->warn('The Updates tables do not exist yet (migration 2026_12_14_000001). Nothing imported.');

            return self::SUCCESS;
        }

        // Console model auditing is off by default; the import writes its own audit rows instead (below).
        $root = rtrim((string) ($this->option('path') ?: database_path('site-updates')), '/');
        $names = $this->option('all') ? $this->allBundles($root) : (array) $this->argument('bundles');

        if ($names === []) {
            $this->warn('No bundles named. Give folder names, or --all.');

            return self::SUCCESS;
        }

        $failed = 0;
        $rows = [];

        foreach ($names as $name) {
            try {
                $rows[] = [$name, ...$this->importOne($root, (string) $name, $images)];
            } catch (RuntimeException $e) {
                $failed++;
                $rows[] = [$name, 'REFUSED', $e->getMessage()];
            } catch (Throwable $e) {
                $failed++;
                Log::warning('updates:import failed', ['bundle' => $name, 'error' => $e->getMessage()]);
                $rows[] = [$name, 'ERROR', $e->getMessage()];
            }
        }

        $this->table(['Bundle', 'Result', 'Detail'], $rows);
        $this->line($this->option('dry-run') ? 'Dry run: nothing was written.' : 'Drafts are on the admin Updates page. Review, then publish.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<string> */
    private function allBundles(string $root): array
    {
        if (! File::isDirectory($root)) {
            return [];
        }

        return collect(File::directories($root))->map(fn ($d) => basename($d))->sort()->values()->all();
    }

    /** @return array{0: string, 1: string} result, detail */
    private function importOne(string $root, string $name, SiteUpdateImageService $images): array
    {
        if (! preg_match('/^[A-Za-z0-9._-]{1,150}$/', $name)) {
            throw new RuntimeException('Not a bundle folder name.');
        }

        $dir = $root.'/'.$name;
        $file = $dir.'/entry.json';
        if (! File::isFile($file)) {
            throw new RuntimeException("No entry.json in {$name}.");
        }

        $entry = json_decode((string) File::get($file), true);
        if (! is_array($entry)) {
            throw new RuntimeException('entry.json is not valid JSON.');
        }

        $data = $this->validated($entry, $dir);
        $pictures = $entry['images'] ?? [];

        $existing = SiteUpdate::withTrashed()->where('import_key', $name)->first();

        if ($existing?->trashed()) {
            return ['skipped', 'The entry was deleted on the Updates page.'];
        }

        if ($existing && ! $this->option('force') && ($existing->status !== SiteUpdate::STATUS_DRAFT || $existing->updated_by !== null)) {
            return ['skipped', $existing->status !== SiteUpdate::STATUS_DRAFT ? "Already {$existing->status}." : 'Edited by an admin since it was imported.'];
        }

        if ($this->option('dry-run')) {
            return [$existing ? 'would update' : 'would create', count($pictures).' picture(s)'];
        }

        $update = $existing ?? new SiteUpdate;
        $before = $existing ? $existing->only(array_keys($data)) : null;
        $update->fill($data);
        if (! $existing) {
            $update->import_key = $name;
            $update->status = SiteUpdate::STATUS_DRAFT;
        }
        $update->save();

        $uploaded = $skipped = 0;
        foreach ($pictures as $i => $picture) {
            $path = $dir.'/'.$picture['file'];
            $hash = sha1_file($path);

            $known = SiteUpdateImage::query()->where('site_update_id', $update->id)->where('source_hash', $hash)->first();
            if ($known) {
                // Already uploaded: the file stays, but the words about it follow the bundle (a reworded caption).
                $known->fill([
                    'kind' => $picture['kind'] ?? $known->kind,
                    'admin_only' => (bool) ($picture['admin_only'] ?? false),
                    'alt' => $picture['alt'],
                    'caption' => $picture['caption'] ?? null,
                ])->save();
                $skipped++;

                continue;
            }

            $images->store($update, new UploadedFile($path, basename($path), File::mimeType($path), null, true), [
                'kind' => $picture['kind'] ?? 'plain',
                'admin_only' => (bool) ($picture['admin_only'] ?? false),
                'wide' => (bool) ($picture['wide'] ?? false),
                'alt' => $picture['alt'],
                'caption' => $picture['caption'] ?? null,
                'source_hash' => $hash,
            ]);
            $uploaded++;
        }

        $this->audit($update, $existing ? 'updated' : 'created', $before, $data, $name);

        return [$existing ? 'updated' : 'created', "{$uploaded} picture(s) uploaded".($skipped ? ", {$skipped} already there" : '')];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function validated(array $entry, string $dir): array
    {
        foreach (['title', 'summary', 'kind', 'area', 'audience'] as $required) {
            if (! isset($entry[$required]) || $entry[$required] === '' || $entry[$required] === []) {
                throw new RuntimeException("Missing {$required}.");
            }
        }

        $limits = ['title' => 160, 'summary' => 500, 'what_changed' => 1200, 'where_to_find' => 400, 'what_to_do' => 600, 'internal_notes' => 5000];
        foreach (self::TEXT_FIELDS as $field) {
            $value = $entry[$field] ?? null;
            if ($value === null) {
                continue;
            }
            if (! is_string($value)) {
                throw new RuntimeException("{$field} must be text.");
            }
            // The site strips tags from every request; what it would change here it would change in the editor too.
            if (strip_tags($value) !== $value) {
                throw new RuntimeException("{$field} has a \"<\" followed by a letter, which the site would cut. Write \"Listings > My Listings\" with spaces.");
            }
            if (isset($limits[$field]) && mb_strlen($value) > $limits[$field]) {
                throw new RuntimeException("{$field} is longer than {$limits[$field]} characters.");
            }
        }

        if (! in_array($entry['kind'], SiteUpdate::KINDS, true)) {
            throw new RuntimeException('kind must be one of: '.implode(', ', SiteUpdate::KINDS).'.');
        }
        if (! in_array($entry['area'], SiteUpdate::AREAS, true)) {
            throw new RuntimeException('area must be one of: '.implode(', ', SiteUpdate::AREAS).'.');
        }

        $audience = SiteUpdate::cleanAudience($entry['audience']);
        if ($audience === [] || count($audience) !== count(array_unique((array) $entry['audience']))) {
            throw new RuntimeException('audience must be a list of: '.implode(', ', SiteUpdate::AUDIENCES).'.');
        }

        if (! empty($entry['try_path']) && ! preg_match(SiteUpdateAdminController::TRY_PATH, $entry['try_path'])) {
            throw new RuntimeException('try_path must be a page inside the dashboard, like /agent/my-listings.');
        }
        if (! empty($entry['feature_key']) && ! preg_match('/^[a-z0-9_]{1,64}$/', $entry['feature_key'])) {
            throw new RuntimeException('feature_key uses lowercase letters, numbers and underscores.');
        }

        foreach ((array) ($entry['images'] ?? []) as $i => $picture) {
            $n = $i + 1;
            if (empty($picture['file']) || ! is_string($picture['file']) || str_contains($picture['file'], '..') || str_starts_with($picture['file'], '/')) {
                throw new RuntimeException("Picture {$n}: file must be a name inside the bundle folder.");
            }
            if (! File::isFile($dir.'/'.$picture['file'])) {
                throw new RuntimeException("Picture {$n}: {$picture['file']} is not in the folder.");
            }
            if (empty($picture['alt']) || ! is_string($picture['alt'])) {
                throw new RuntimeException("Picture {$n}: it needs an alt text, the description a screen reader reads.");
            }
            if (strip_tags($picture['alt'].($picture['caption'] ?? '')) !== $picture['alt'].($picture['caption'] ?? '')) {
                throw new RuntimeException("Picture {$n}: the alt text or caption has a \"<\" followed by a letter.");
            }
            if (isset($picture['kind']) && ! in_array($picture['kind'], SiteUpdateImage::KINDS, true)) {
                throw new RuntimeException("Picture {$n}: kind must be one of: ".implode(', ', SiteUpdateImage::KINDS).'.');
            }
        }

        $data = [];
        foreach (['title', 'summary', 'what_changed', 'where_to_find', 'what_to_do', 'kind', 'area', 'show_popup', 'is_pinned', 'try_path', 'feature_key', 'internal_notes'] as $field) {
            if (array_key_exists($field, $entry)) {
                $value = $entry[$field];
                $data[$field] = is_string($value) && trim($value) === '' ? null : $value;
            }
        }
        $data['audience'] = $audience;

        return $data;
    }

    /** Model auditing is off in the console, so the import records itself (System Logs, category "updates"). */
    private function audit(SiteUpdate $update, string $event, ?array $before, array $data, string $bundle): void
    {
        try {
            Audit::create([
                'user_id' => null,
                'user_type' => null,
                'user_role' => 'system',
                'user_name' => 'updates:import',
                'event' => $event,
                'category' => 'updates',
                'source' => 'updates_import',
                'auditable_type' => SiteUpdate::class,
                'auditable_id' => $update->id,
                'subject_label' => $update->title,
                'description' => "Imported from bundle {$bundle} as a draft",
                'old_values' => $before,
                'new_values' => collect($data)->only(['title', 'summary', 'kind', 'area', 'audience', 'feature_key', 'try_path'])->all(),
            ]);
        } catch (Throwable $e) {
            // The entry is saved; a failed log line must not undo or hide it.
            Log::warning('updates:import audit write failed', ['bundle' => $bundle, 'error' => $e->getMessage()]);
        }
    }
}
