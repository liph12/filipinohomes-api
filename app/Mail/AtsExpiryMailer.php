<?php

namespace App\Mail;

use App\Mail\Concerns\TagsFhMailerHeader;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent to an agent about the Authority to Sell (ATS) of their listings: the ones about to expire (a reminder some days
 * ahead: see listings.ats_reminder_days) and the ones that expired, so they can renew and re-upload in time.
 *
 * ONE email carries every listing of the agent that is due that day, most urgent first. It used to be one email per
 * listing, which an agent with many listings read as spam and which ate the sending account's daily limit.
 *
 * Each item: mode 'soon' | 'expired', title, code, expires (formatted date or null), days_left (negative once past),
 * url (where to update it), photo (shown only when the email is about a single listing) and remarks.
 */
class AtsExpiryMailer extends Mailable
{
    use Queueable, SerializesModels, TagsFhMailerHeader;

    /** 'soon' when every listing is still ahead of its date, 'expired' when every one is past it, else 'mixed'. */
    public string $mode;

    public int $count;

    /**
     * @param  list<array{mode: string, title: string, code: string, expires: ?string, days_left: int, url: string, photo?: ?string, remarks?: ?string}>  $items
     * @param  string|null  $listingsUrl  where the agent sees all their listings (the button, when there are several)
     */
    public function __construct(
        public string $agentName,
        public array $items,
        public ?string $listingsUrl = null,
    ) {
        $this->items = array_values($items);
        $this->count = count($this->items);

        $modes = array_values(array_unique(array_column($this->items, 'mode')));
        $this->mode = count($modes) === 1 ? (string) $modes[0] : 'mixed';

        $this->tagFhMailerHeader();
    }

    public function envelope(): Envelope
    {
        if ($this->count === 1) {
            $code = (string) ($this->items[0]['code'] ?? '');
            $subject = $this->mode === 'expired' ? 'Your ATS Has Expired — '.$code : 'Your ATS Expires Soon — '.$code;
        } else {
            $subject = match ($this->mode) {
                'expired' => "Your ATS on {$this->count} listings has expired",
                'soon' => "Your ATS on {$this->count} listings expires soon",
                default => "Your ATS on {$this->count} listings needs attention",
            };
        }

        return new Envelope(
            from: new Address(env('MAIL_FROM_ADDRESS', 'info@filipinohomes.com'), env('MAIL_FROM_NAME', 'Filipinohomes')),
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ats-expiry',
        );
    }

    /** "Expires in 7 days", "Expires tomorrow", "Expired today", "Expired 2 days ago". */
    public static function daysText(string $mode, int $daysLeft): string
    {
        if ($mode === 'expired' || $daysLeft <= 0) {
            $ago = abs(min(0, $daysLeft));

            return $ago === 0 ? 'Expired today' : ($ago === 1 ? 'Expired yesterday' : "Expired {$ago} days ago");
        }

        return $daysLeft === 1 ? 'Expires tomorrow' : "Expires in {$daysLeft} days";
    }
}
