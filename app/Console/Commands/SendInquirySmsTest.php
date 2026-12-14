<?php

namespace App\Console\Commands;

use App\Models\Listing;
use App\Services\Inquiry\InquirySmsNotifier;
use App\Services\Sms\SemaphoreClient;
use App\Support\PhMobile;
use App\Support\SmsText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One test text, to check the set-up before an inquiry depends on it: the key, the sender name (one not registered on
 * the Semaphore account is refused, and this is where that shows), and that a text arrives on a phone.
 *
 *   php artisan inquiry-sms:test                (to INQUIRY_SMS_TEST_NUMBERS)
 *   php artisan inquiry-sms:test 09171234567    (to this number)
 *
 * It sends the text an agent would get, marked [TEST]. It costs a credit for each number, so it is run by a person,
 * never by the scheduler, and it sends nothing while INQUIRY_SMS_SEND_MODE is off.
 */
class SendInquirySmsTest extends Command
{
    protected $signature = 'inquiry-sms:test {number? : A Philippine mobile number; left out, the test numbers}';

    protected $description = 'Send one test "new inquiry" text, to check the SMS set-up (costs a credit a number)';

    public function handle(SemaphoreClient $semaphore, InquirySmsNotifier $notifier): int
    {
        $mode = (string) config('sms.inquiry.send_mode', 'off');
        if ($mode === 'off') {
            $this->error('INQUIRY_SMS_SEND_MODE is off, so nothing is sent. Set it to whitelist (or live) first.');

            return self::FAILURE;
        }
        if (! $semaphore->configured()) {
            $this->error('SEMAPHORE_API_KEY is not set.');

            return self::FAILURE;
        }

        $typed = $this->argument('number');
        $written = $typed !== null ? [(string) $typed] : (array) config('sms.inquiry.test_numbers', []);
        $to = array_values(array_unique(array_filter(array_map(fn ($n) => PhMobile::msisdn((string) $n), $written))));
        if ($to === []) {
            $this->error($typed !== null
                ? "'{$typed}' is not a Philippine mobile number."
                : 'INQUIRY_SMS_TEST_NUMBERS has no Philippine mobile number. Add one, or give a number: php artisan inquiry-sms:test 09171234567');

            return self::FAILURE;
        }

        // The newest listing inquiry, so the text reads as a real one would: its listing, its code, its number.
        $chat = DB::table('chats')->where('type', 'listing')->orderByDesc('id')->first(['id', 'type_id']);
        $listing = ($chat?->type_id ? Listing::find($chat->type_id) : null) ?? Listing::query()->latest('id')->first();
        $body = '[TEST] '.$notifier->text($listing, $chat?->id);
        $this->line('Sender name: '.(config('sms.semaphore.sender_name') ?: '(the account default)'));
        $this->line('To: '.implode(', ', array_map(PhMobile::display(...), $to)));
        $this->line('Text ('.SmsText::length($body).' characters, '.SmsText::credits($body).' credit each): '.$body);

        try {
            $answer = $semaphore->send($to, $body);
        } catch (Throwable $e) {
            $this->error('Not sent. '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($answer as $number => $row) {
            $this->info(PhMobile::display((string) $number).': taken by Semaphore ('.($row['status'] ?? '?').', '.($row['network'] ?? 'network not said').').');
        }
        $this->line('Taken is not delivered: check the phone. A text with a registered sender name usually arrives within a few minutes.');

        return self::SUCCESS;
    }
}
