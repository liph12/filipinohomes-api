<?php

namespace App\Mail;

use App\Services\AuditMailService;
use App\Support\LeftCompany;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * The last stop before any email leaves the website: people who left
 * Filipino Homes (LeftCompany) are taken off To, Cc and Bcc. When nobody is
 * left the message is not sent at all. Either way System Logs gets a
 * `mailer_suppressed` row.
 *
 * One rule in one place, so a new mailer, a fan-out or a NATCON outbox send
 * cannot forget it. The call-site gates (ATS, audit emails) stay: they also
 * cover inactive and deactivated agents, which this does not.
 *
 * Fails open: if the lookup itself breaks, the email goes out as before
 * (a lost OTP or inquiry email would be worse than one stray email).
 */
final class LeftCompanyMailGate
{
    public function __construct(private readonly AuditMailService $audit) {}

    /** False cancels the send (Laravel's MessageSending contract); null lets it go. */
    public function handle(MessageSending $event): ?bool
    {
        $message = $event->message;
        if (! $message instanceof Email) {
            return null;
        }

        $mailable = $message->getHeaders()->has('X-FH-Mailer')
            ? (string) $message->getHeaders()->get('X-FH-Mailer')->getBodyAsString()
            : 'unknown';
        if (in_array($mailable, LeftCompany::ALLOWED_MAILERS, true)) {
            return null;
        }

        try {
            $all = array_map(
                fn (Address $a) => $a->getAddress(),
                array_merge($message->getTo(), $message->getCc(), $message->getBcc()),
            );
            $left = array_flip(LeftCompany::addressesAmong($all));
        } catch (Throwable $e) {
            Log::warning('Left-company mail gate lookup failed; sending unchanged', ['error' => $e->getMessage()]);

            return null;
        }
        if ($left === []) {
            return null;
        }

        $kept = 0;
        $removed = [];
        foreach (['To', 'Cc', 'Bcc'] as $field) {
            $getter = 'get'.$field;
            $keep = [];
            foreach ($message->{$getter}() as $address) {
                $email = strtolower($address->getAddress());
                if (isset($left[$email])) {
                    $removed[$email] = true;
                } else {
                    $keep[] = $address;
                }
            }
            if ($keep === []) {
                $message->getHeaders()->remove($field);
            } else {
                $message->{strtolower($field)}(...$keep);
            }
            $kept += count($keep);
        }

        $cancelled = $kept === 0;
        $this->audit->recordSuppressed($mailable, array_keys($removed), (string) $message->getSubject(), $cancelled);

        return $cancelled ? false : null;
    }
}
