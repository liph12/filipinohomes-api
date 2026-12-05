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
 * An admin's morning email: what is waiting for them, what is not running as it should, and yesterday's inquiries by
 * office region (MorningBrief builds $brief). One email to one admin: the Contact Inbox count in it is theirs alone.
 * It names no client and carries no phone number or email address.
 */
class AdminMorningBriefMailer extends Mailable
{
    use Queueable, SerializesModels, TagsFhMailerHeader;

    /**
     * @param  array<string, mixed>  $brief  MorningBrief::forAdmin()
     * @param  string  $subjectPrefix  "[TEST for a@x] " while the server is in whitelist mode, "[SAMPLE] " for a test send, else nothing
     */
    public function __construct(
        public array $brief,
        public string $recipientName,
        public string $subjectPrefix = '',
    ) {
        $this->tagFhMailerHeader();
    }

    public function envelope(): Envelope
    {
        $problems = count($this->brief['problems']) + (count($this->brief['could_not_read']) > 0 ? 1 : 0);
        $line = match (true) {
            $problems > 0 => $problems.' thing'.($problems === 1 ? '' : 's').' to look at',
            $this->brief['waiting'] !== [] => count($this->brief['waiting']).' thing'.(count($this->brief['waiting']) === 1 ? '' : 's').' waiting',
            default => 'all clear',
        };

        return new Envelope(
            from: new Address(env('MAIL_FROM_ADDRESS', 'info@filipinohomes.com'), env('MAIL_FROM_NAME', 'Filipinohomes')),
            subject: $this->subjectPrefix.'Filipino Homes morning brief — '.$line,
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-morning-brief');
    }
}
