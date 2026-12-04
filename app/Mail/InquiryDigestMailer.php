<?php

namespace App\Mail;

use App\Mail\Concerns\TagsFhMailerHeader;
use App\Services\Reports\InquiryDigestService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The daily listing-inquiry report for one secretary or one team leader: a day's inquiries on the listings of the
 * agents they look after. $report is InquiryDigestService::reportFor()'s array; $scope names whose they are
 * ("Agents under Cagayan" for a secretary, "Team Alpha" for a team leader).
 *
 * A team leader is given a button to Team Inquiries (the sidebar's own link: the Inquiries tab, scope=moderating,
 * which is their members' inquiries; their own are under My Inquiries). A secretary is not: the website's inbox does not show a
 * secretary other people's inquiries, so the button would open an empty page.
 */
class InquiryDigestMailer extends Mailable
{
    use Queueable, SerializesModels, TagsFhMailerHeader;

    public function __construct(
        public array $report,
        public string $dateLabel,
        public string $scope,
        public string $role,
        public string $recipientName = 'there',
        /** Appended to the subject (test sends only) so repeats don't thread in Gmail. */
        public ?string $subjectSuffix = null,
    ) {
        $this->tagFhMailerHeader();
    }

    public function envelope(): Envelope
    {
        $count = (int) ($this->report['totals']['all'] ?? 0);

        return new Envelope(
            from: new Address(env('MAIL_FROM_ADDRESS', 'info@filipinohomes.com'), env('MAIL_FROM_NAME', 'Filipinohomes')),
            subject: $count.' listing '.($count === 1 ? 'inquiry' : 'inquiries').' — '.$this->scope.', '.$this->dateLabel.($this->subjectSuffix ?? ''),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.inquiry-digest', with: [
            'inboxUrl' => $this->role === InquiryDigestService::TEAM_LEADER
                ? rtrim((string) config('services.frontend.url', 'https://filipinohomes.com'), '/').'/agent/listing-inquiries?tab=inquiries&scope=moderating'
                : null,
        ]);
    }
}
