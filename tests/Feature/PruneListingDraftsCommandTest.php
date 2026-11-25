<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The nightly housekeeping of prepared listings is scheduled on every server, including one that has not run the
 * migration yet: there it has nothing to do, and must not fail every night.
 */
class PruneListingDraftsCommandTest extends TestCase
{
    public function test_it_does_nothing_and_does_not_fail_before_the_migration_has_run(): void
    {
        $this->assertFalse(Schema::hasTable('listing_drafts'));

        $this->artisan('fhmcp:prune-drafts')
            ->expectsOutputToContain('not set up on this server yet')
            ->assertSuccessful();
    }
}
