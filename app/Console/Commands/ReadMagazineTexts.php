<?php

namespace App\Console\Commands;

use App\Models\Magazine;
use App\Services\Magazines\MagazineText;
use Illuminate\Console\Command;
use Throwable;

/**
 * Reads the words inside the magazines (MagazineText): every issue not read yet, read from another PDF, or that
 * failed over a day ago; or one issue, or all of them. The scheduler runs it every hour, so the issues that were
 * there before the reading existed are read on its first run.
 */
class ReadMagazineTexts extends Command
{
    protected $signature = 'magazines:read-text {magazine? : One issue, by id} {--all : Read every issue again}';

    protected $description = 'Read the words inside the magazine PDFs, page by page, for searching';

    public function handle(MagazineText $text): int
    {
        if (! MagazineText::ready()) {
            $this->components->warn('The magazine text tables are not there yet: run the migrations.');

            return self::SUCCESS;
        }
        $ids = match (true) {
            $this->argument('magazine') !== null => [(int) $this->argument('magazine')],
            (bool) $this->option('all') => Magazine::query()->whereNotNull('pdf_file')->pluck('id')->map(fn ($id) => (int) $id)->all(),
            default => $text->stale(),
        };
        $read = 0;
        $failed = 0;
        foreach ($ids as $id) {
            $magazine = Magazine::query()->find($id);
            if ($magazine === null) {
                continue;
            }
            try {
                $got = $text->read($magazine);
                $read++;
                $this->line(sprintf('#%d %s: %d pages, %s characters', $id, $magazine->title, $got['pages'], number_format($got['chars'])));
            } catch (Throwable $e) {
                $failed++;
                $this->components->error(sprintf('#%d %s: %s', $id, $magazine->title, $e->getMessage()));
            }
        }
        $this->components->info(sprintf('Read %d issue%s%s.', $read, $read === 1 ? '' : 's', $failed > 0 ? ", {$failed} failed" : ''));

        return self::SUCCESS;
    }
}
