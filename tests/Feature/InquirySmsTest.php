<?php

namespace Tests\Feature;

use App\Models\InquirySms;
use App\Models\Listing;
use App\Services\Inquiry\InquirySmsNotifier;
use App\Support\PhMobile;
use App\Support\SmsText;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The text an agent gets when an inquiry reaches them. It costs a credit and cannot be recalled, so what is pinned
 * here is mostly when it does NOT go: while the switch is off, to a number that is not a Philippine mobile, to an
 * agent who left, twice for one inquiry, past a cap, and never to the agent's own phone on a rehearsal.
 */
class InquirySmsTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private int $agentUserId;

    private int $agentId;

    private int $listingId;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->createExecutiveReportTables();
        Schema::table('agents', fn (Blueprint $table) => $table->string('mobile_no')->nullable());
        Schema::table('users', fn (Blueprint $table) => $table->string('mobile_no')->nullable());
        // The shipped table, from its own migration.
        (require database_path('migrations/2026_12_14_000001_create_inquiry_sms_table.php'))->up();

        [$this->agentId, $this->agentUserId] = $this->makeAgent(['mobile_no' => '0917 123 4567'], ['name' => 'Ana Reyes']);
        $this->listingId = $this->makeListing($this->agentId, ['name' => 'For Sale: 2BR Condo in Lahug, Cebu City — ₱5.2M']);

        config([
            'sms.semaphore.key' => 'test-key',
            'sms.semaphore.sender_name' => 'FHsms',
            'sms.inquiry.send_mode' => 'live',
            'sms.inquiry.test_numbers' => [],
            'sms.inquiry.agent_daily_cap' => 20,
            'sms.inquiry.daily_cap' => 500,
        ]);
        Http::fake(['api.semaphore.co/*' => fn (Request $request) => Http::response(array_map(
            fn (string $number) => ['message_id' => 123456, 'recipient' => $number, 'status' => 'Pending', 'network' => 'Globe'],
            explode(',', (string) $request['number']),
        ))]);
    }

    private function notify(int $chatId = 900): string
    {
        return app(InquirySmsNotifier::class)->notifyNow($this->agentUserId, $this->listingId, $chatId, 55);
    }

    public function test_the_agent_is_texted_about_the_listing_and_nothing_of_the_client(): void
    {
        $this->assertSame('sent', $this->notify());

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.semaphore.co/api/v4/messages'
                && $request['apikey'] === 'test-key'
                && $request['sendername'] === 'FHsms'
                && $request['number'] === '639171234567';
        });

        $row = InquirySms::sole();
        $code = (string) DB::table('listings')->where('id', $this->listingId)->value('code');
        $this->assertSame(implode("\n", [
            'New inquiry on your Listing in Filipinohomes',
            '(For Sale: 2BR Condo in Lahug, Cebu City - PHP 5.2M)',
            '',
            "Property code: {$code}",
            'Inquiry number: 900',
            '',
            'Please reply within 24 hours on your dashboard.',
        ]), $row->body);
        // The name is whole, so this one runs past 160 characters: two credits, and that is what is recorded.
        $this->assertSame(['sent', 'live', '639171234567', '639171234567', 2, 'Pending', 'Globe', 900, 55], [
            $row->status, $row->send_mode, $row->msisdn, $row->sent_to, $row->credits, $row->provider_status, $row->network, $row->chat_id, $row->conversation_id,
        ]);
    }

    public function test_the_listings_name_is_given_whole_and_the_text_costs_what_its_length_makes_it(): void
    {
        $notifier = app(InquirySmsNotifier::class);

        // A short name: one credit.
        $short = $notifier->text(new Listing(['name' => 'House in Talamban', 'code' => 'CEB-16312']), 1357);
        $this->assertSame("New inquiry on your Listing in Filipinohomes\n(House in Talamban)\n\nProperty code: CEB-16312\nInquiry number: 1357\n\nPlease reply within 24 hours on your dashboard.", $short);
        $this->assertSame(1, SmsText::credits($short));

        // A long one is not cut: every word of it is there, in the GSM alphabet, and the text costs more.
        $name = trim(str_repeat('Beautiful spacious corner unit with a sea view 🌊 ', 5));
        $long = $notifier->text(new Listing(['name' => $name, 'code' => 'CEB-16312']), 1357);
        $this->assertStringContainsString('('.trim(str_repeat('Beautiful spacious corner unit with a sea view ', 5)).')', $long);
        $this->assertStringNotContainsString('...', $long);
        $this->assertSame($long, SmsText::toGsm($long), 'nothing a text cannot carry');
        $this->assertSame(3, SmsText::credits($long));

        // A name saved with line breaks stays on its one line.
        $this->assertStringContainsString("(Lot for sale in Liloan)\n\nProperty code:", $notifier->text(new Listing(['name' => "Lot for sale\n in  Liloan", 'code' => 'CEB-2']), 5));

        // A name that reads as a web address is left out: the networks drop a text that carries a link.
        $this->assertSame(
            "New inquiry on your Listing in Filipinohomes\n\nProperty code: CEB-1\nInquiry number: 7\n\nPlease reply within 24 hours on your dashboard.",
            $notifier->text(new Listing(['name' => 'See mandanibay.com for the units', 'code' => 'CEB-1']), 7),
        );
        // Nothing known of the listing, or of the inquiry: the lines that would be empty are left out.
        $this->assertSame("New inquiry on your Listing in Filipinohomes\n\nInquiry number: 7\n\nPlease reply within 24 hours on your dashboard.", $notifier->text(null, 7));
        $this->assertSame("New inquiry on your Listing in Filipinohomes\n\nPlease reply within 24 hours on your dashboard.", $notifier->text(null));
    }

    public function test_a_direct_inquiry_says_whether_it_came_from_the_agents_profile_or_their_website_builder_page(): void
    {
        $notifier = app(InquirySmsNotifier::class);

        $this->assertSame("New direct inquiry from your Agent Profile in Filipinohomes\n\nInquiry number: 1352\n\nPlease reply within 24 hours on your dashboard.", $notifier->directText('agent_profile', 1352));
        $this->assertSame("New direct inquiry from your Website Builder page in Filipinohomes\n\nInquiry number: 1352\n\nPlease reply within 24 hours on your dashboard.", $notifier->directText('agent_page', 1352));
        // Where it came from is not known (an older chat, a message sent from the dashboard).
        $this->assertSame("New direct inquiry for you in Filipinohomes\n\nInquiry number: 1352\n\nPlease reply within 24 hours on your dashboard.", $notifier->directText(null, 1352));
        $this->assertSame(1, SmsText::credits($notifier->directText('agent_page', 9876543)));

        // Sent and recorded like a listing inquiry's, with no listing against it; the same one-text rule, the same switch.
        $this->assertSame('sent', $notifier->notifyDirectNow($this->agentUserId, 1352, 'agent_page', 77));
        $this->assertSame('skipped', $notifier->notifyDirectNow($this->agentUserId, 1352, 'agent_page', 77));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['number'] === '639171234567' && str_starts_with((string) $request['message'], 'New direct inquiry from your Website Builder page in Filipinohomes'));
        $row = InquirySms::sole();
        $this->assertSame(['sent', null, 1352, 77, 1], [$row->status, $row->listing_id, $row->chat_id, $row->conversation_id, $row->credits]);

        config(['sms.inquiry.send_mode' => 'off']);
        $notifier->notifyDirectSoon($this->agentUserId, 1353, 'agent_profile');
        $this->app->terminate();
        Http::assertSentCount(1);
    }

    public function test_nothing_goes_while_the_switch_is_off(): void
    {
        config(['sms.inquiry.send_mode' => 'off']);

        $this->assertSame('skipped', $this->notify());
        app(InquirySmsNotifier::class)->notifySoon($this->agentUserId, $this->listingId, 901, 56);
        $this->app->terminate();

        Http::assertNothingSent();
        $this->assertSame(0, InquirySms::count());
    }

    public function test_a_rehearsal_goes_to_the_test_numbers_and_never_to_the_agent(): void
    {
        config(['sms.inquiry.send_mode' => 'whitelist', 'sms.inquiry.test_numbers' => ['09998887777', '+63 918 000 1111', 'not a number']]);

        $this->assertSame('sent', $this->notify());

        Http::assertSent(fn (Request $request) => $request['number'] === '639998887777,639180001111'
            && str_starts_with((string) $request['message'], "[TEST -> Ana Reyes] New inquiry on your Listing in Filipinohomes\n("));
        $row = InquirySms::sole();
        $this->assertSame(['whitelist', '639171234567', '639998887777,639180001111'], [$row->send_mode, $row->msisdn, $row->sent_to]);

        // With no test numbers there is nowhere to rehearse to: nothing goes, least of all to the agent.
        Cache::flush();
        config(['sms.inquiry.test_numbers' => []]);
        $this->assertSame('skipped', $this->notify(902));
        Http::assertSentCount(1);
    }

    public function test_one_inquiry_is_one_text_however_many_times_it_is_accepted(): void
    {
        $this->assertSame('sent', $this->notify(900));
        $this->assertSame('skipped', $this->notify(900));
        // Another inquiry is another text.
        $this->assertSame('sent', $this->notify(901));

        Http::assertSentCount(2);
        $this->assertSame(2, InquirySms::count());
    }

    public function test_the_caps_hold(): void
    {
        config(['sms.inquiry.agent_daily_cap' => 2]);
        $this->assertSame(['sent', 'sent', 'skipped'], [$this->notify(1), $this->notify(2), $this->notify(3)]);

        // The cap on all texts, with another agent who has had none.
        config(['sms.inquiry.agent_daily_cap' => 20, 'sms.inquiry.daily_cap' => 2]);
        [, $otherUserId] = $this->makeAgent(['mobile_no' => '09181112222']);
        $this->assertSame('skipped', app(InquirySmsNotifier::class)->notifyNow($otherUserId, $this->listingId, 4));

        // Yesterday's texts do not count against today.
        DB::table('inquiry_sms')->update(['created_at' => now()->subHours(25)]);
        $this->assertSame('sent', $this->notify(5));
        Http::assertSentCount(3);

        // 0 is no cap, for either. And a text that failed never counts: nothing went.
        config(['sms.inquiry.agent_daily_cap' => 0, 'sms.inquiry.daily_cap' => 0]);
        $this->assertSame(['sent', 'sent', 'sent'], [$this->notify(6), $this->notify(7), $this->notify(8)]);
        config(['sms.inquiry.daily_cap' => 5]);
        DB::table('inquiry_sms')->whereIn('chat_id', [6, 7])->update(['status' => 'failed']);
        $this->assertSame(['sent', 'sent', 'sent', 'skipped'], [$this->notify(9), $this->notify(10), $this->notify(11), $this->notify(12)]);
    }

    public function test_the_one_text_rule_is_kept_in_the_table_so_it_holds_on_every_server(): void
    {
        $this->assertSame('sent', $this->notify(900));
        // Another server has its own cache: what stops a second text is the row.
        Cache::flush();
        $this->assertSame('skipped', $this->notify(900));
        // A text still being handed over counts too.
        DB::table('inquiry_sms')->update(['status' => 'sending']);
        $this->assertSame('skipped', $this->notify(900));
        // Ten minutes on, the same inquiry reaching the agent again (handed back to them) is a new text.
        DB::table('inquiry_sms')->update(['status' => 'sent', 'created_at' => now()->subMinutes(11)]);
        $this->assertSame('sent', $this->notify(900));
        Http::assertSentCount(2);
    }

    public function test_an_agent_with_no_philippine_mobile_or_who_is_not_active_is_not_texted(): void
    {
        foreach (['', '(032) 255 1234', '+1 415 555 0100', 'none'] as $i => $number) {
            DB::table('agents')->where('id', $this->agentId)->update(['mobile_no' => $number]);
            $this->assertSame('skipped', $this->notify(10 + $i), "'{$number}' is not a number to text");
        }

        // The number on the account is used when the agent profile has none.
        DB::table('users')->where('id', $this->agentUserId)->update(['mobile_no' => '9171234567']);
        $this->assertSame('sent', $this->notify(20));

        foreach (['resigned', 'terminated', 'inactive'] as $i => $status) {
            DB::table('agents')->where('id', $this->agentId)->update(['mobile_no' => '09171234567', 'status' => $status]);
            $this->assertSame('skipped', $this->notify(30 + $i), "a {$status} agent is not texted");
        }
        Http::assertSentCount(1);
    }

    public function test_a_gateway_failure_is_recorded_and_never_thrown(): void
    {
        Http::swap(new Factory);
        Http::fake(['api.semaphore.co/*' => Http::response(['sendername' => ['The selected sendername is invalid.']], 400)]);

        $this->assertSame('failed', $this->notify());

        $row = InquirySms::sole();
        $this->assertSame(['failed', 0], [$row->status, $row->credits]);
        $this->assertStringContainsString('sendername: The selected sendername is invalid.', (string) $row->error);

        // With no key at all, nothing is attempted.
        Cache::flush();
        config(['sms.semaphore.key' => '']);
        $this->assertSame('skipped', $this->notify(903));
        $this->assertSame(1, InquirySms::count());
    }

    public function test_a_refusal_answered_with_http_200_is_a_failure_that_says_why_and_may_be_tried_again(): void
    {
        // What Semaphore really answers for a sender name that is not registered on the account: 200, and the reason.
        Http::swap(new Factory);
        Http::fake(['api.semaphore.co/*' => Http::sequence()
            ->push(['sendername' => ['The selected sendername is invalid.']], 200)
            ->push(['Your account has no credits left.'], 200)
            ->push([['message_id' => 9, 'recipient' => '639171234567', 'status' => 'Pending', 'network' => 'Globe']], 200)]);

        $this->assertSame('failed', $this->notify());
        $this->assertSame('Semaphore refused the text: sendername: The selected sendername is invalid.', InquirySms::sole()->error);

        // Nothing went, so the same inquiry is not held back by the one-text rule: it is tried again, and again.
        $this->assertSame('failed', $this->notify());
        $this->assertSame('Semaphore named no message in its answer: Your account has no credits left.', InquirySms::latest('id')->first()->error);
        $this->assertSame('sent', $this->notify());
        $this->assertSame(['failed', 'failed', 'sent'], InquirySms::orderBy('id')->pluck('status')->all());
    }

    public function test_the_test_command_sends_one_marked_text_and_says_what_the_gateway_answered(): void
    {
        config(['sms.inquiry.send_mode' => 'off']);
        $this->artisan('inquiry-sms:test')->expectsOutputToContain('INQUIRY_SMS_SEND_MODE is off')->assertFailed();

        config(['sms.inquiry.send_mode' => 'whitelist', 'sms.inquiry.test_numbers' => []]);
        $this->artisan('inquiry-sms:test')->expectsOutputToContain('INQUIRY_SMS_TEST_NUMBERS has no Philippine mobile number')->assertFailed();
        $this->artisan('inquiry-sms:test', ['number' => '12345'])->expectsOutputToContain("'12345' is not a Philippine mobile number.")->assertFailed();
        Http::assertNothingSent();

        config(['sms.inquiry.test_numbers' => ['0999 888 7777']]);
        $this->artisan('inquiry-sms:test')->expectsOutputToContain('0999 888 7777: taken by Semaphore (Pending, Globe).')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['number'] === '639998887777' && str_starts_with((string) $request['message'], "[TEST] New inquiry on your Listing in Filipinohomes\n("));
        // A test is not an inquiry: nothing is recorded against an agent.
        $this->assertSame(0, InquirySms::count());

        Http::swap(new Factory);
        Http::fake(['api.semaphore.co/*' => Http::response(['sendername' => ['The selected sendername is invalid.']], 200)]);
        $this->artisan('inquiry-sms:test', ['number' => '09171234567'])
            ->expectsOutputToContain('Not sent. Semaphore refused the text: sendername: The selected sendername is invalid.')->assertFailed();
    }

    public function test_it_is_sent_after_the_response_not_during_it(): void
    {
        app(InquirySmsNotifier::class)->notifySoon($this->agentUserId, $this->listingId, 900, 55);
        Http::assertNothingSent();

        $this->app->terminate();
        Http::assertSentCount(1);
        $this->assertSame('sent', InquirySms::sole()->status);
    }

    public function test_numbers_are_read_however_they_were_typed(): void
    {
        foreach (['09171234567', '+639171234567', '639171234567', '9171234567', '(+63) 917-123-4567', '0917 123 4567', '+63 (0)917 123 4567'] as $typed) {
            $this->assertSame('639171234567', PhMobile::msisdn($typed), $typed);
        }
        foreach ([null, '', '12345', '0321234567', '+14155550100', '091712345678', '08171234567'] as $typed) {
            $this->assertNull(PhMobile::msisdn($typed), (string) $typed);
        }
        $this->assertSame('0917 123 4567', PhMobile::display('639171234567'));
    }
}
