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
 * Sent to the agent an inquiry was taken from, so a lead on their listing never just disappears from their inbox: it says
 * which listing and why. It names nobody else and carries no client detail.
 */
class InquiryReassignedMailer extends Mailable
{
    use Queueable, SerializesModels, TagsFhMailerHeader;

    /**
     * @param  list<string>  $reasons  no_reply, inactive_agent, agent_unavailable
     * @param  list<string>  $listings  the listings of a batch (the first is $listingName)
     * @param  int  $count  how many inquiries were taken: 1 for a single hand-over
     */
    public function __construct(
        public string $agentName,
        public ?string $listingName,
        public array $reasons,
        public array $listings = [],
        public int $count = 1,
    ) {
        $this->tagFhMailerHeader();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(env('MAIL_FROM_ADDRESS', 'info@filipinohomes.com'), env('MAIL_FROM_NAME', 'Filipinohomes')),
            subject: $this->count > 1 ? "{$this->count} inquiries on your listings were passed to another agent" : 'An inquiry on your listing was passed to another agent',
        );
    }

    public function content(): Content
    {
        $days = (int) config('inquiries.stale.inactive_days', 14);
        $hours = (int) config('inquiries.stale.reply_hours', 24);

        $why = in_array('inactive_agent', $this->reasons, true)
            ? "you had not signed in for {$days} days"
            : (in_array('agent_unavailable', $this->reasons, true)
                ? 'your account is not active'
                : "it was not answered within {$hours} hours");

        return new Content(view: 'emails.inquiry-reassigned', with: ['why' => $why]);
    }
}
