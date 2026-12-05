<?php

namespace Tests\Concerns;

/**
 * The company events tables as the migrations leave them: the two that made them and the one that gave events days, a
 * video, a map pin and their own sign-up questions. The suite builds its tables from the migrations by name
 * (the full set is MySQL-only), so a migration that adds to these tables is named here, once, and not in every test.
 */
trait CreatesCompanyEventTables
{
    protected function createCompanyEventTables(): void
    {
        foreach ([
            '2026_09_07_000001_create_company_events_tables.php',
            '2026_09_15_000001_add_public_page_and_registrations_to_company_events.php',
            '2026_12_06_000001_add_days_video_pin_and_fields_to_company_events.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
    }
}
