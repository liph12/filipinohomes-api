<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CreatesAuthTables;
use Tests\TestCase;

/**
 * People who left FH (resigned, terminated, agent profile removed) get no
 * email: LeftCompanyMailGate takes them off every message, and System Users
 * shows the status. Uses the real `array` mailer (Mail::fake() skips the
 * MessageSending event the gate listens to).
 */
class LeftCompanyMailGateTest extends TestCase
{
    use CreatesAuthTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthTables();
        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'admin'],
            ['id' => 2, 'name' => 'agent'],
            ['id' => 3, 'name' => 'client'],
        ]);
        // UserResource looks up team leadership.
        Schema::create('team_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id');
            $table->foreignId('agent_id');
            $table->boolean('is_leader')->default(false);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        // System Users counts each agent profile's listings.
        Schema::create('listings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->timestamps();
            $table->softDeletes();
        });

        Mail::mailer('array')->getSymfonyTransport()->flush();
    }

    private function person(string $email, string $role = 'agent', ?string $status = 'active', bool $removed = false, ?string $lrEmail = null): User
    {
        $user = User::forceCreate([
            'name'     => $email,
            'email'    => $email,
            'password' => 'secret',
            'role_id'  => DB::table('roles')->where('name', $role)->value('id'),
        ]);
        if ($status !== null) {
            $agent = Agent::forceCreate([
                'user_id'    => $user->id,
                'first_name' => 'Test',
                'last_name'  => 'Person',
                'status'     => $status,
                'lr_email'   => $lrEmail,
            ]);
            if ($removed) {
                $agent->delete();
            }
        }

        return $user;
    }

    /** @param array{to?: list<string>, cc?: list<string>, bcc?: list<string>} $to */
    private function send(array $to, string $mailer = 'ListingFlaggedMailer'): void
    {
        $mail = new class($mailer) extends Mailable
        {
            public function __construct(private string $tag) {}

            public function build()
            {
                return $this->subject('Test email')->html('<p>Hi</p>')
                    ->withSymfonyMessage(fn (Email $e) => $e->getHeaders()->addTextHeader('X-FH-Mailer', $this->tag));
            }
        };

        $pending = Mail::mailer('array')->to($to['to'] ?? []);
        if (! empty($to['cc'])) {
            $pending->cc($to['cc']);
        }
        if (! empty($to['bcc'])) {
            $pending->bcc($to['bcc']);
        }
        $pending->send($mail);
    }

    /** @return list<list<string>> recipients of each delivered message */
    private function delivered(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn ($sent) => array_map(fn ($a) => $a->getAddress(), $sent->getEnvelope()->getRecipients()))
            ->values()->all();
    }

    private function suppressedRows()
    {
        return DB::table('audits')->where('event', 'mailer_suppressed')->get();
    }

    public function test_a_resigned_or_terminated_agent_gets_nothing(): void
    {
        $this->person('resigned@example.com', status: 'resigned');
        $this->person('terminated@example.com', status: 'terminated');

        $this->send(['to' => ['resigned@example.com']]);
        $this->send(['to' => ['terminated@example.com']]);

        $this->assertSame([], $this->delivered());
        $rows = $this->suppressedRows();
        $this->assertCount(2, $rows);
        $this->assertSame('ListingFlaggedMailer', $rows[0]->source);
        $this->assertStringStartsWith('Not sent', $rows[0]->description);
    }

    public function test_a_removed_agent_profile_gets_nothing(): void
    {
        // Precy's case: account still an agent, the agent row removed by an admin.
        $this->person('removed@example.com', status: 'active', removed: true);

        $this->send(['to' => ['removed@example.com']]);

        $this->assertSame([], $this->delivered());
    }

    public function test_the_others_on_the_message_still_get_it(): void
    {
        $this->person('stays@example.com');
        $this->person('left@example.com', status: 'resigned');
        $this->person('alsoleft@example.com', status: 'terminated');

        $this->send(['to' => ['stays@example.com'], 'cc' => ['left@example.com'], 'bcc' => ['alsoleft@example.com', 'outsider@example.com']]);

        $this->assertSame([['stays@example.com', 'outsider@example.com']], $this->delivered());
        $row = $this->suppressedRows()->first();
        $this->assertStringStartsWith('Left out of', $row->description);
    }

    public function test_a_bcc_only_fan_out_keeps_going_without_them(): void
    {
        $this->person('info@example.com', role: 'admin', status: null);
        $this->person('left@example.com', status: 'resigned');

        $this->send(['to' => ['left@example.com'], 'bcc' => ['info@example.com']]);

        $this->assertSame([['info@example.com']], $this->delivered());
    }

    public function test_casing_does_not_matter(): void
    {
        $this->person('left@example.com', status: 'resigned');

        $this->send(['to' => ['Left@Example.com']]);

        $this->assertSame([], $this->delivered());
    }

    public function test_the_lr_email_counts_too(): void
    {
        $this->person('login@example.com', status: 'terminated', lrEmail: 'lr@example.com');

        $this->send(['to' => ['lr@example.com']]);

        $this->assertSame([], $this->delivered());
    }

    public function test_an_address_someone_still_here_holds_is_kept(): void
    {
        // The left agent's LR email is an active person's sign-in email.
        $this->person('old@example.com', status: 'resigned', lrEmail: 'shared@example.com');
        $this->person('shared@example.com');

        $this->send(['to' => ['shared@example.com']]);

        $this->assertSame([['shared@example.com']], $this->delivered());
    }

    public function test_inactive_deactivated_admins_and_clients_are_not_touched(): void
    {
        $this->person('inactive@example.com', status: 'inactive');
        $this->person('deactivated@example.com', status: 'deactivated');
        $this->person('admin@example.com', role: 'admin', status: 'resigned');
        $this->person('client@example.com', role: 'client', status: 'active', removed: true);
        $this->person('newclient@example.com', role: 'client', status: null);

        foreach (['inactive', 'deactivated', 'admin', 'client', 'newclient'] as $who) {
            $this->send(['to' => ["{$who}@example.com"]]);
        }

        $this->assertCount(5, $this->delivered());
        $this->assertCount(0, $this->suppressedRows());
    }

    public function test_the_sign_in_code_still_reaches_them(): void
    {
        $this->person('left@example.com', status: 'resigned');

        $this->send(['to' => ['left@example.com']], 'LoginOtpMailer');

        $this->assertSame([['left@example.com']], $this->delivered());
    }

    public function test_system_users_shows_the_status_and_filters_by_it(): void
    {
        $admin = $this->person('boss@example.com', role: 'admin', status: null);
        $this->person('active@example.com');
        $this->person('resigned@example.com', status: 'resigned');
        $this->person('removed@example.com', removed: true);
        $this->person('client@example.com', role: 'client', status: null);
        Sanctum::actingAs($admin);

        $rows = collect($this->getJson('/api/user/settings?per_page=50')->assertOk()->json('data'))->keyBy('email');
        $this->assertSame('active', $rows['active@example.com']['agent_status']);
        $this->assertSame('resigned', $rows['resigned@example.com']['agent_status']);
        $this->assertSame('removed', $rows['removed@example.com']['agent_status']);
        $this->assertNull($rows['client@example.com']['agent_status']);
        $this->assertNull($rows['boss@example.com']['agent_status']);
        $this->assertTrue($rows['resigned@example.com']['left_company']);
        $this->assertTrue($rows['removed@example.com']['left_company']);
        $this->assertFalse($rows['active@example.com']['left_company']);

        $removed = $this->getJson('/api/user/settings?status=removed')->assertOk()->json('data');
        $this->assertSame(['removed@example.com'], array_column($removed, 'email'));
        $resigned = $this->getJson('/api/user/settings?status=resigned')->assertOk()->json('data');
        $this->assertSame(['resigned@example.com'], array_column($resigned, 'email'));
    }

    public function test_the_sql_rule_matches_the_php_rule(): void
    {
        $people = [
            $this->person('active@example.com'),
            $this->person('inactive@example.com', status: 'inactive'),
            $this->person('resigned@example.com', status: 'resigned'),
            $this->person('terminated@example.com', status: 'terminated'),
            $this->person('removed@example.com', removed: true),
            $this->person('admin@example.com', role: 'admin', status: 'resigned'),
            $this->person('client@example.com', role: 'client', removed: true),
        ];
        // Came back: an old removed row plus a current active profile.
        $back = $this->person('back@example.com', removed: true);
        Agent::forceCreate(['user_id' => $back->id, 'first_name' => 'Back', 'last_name' => 'Again', 'status' => 'active']);

        $leftUsers = \App\Support\LeftCompany::userIds()->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        $expected = collect($people)->filter(fn (User $u) => \App\Support\LeftCompany::hasLeft($u->fresh(), $u->agentRecord()->first()))
            ->map(fn (User $u) => (int) $u->id)->sort()->values()->all();
        $this->assertSame($expected, $leftUsers);
        $this->assertCount(3, $leftUsers); // resigned, terminated, removed

        $q = DB::table('users');
        \App\Support\LeftCompany::excludeUsers($q, 'users.id');
        $this->assertSame(count($people) + 1 - 3, $q->count());
        $this->assertTrue(\App\Support\LeftCompany::isLeftUserId($people[2]->id));
        $this->assertFalse(\App\Support\LeftCompany::isLeftUserId($back->id));
        $this->assertFalse(\App\Support\LeftCompany::isLeftAgentId(null));
    }

    public function test_system_users_is_admin_only(): void
    {
        Sanctum::actingAs($this->person('agent@example.com'));

        $this->getJson('/api/user/settings')->assertForbidden();
    }
}
