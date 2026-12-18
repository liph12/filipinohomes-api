<?php

namespace App\Mail;

use App\Mail\Concerns\TagsFhMailerHeader;
use Illuminate\Mail\Mailable;

/**
 * The invitation a team leader sends their new secretary: one button that opens the accept page. The link carries a
 * one-time secret after a `#`, so it never reaches a server log; the mail audit redacts it too (AuditMailService).
 */
class TeamSecretaryInviteMailer extends Mailable
{
    use TagsFhMailerHeader;

    public function __construct(
        public string $email,
        public string $name,
        public string $teamName,
        public string $inviterName,
        public string $link,
        public int $validDays,
    ) {
        $this->tagFhMailerHeader();
    }

    public function build()
    {
        return $this->to($this->email)
            ->from(env('MAIL_FROM'), 'FH Support Team')
            ->subject("{$this->inviterName} invited you to join {$this->teamName} on Filipino Homes")
            ->markdown('mail.team-secretary-invite');
    }
}
