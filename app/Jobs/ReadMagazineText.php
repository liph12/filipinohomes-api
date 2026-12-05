<?php

namespace App\Jobs;

use App\Models\Magazine;
use App\Services\Magazines\MagazineText;
use Illuminate\Foundation\Bus\Dispatchable;
use Throwable;

/**
 * Reads a magazine's words right after it is saved (dispatched after the response, so the dashboard does not
 * wait, and no queue worker is needed). A failure is kept on the issue and `magazines:read-text` tries again.
 */
class ReadMagazineText
{
    use Dispatchable;

    public function __construct(public readonly int $magazineId) {}

    public function handle(MagazineText $text): void
    {
        $magazine = Magazine::query()->find($this->magazineId);
        if ($magazine === null || ! MagazineText::ready()) {
            return;
        }
        try {
            $text->read($magazine);
        } catch (Throwable) {
            // Kept on the issue (magazine_texts.error) and logged; the hourly command tries again.
        }
    }
}
