<?php

namespace App\Services\Magazines;

use App\Models\Magazine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Reads the words inside a magazine's PDF, page by page, into magazine_pages, so they can be searched
 * (MagazineLibrary, the MCP server's magazines tool). Ghostscript's txtwrite does the reading — the binary the
 * upload already compresses PDFs with (PdfOptimizer) — so there is nothing new to install. A page that is only a
 * picture has no words and is kept empty.
 *
 * Runs after an issue is saved (ReadMagazineText, after the response) and from `magazines:read-text`, which the
 * scheduler runs every hour for any issue not read yet or whose PDF changed. This is the writing side; the
 * MCP tool only reads, through MagazineLibrary.
 */
final class MagazineText
{
    /** Whether the tables exist (the migration has run). */
    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('magazine_pages') && Schema::hasTable('magazine_texts');
    }

    /**
     * The issues to read: never read, read from another PDF than the one they have now, or failed more than a
     * day ago.
     *
     * @return list<int>
     */
    public function stale(): array
    {
        if (! self::ready()) {
            return [];
        }
        $read = DB::table('magazine_texts')->get(['magazine_id', 'pdf_url', 'error', 'read_at'])->keyBy('magazine_id');
        $out = [];
        foreach (Magazine::query()->get(['id', 'pdf_file']) as $m) {
            $url = $m->pdf_file[0] ?? null;
            if (! is_string($url) || $url === '') {
                continue;
            }
            $row = $read[$m->id] ?? null;
            if ($row === null || $row->pdf_url !== $url || ($row->error !== null && ($row->read_at === null || now()->subDay()->greaterThan($row->read_at)))) {
                $out[] = (int) $m->id;
            }
        }

        return $out;
    }

    /**
     * Reads one issue's PDF and keeps its pages' text, replacing what was kept before. On failure the reason is
     * kept (and the scheduler tries again a day later) and the exception rethrown.
     *
     * @return array{pages: int, chars: int}
     */
    public function read(Magazine $magazine): array
    {
        if (! self::ready()) {
            throw new RuntimeException('The magazine text tables are not there yet: run the migrations.');
        }
        $url = $magazine->pdf_file[0] ?? null;
        if (! is_string($url) || $url === '') {
            throw new RuntimeException("Magazine {$magazine->id} has no PDF.");
        }

        $dir = storage_path('app/magazine-text/'.$magazine->id.'-'.Str::random(8));
        File::ensureDirectoryExists($dir);
        try {
            $pdf = $dir.'/issue.pdf';
            $response = Http::withOptions(['sink' => $pdf, 'connect_timeout' => 10, 'timeout' => 300])->get($url);
            if (! $response->successful() || ! is_file($pdf) || filesize($pdf) === 0) {
                throw new RuntimeException("The PDF could not be fetched (HTTP {$response->status()}).");
            }

            $process = new Process([env('GHOSTSCRIPT_BINARY', 'gs'), '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=txtwrite', '-sOutputFile='.$dir.'/p%04d.txt', $pdf]);
            $process->setTimeout(300);
            $process->run();
            if (! $process->isSuccessful()) {
                throw new RuntimeException('Ghostscript could not read the PDF: '.Str::limit(trim($process->getErrorOutput()) ?: 'exit '.$process->getExitCode(), 180));
            }

            $pages = [];
            foreach (glob($dir.'/p*.txt') ?: [] as $file) {
                if (preg_match('/p(\d+)\.txt$/', $file, $m)) {
                    $pages[(int) $m[1]] = self::clean((string) file_get_contents($file));
                }
            }
            ksort($pages);
            if ($pages === []) {
                throw new RuntimeException('Ghostscript read no pages.');
            }

            $chars = array_sum(array_map('mb_strlen', $pages));
            DB::transaction(function () use ($magazine, $url, $pages, $chars): void {
                DB::table('magazine_pages')->where('magazine_id', $magazine->id)->delete();
                foreach (array_chunk($pages, 50, true) as $chunk) {
                    DB::table('magazine_pages')->insert(array_map(fn (int $page, string $text) => ['magazine_id' => $magazine->id, 'page' => $page, 'text' => $text], array_keys($chunk), $chunk));
                }
                DB::table('magazine_texts')->updateOrInsert(['magazine_id' => $magazine->id], ['pdf_url' => $url, 'pages' => count($pages), 'chars' => $chars, 'error' => null, 'read_at' => now()]);
            });

            return ['pages' => count($pages), 'chars' => $chars];
        } catch (Throwable $e) {
            DB::table('magazine_texts')->updateOrInsert(['magazine_id' => $magazine->id], ['pdf_url' => $url, 'error' => Str::limit($e->getMessage(), 250), 'read_at' => now()]);
            Log::warning('magazine.text.failed', ['magazine' => $magazine->id, 'error' => $e->getMessage()]);

            throw $e;
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /** One page's words on one line: no control characters, no runs of spaces. */
    private static function clean(string $text): string
    {
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $text)));
    }
}
