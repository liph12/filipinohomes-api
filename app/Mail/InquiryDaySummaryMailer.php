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
 * One office region's inquiries of one Manila day, for its secretaries (InquiryDaySummary builds $region). It names the
 * clients by the name on their account and carries no phone number or email address: none is ever read.
 *
 * Sent one email to one recipient (a secretary's summary is never visible to another secretary), inline: no queue worker
 * runs in production.
 */
class InquiryDaySummaryMailer extends Mailable
{
    use Queueable, SerializesModels, TagsFhMailerHeader;

    /**
     * @param  array<string, mixed>  $region  one entry of InquiryDaySummary::forDay()['regions']
     * @param  string  $subjectPrefix  "[TEST for Cebu: a@x] " while the server is in whitelist mode, else nothing
     */
    public function __construct(
        public array $region,
        public string $dateLabel,
        public string $shortDate,
        public string $subjectPrefix = '',
    ) {
        $this->tagFhMailerHeader();
    }

    public function envelope(): Envelope
    {
        $n = (int) $this->region['totals']['received'];

        return new Envelope(
            from: new Address(env('MAIL_FROM_ADDRESS', 'info@filipinohomes.com'), env('MAIL_FROM_NAME', 'Filipinohomes')),
            subject: $this->subjectPrefix.'Filipino Homes — '.$this->region['label'].': '.$n.' new '.($n === 1 ? 'inquiry' : 'inquiries').' on '.$this->shortDate,
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.inquiry-day-summary');
    }
}
