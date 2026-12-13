<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LeuterioreRealty\LrAgentBackfillService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesAuthTables;
use Tests\TestCase;

/**
 * LrAgentBackfillService links the login email as agents.lr_email only when Leuterio Realty has FOUND that address.
 *
 * It used to copy it for every agent, which marked about 58% of them as "linked" under an address LR does not know and
 * used up the unique slot the real LR address has to go in. Birthdate, gender and region are filled in these agents so
 * nothing here needs to reach LR.
 */
class LrAgentBackfillLrEmailTest extends TestCase
{
    use CreatesAuthTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthTables();
        Http::preventStrayRequests();
    }

    private function user(string $email, array $agent = []): User
    {
        $roleId = DB::table('roles')->insertGetId(['name' => 'agent']);
        $userId = DB::table('users')->insertGetId(['name' => $email, 'email' => $email, 'password' => 'x', 'role_id' => $roleId]);
        DB::table('agents')->insert($agent + [
            'user_id' => $userId, 'first_name' => 'Ana', 'last_name' => 'Test', 'status' => 'active',
            'birthdate' => '1990-01-01', 'gender' => 'female', 'region' => 'cebu', 'lr_state' => 'Cebu',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::findOrFail($userId)->loadMissing('agent');
    }

    private function lrEmail(User $user): ?string
    {
        return DB::table('agents')->where('user_id', $user->id)->value('lr_email');
    }

    public function test_the_login_email_is_linked_once_lr_has_found_it(): void
    {
        $user = $this->user('found@example.test', ['lr_employment_lookup' => 'found']);

        app(LrAgentBackfillService::class)->backfill($user);

        $this->assertSame('found@example.test', $this->lrEmail($user));
    }

    public function test_it_is_not_linked_for_an_agent_lr_does_not_know_or_has_not_been_asked_about(): void
    {
        foreach (['not_found' => 'a@example.test', 'error' => 'b@example.test', null => 'c@example.test'] as $lookup => $email) {
            $user = $this->user($email, ['lr_employment_lookup' => $lookup]);

            app(LrAgentBackfillService::class)->backfill($user);

            $this->assertNull($this->lrEmail($user), 'lookup: '.var_export($lookup, true));
        }
    }

    public function test_it_is_not_linked_when_another_agent_already_holds_the_address(): void
    {
        $this->user('someone@example.test', ['lr_email' => 'taken@example.test']);
        $user = $this->user('taken@example.test', ['lr_employment_lookup' => 'found']);

        app(LrAgentBackfillService::class)->backfill($user);

        $this->assertNull($this->lrEmail($user), 'lr_email is unique');
    }

    public function test_an_lr_email_already_there_is_never_overwritten(): void
    {
        $user = $this->user('login@example.test', ['lr_employment_lookup' => 'found', 'lr_email' => 'work@lr.example.test']);

        app(LrAgentBackfillService::class)->backfill($user);

        $this->assertSame('work@lr.example.test', $this->lrEmail($user));
    }
}
