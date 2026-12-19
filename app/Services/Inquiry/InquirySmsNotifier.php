<?php

namespace App\Services\Inquiry;

use App\Models\InquirySms;
use App\Models\Listing;
use App\Models\User;
use App\Services\Sms\SemaphoreClient;
use App\Support\LeftCompany;
use App\Support\PhMobile;
use App\Support\SmsText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A text to the agent's phone when an inquiry reaches them, beside the email and the push and not in place of either.
 *
 * A listing inquiry: from the three places its email is sent (a moderator's or the Approver's accept, an inquiry
 * accepted as it is sent, a secretary handing an inquiry to another agent). A direct inquiry (the "Message Me" form on
 * the agent's profile, or on their Website Builder page): when it is sent, since nobody reviews those; its text says
 * which of the two it came from.
 *
 * What the text says follows the agent's email: the listing (its name, its code), the inquiry's number, and how long
 * there is to reply. Nothing of the client (no name, number, email or message), and no web address: the networks drop
 * a business text that carries a link unless the sender is approved for links, and say nothing when they do.
 *
 * A text costs a credit and cannot be recalled, so:
 *  - it is off until INQUIRY_SMS_SEND_MODE says otherwise (config/sms.php), and "whitelist" sends to the test numbers;
 *  - one agent gets at most one text for one inquiry in ten minutes, however many times the same accept runs;
 *  - two caps hold whatever arrives: on all texts in a day, and on one agent's;
 *  - every text handed to the gateway has a row (inquiry_sms), sent or failed.
 *
 * It never throws and never holds the request: a text that could not be sent is a line in the log and a row, and the
 * inquiry has reached the agent by email or push either way.
 */
class InquirySmsNotifier
{
    /** One text for one inquiry to one agent, for this long. */
    private const ONCE_FOR_SECONDS = 600;

    /** Where a direct inquiry came from (chats.source), as its text names it. */
    private const DIRECT_FROM = [
        'agent_profile' => 'your Agent Profile',
        'agent_page' => 'your Website Builder page',
    ];

    public function __construct(private readonly SemaphoreClient $semaphore) {}

    /**
     * Tells the agent, after the response has gone (so the person who accepted, or the client who sent, does not wait
     * on the gateway). Call it where the agent's email is sent.
     */
    public function notifySoon(?int $agentUserId, ?int $listingId, int $chatId, ?int $conversationId = null, bool $referred = false, ?string $note = null): void
    {
        if (! $agentUserId || $this->mode() === 'off') {
            return;
        }

        try {
            dispatch(function () use ($agentUserId, $listingId, $chatId, $conversationId, $referred, $note) {
                app(self::class)->notifyNow($agentUserId, $listingId, $chatId, $conversationId, $referred, $note);
            })->afterResponse();
        } catch (Throwable $e) {
            Log::warning('Inquiry SMS could not be scheduled', ['chat_id' => $chatId, 'agent_user_id' => $agentUserId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Sends the text now.
     *
     * @return 'sent'|'skipped'|'failed'
     */
    public function notifyNow(int $agentUserId, ?int $listingId, int $chatId, ?int $conversationId = null, bool $referred = false, ?string $note = null): string
    {
        try {
            // Forwarded to a Designated Agent: not their listing, and it opens with whose buyer this is.
            $text = $referred ? $this->text($listingId ? Listing::find($listingId) : null, $chatId, $note, true) : null;

            return $this->send($agentUserId, $listingId, $chatId, $conversationId, $text);
        } catch (Throwable $e) {
            Log::warning('Inquiry SMS failed', ['chat_id' => $chatId, 'agent_user_id' => $agentUserId, 'error' => $e->getMessage()]);

            return 'failed';
        }
    }

    /**
     * The same for a direct inquiry (one sent to the agent, not about a listing), after the response has gone.
     * $source is where it was sent from: 'agent_profile', 'agent_page' (their Website Builder page), or null when
     * that is not known. Call it where the agent's email for it is sent.
     */
    public function notifyDirectSoon(?int $agentUserId, int $chatId, ?string $source = null, ?int $conversationId = null): void
    {
        if (! $agentUserId || $this->mode() === 'off') {
            return;
        }

        try {
            dispatch(function () use ($agentUserId, $chatId, $source, $conversationId) {
                app(self::class)->notifyDirectNow($agentUserId, $chatId, $source, $conversationId);
            })->afterResponse();
        } catch (Throwable $e) {
            Log::warning('Inquiry SMS could not be scheduled', ['chat_id' => $chatId, 'agent_user_id' => $agentUserId, 'error' => $e->getMessage()]);
        }
    }

    /** @return 'sent'|'skipped'|'failed' */
    public function notifyDirectNow(int $agentUserId, int $chatId, ?string $source = null, ?int $conversationId = null): string
    {
        try {
            return $this->send($agentUserId, null, $chatId, $conversationId, $this->directText($source, $chatId));
        } catch (Throwable $e) {
            Log::warning('Inquiry SMS failed', ['chat_id' => $chatId, 'agent_user_id' => $agentUserId, 'error' => $e->getMessage()]);

            return 'failed';
        }
    }

    /**
     * What the agent reads for a direct inquiry, in the lines of the listing one:
     *
     *     New direct inquiry from your Agent Profile in Filipinohomes
     *
     *     Inquiry number: 1352
     *
     *     Please reply within 24 hours on your dashboard.
     *
     * "your Website Builder page" for one sent from a page made in the Website Builder; "New direct inquiry for you
     * in Filipinohomes" when where it came from is not known. One credit either way.
     */
    public function directText(?string $source, ?int $chatId = null): string
    {
        $hours = max(1, (int) config('inquiries.stale.reply_hours', 24));
        $from = self::DIRECT_FROM[(string) $source] ?? null;

        return implode("\n\n", array_filter([
            $from !== null ? "New direct inquiry from {$from} in Filipinohomes" : 'New direct inquiry for you in Filipinohomes',
            $chatId ? "Inquiry number: {$chatId}" : null,
            "Please reply within {$hours} hours on your dashboard.",
        ]));
    }

    /**
     * What the agent reads, laid out in lines:
     *
     *     New inquiry on your Listing in Filipinohomes
     *     (House in Talamban)
     *
     *     Property code: CEB-16312
     *     Inquiry number: 1357
     *
     *     Please reply within 24 hours on your dashboard.
     *
     * The listing's name is given whole, never cut, so the text is as long as the name makes it: one credit only for
     * a name of about twenty characters, two for most listings, three for the longest names (SmsText::credits says
     * which, and that is what is recorded). The two labels are the ones the Filipinohomes Assistant's reply to the
     * client uses ("Property code", "Inquiry number": InquiryAiReplyService::closing), so a client who quotes theirs
     * and the agent reading this are looking at the same words. The inquiry's number is the chat's, the one the
     * Inquiries page shows beside the conversation. Everything is brought into the GSM alphabet first, and a line with
     * nothing to say (no name, no code, no number) is left out.
     */
    public function text(?Listing $listing, ?int $chatId = null, ?string $note = null, bool $referred = false): string
    {
        $hours = max(1, (int) config('inquiries.stale.reply_hours', 24));
        // On one line, whatever line breaks the name was saved with.
        $name = SmsText::toGsm((string) preg_replace('/\s+/u', ' ', (string) ($listing?->name ?? '')));
        $code = SmsText::toGsm((string) ($listing?->code ?? ''));

        $heading = [$referred ? 'A buyer referred to you in Filipinohomes' : 'New inquiry on your Listing in Filipinohomes'];
        // Never a name that reads as a web address: the networks drop a text that carries a link.
        if ($name !== '' && ! self::looksLikeALink($name)) {
            $heading[] = "({$name})";
        }
        $facts = array_filter([
            $code !== '' ? "Property code: {$code}" : null,
            $chatId ? "Inquiry number: {$chatId}" : null,
        ]);

        $note = $note !== null ? SmsText::toGsm((string) preg_replace('/\s+/u', ' ', trim($note))) : '';

        return implode("\n\n", array_filter([
            $note !== '' ? $note : null,
            implode("\n", $heading),
            implode("\n", $facts),
            "Please reply within {$hours} hours on your dashboard.",
        ]));
    }

    /** @return 'sent'|'skipped'|'failed' */
    private function send(int $agentUserId, ?int $listingId, int $chatId, ?int $conversationId, ?string $text = null): string
    {
        $mode = $this->mode();
        if ($mode === 'off') {
            return 'skipped';
        }
        if (! in_array($mode, ['whitelist', 'live'], true)) {
            return $this->leftOut("INQUIRY_SMS_SEND_MODE is '{$mode}', which is not off, whitelist or live", $chatId, $agentUserId);
        }
        if (! $this->semaphore->configured()) {
            return $this->leftOut('SEMAPHORE_API_KEY is not set', $chatId, $agentUserId);
        }

        $agent = User::with('agent')->find($agentUserId);
        if (! $agent) {
            return 'skipped';
        }
        // Someone who left, or whose account is switched off, is told nothing (as with their email).
        if (LeftCompany::hasLeft($agent, $agent->agent) || $agent->agent?->isBlocked()) {
            return $this->leftOut('the agent is not active', $chatId, $agentUserId);
        }

        $msisdn = PhMobile::msisdn($agent->agent?->mobile_no) ?? PhMobile::msisdn($agent->mobile_no);
        if ($msisdn === null) {
            return $this->leftOut('the agent has no Philippine mobile number on file', $chatId, $agentUserId);
        }

        $to = [$msisdn];
        if ($mode === 'whitelist') {
            $to = array_values(array_unique(array_filter(array_map(
                fn ($n) => PhMobile::msisdn((string) $n),
                (array) config('sms.inquiry.test_numbers', []),
            ))));
            if ($to === []) {
                return $this->leftOut('whitelist mode has no INQUIRY_SMS_TEST_NUMBERS to send to', $chatId, $agentUserId);
            }
        }

        // The text given (a direct inquiry's), or the listing's.
        $body = $text ?? $this->text($listingId ? Listing::find($listingId) : null, $chatId);
        if ($mode === 'whitelist') {
            $body = '[TEST -> '.SmsText::limit(SmsText::toGsm((string) $agent->name) ?: PhMobile::display($msisdn), 30).'] '.$body;
        }

        // The text is claimed in the table before it is sent, one agent at a time. The website runs on several servers
        // that do not share a cache (see ChatRateLimitService), so it is the rows that the one-text rule and the caps
        // count: they hold on any number of servers. A text that failed counts for neither, since nothing went.
        $claim = DB::transaction(function () use ($agentUserId, $listingId, $chatId, $conversationId, $msisdn, $to, $body, $mode) {
            User::query()->whereKey($agentUserId)->lockForUpdate()->value('id');
            $taken = fn () => InquirySms::query()->where('status', '!=', InquirySms::STATUS_FAILED);

            // The same accept run twice (a double click, a retry, two passes at once) is still one text.
            if ($taken()->where('chat_id', $chatId)->where('agent_user_id', $agentUserId)->where('created_at', '>=', now()->subSeconds(self::ONCE_FOR_SECONDS))->exists()) {
                return 'once';
            }

            // The caps, each over the last 24 hours. 0 (or less) is no cap.
            $day = now()->subDay();
            $agentCap = (int) config('sms.inquiry.agent_daily_cap', 30);
            if ($agentCap > 0 && $taken()->where('agent_user_id', $agentUserId)->where('created_at', '>=', $day)->count() >= $agentCap) {
                return 'the agent has had the most texts one agent is sent in a day';
            }
            $cap = (int) config('sms.inquiry.daily_cap', 500);
            if ($cap > 0 && $taken()->where('created_at', '>=', $day)->count() >= $cap) {
                return 'the most texts sent in a day has been reached';
            }

            return InquirySms::create([
                'chat_id' => $chatId,
                'conversation_id' => $conversationId,
                'agent_user_id' => $agentUserId,
                'listing_id' => $listingId,
                'msisdn' => $msisdn,
                'sent_to' => implode(',', $to),
                'body' => $body,
                'send_mode' => $mode,
                'status' => InquirySms::STATUS_SENDING,
                'credits' => SmsText::credits($body) * count($to),
            ]);
        });
        if ($claim === 'once') {
            return 'skipped';
        }
        if (is_string($claim)) {
            return $this->leftOut($claim, $chatId, $agentUserId);
        }

        try {
            $answer = $this->semaphore->send($to, $body);
        } catch (Throwable $e) {
            // Nothing was taken, so nothing was spent, and the next time this inquiry reaches the agent it may be tried again.
            $claim->update(['status' => InquirySms::STATUS_FAILED, 'credits' => 0, 'error' => mb_substr($e->getMessage(), 0, 255)]);
            Log::warning('Inquiry SMS failed', ['chat_id' => $chatId, 'agent_user_id' => $agentUserId, 'error' => $e->getMessage()]);

            return 'failed';
        }

        $first = $answer[$to[0]] ?? (array_values($answer)[0] ?? []);
        $claim->update([
            'status' => InquirySms::STATUS_SENT,
            'provider_message_id' => isset($first['message_id']) ? mb_substr((string) $first['message_id'], 0, 32) : null,
            'provider_status' => isset($first['status']) ? mb_substr((string) $first['status'], 0, 16) : null,
            'network' => isset($first['network']) ? mb_substr((string) $first['network'], 0, 16) : null,
        ]);

        return 'sent';
    }

    private function mode(): string
    {
        return (string) config('sms.inquiry.send_mode', 'off');
    }

    /** @return 'skipped' */
    private function leftOut(string $why, int $chatId, int $agentUserId): string
    {
        Log::info("Inquiry SMS left out: {$why}", ['chat_id' => $chatId, 'agent_user_id' => $agentUserId]);

        return 'skipped';
    }

    /** "condo.ph", "www.…", "https://…": a phone makes each a link, and the networks drop a text that has one. */
    private static function looksLikeALink(string $text): bool
    {
        return preg_match('/https?:|www\.|\b[a-z0-9-]+\.(?:com|net|org|ph|io|co|me|ly|info|biz|app|site|online|xyz|live)\b/i', $text) === 1;
    }
}
