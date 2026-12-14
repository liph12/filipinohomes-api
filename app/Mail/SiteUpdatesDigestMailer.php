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
 * The month's "What's new" for one agent: only what they have not opened yet, as text and a link. No pictures, no
 * numbers: the email says what is new and where to read it, and the page does the rest. (A mail audit row keeps the whole
 * body of every email, so a short one also keeps System Logs small.)
 *
 * One email to one person, sent inline: no queue worker runs in production.
 */
class SiteUpdatesDigestMailer extends Mailable
{
    use Queueable, SerializesModels, TagsFhMailerHeader;

    /**
     * @param  list<array{title: string, summary: string, where_to_find: ?string, kind: string}>  $entries
     * @param  string  $subjectPrefix  "[TEST: 412 people would get this] " for a sample, else nothing
     */
    public function __construct(
        public string $firstName,
        public array $entries,
        public string $monthLabel,
        public string $url,
        public string $subjectPrefix = '',
    ) {
        $this->tagFhMailerHeader();
    }

    public function envelope(): Envelope
    {
        $n = count($this->entries);

        return new Envelope(
            from: new Address(env('MAIL_FROM_ADDRESS', 'info@filipinohomes.com'), env('MAIL_FROM_NAME', 'Filipinohomes')),
            subject: $this->subjectPrefix."What's new on Filipino Homes: {$n} ".($n === 1 ? 'update' : 'updates').' from '.$this->monthLabel,
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.site-updates-digest');
    }
}
