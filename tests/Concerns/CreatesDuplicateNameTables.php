<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Duplicate Names page's schema for a test: the agent-config fixture, then the REAL migrations that add
 * agents.lr_fire_certificates / lr_role_id and the dismissals table — so the columns under test are the shipped ones.
 *
 * A test of "before the migrations have run" simply does not call createDuplicateNameMigrations().
 */
trait CreatesDuplicateNameTables
{
    use CreatesAgentConfigTables;

    protected function createDuplicateNameMigrations(): void
    {
        // The status sync's own bookkeeping column, which the shared fixture lacks (LrEmploymentRecorder::record() writes it).
        if (! Schema::hasColumn('agents', 'lr_employment_changed_at')) {
            Schema::table('agents', fn (Blueprint $table) => $table->timestamp('lr_employment_changed_at')->nullable());
        }

        (require database_path('migrations/2026_12_17_000003_add_lr_fire_and_role_to_agents.php'))->up();
        (require database_path('migrations/2026_12_17_000004_create_agent_duplicate_dismissals_table.php'))->up();
    }

    /** An agent with LR's last answer recorded. @param array<string, mixed> $lr @return array{0:int,1:int} */
    protected function makeDuplicate(string $first, string $last, string $email, array $lr = [], array $agent = [], array $user = []): array
    {
        return $this->makeAgent(
            array_merge(['first_name' => $first, 'last_name' => $last], $lr, $agent),
            array_merge(['name' => "$first $last", 'email' => $email], $user),
        );
    }
}
