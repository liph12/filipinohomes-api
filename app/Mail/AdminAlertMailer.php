<?php

namespace App\Mail;

use App\Mail\Concerns\TagsFhMailerHeader;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** An urgent alert to the admins: one thing that is wrong, what it means, and where to look (MorningBrief::problems() writes it). */
class AdminAlertMailer extends Mailable
{
    use Queueable, SerializesModels, TagsFhMailerHeader;

    public function __construct(
        public string $title,
        public string $detail,
        public string $link,
        public string $subjectPrefix = '',
    ) {
        $this->tagFhMailerHeader();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(env('MAIL_FROM_ADDRESS', 'info@filipinohomes.com'), env('MAIL_FROM_NAME', 'Filipinohomes')),
            subject: $this->subjectPrefix.'Filipino Homes alert: '.$this->title,
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-alert');
    }
}
