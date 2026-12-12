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
 * Sent once to the agent who was given several inquiries in one hand-over (a secretary moving a batch): how many, which
 * listings, and where to answer them. One email, not one per inquiry. It carries no client detail.
 */
class InquiriesAssignedMailer extends Mailable
{
    use Queueable, SerializesModels, TagsFhMailerHeader;

    /** @param  list<string>  $listings  up to ten listing names */
    public function __construct(
        public string $agentName,
        public int $count,
        public array $listings,
    ) {
        $this->tagFhMailerHeader();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(env('MAIL_FROM_ADDRESS', 'info@filipinohomes.com'), env('MAIL_FROM_NAME', 'Filipinohomes')),
            subject: "{$this->count} inquiries were assigned to you",
        );
    }

    public function content(): Content
    {
        $url = rtrim((string) env('FRONTEND_URL', 'https://filipinohomes.com'), '/').'/agent/listing-inquiries?tab=inquiries&scope=mine';

        return new Content(view: 'emails.inquiries-assigned', with: ['url' => $url]);
    }
}
