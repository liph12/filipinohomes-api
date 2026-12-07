<?php

namespace Tests\Unit;

use App\Support\SharedInbox;
use Tests\TestCase;

/**
 * Fan-out emails go To: info@ with the real recipients in BCC. If a BCC
 * address IS the shared mailbox (info@, or the SMTP account currently in use),
 * the mailbox gets a duplicate copy — one Contact Us submission showed up in
 * info@ 2–6 times. bccWithout() must drop those addresses.
 */
class SharedInboxTest extends TestCase
{
    public function test_drops_info_and_keeps_real_admins(): void
    {
        config(['mail.default' => 'smtp', 'mail.from.address' => 'info@filipinohomes.com', 'mail.mailers.smtp.username' => 'info@filipinohomes.com']);

        $this->assertSame(
            ['admin1@gmail.com', 'agent@yahoo.com'],
            SharedInbox::bccWithout(['admin1@gmail.com', 'INFO@filipinohomes.com', ' info@filipinohomes.com ', 'agent@yahoo.com'], 'info@filipinohomes.com'),
        );
    }

    public function test_drops_the_current_smtp_account_when_it_is_switched(): void
    {
        // SMTP switched to the IT Gmail: an admin using that address is the sending mailbox too.
        config(['mail.default' => 'smtp', 'mail.from.address' => 'info@fhiglobal.ae', 'mail.mailers.smtp.username' => 'it.dept.leuteriorealty@gmail.com']);

        $this->assertSame(
            ['boss@filipinohomes.ph'],
            SharedInbox::bccWithout(['it.dept.leuteriorealty@gmail.com', 'boss@filipinohomes.ph', 'info@filipinohomes.com', 'info@fhiglobal.ae'], 'info@fhiglobal.ae'),
        );
    }

    public function test_with_both_accounts_in_use_drops_both_smtp_logins(): void
    {
        // MAIL_MAILER=failover: either account may deliver, so both logins are the sending mailbox.
        config([
            'mail.default' => 'failover',
            'mail.from.address' => 'info@filipinohomes.com',
            'mail.mailers.failover' => ['transport' => 'fh_failover', 'mailers' => ['gmail', 'hostinger']],
            'mail.mailers.gmail' => ['transport' => 'smtp', 'host' => 'smtp.googlemail.com', 'username' => 'it.dept.leuteriorealty@gmail.com'],
            'mail.mailers.hostinger' => ['transport' => 'smtp', 'host' => 'smtp.hostinger.com', 'username' => 'info@filipinohomes.com'],
        ]);

        $this->assertSame(
            ['boss@filipinohomes.ph'],
            SharedInbox::bccWithout(['it.dept.leuteriorealty@gmail.com', 'boss@filipinohomes.ph', 'info@filipinohomes.com'], 'info@filipinohomes.com'),
        );
    }

    public function test_skips_addresses_that_forward_into_info(): void
    {
        // itadmin@ is a Hostinger forwarder into info@: BCCing it drops a 2nd copy in info@.
        config([
            'mail.default' => 'smtp',
            'mail.from.address' => 'info@filipinohomes.com',
            'mail.mailers.smtp.username' => 'info@filipinohomes.com',
            'mail.shared_inbox_aliases' => ['itadmin@filipinohomes.com'],
        ]);

        $this->assertSame(
            ['boss@gmail.com'],
            SharedInbox::bccWithout(['ITadmin@filipinohomes.com', 'boss@gmail.com'], 'info@filipinohomes.com'),
        );
        $this->assertTrue(SharedInbox::is('itadmin@filipinohomes.com'));
        $this->assertFalse(SharedInbox::is('boss@gmail.com'));
    }

    public function test_a_mailbox_of_its_own_is_addressed_next_to_the_shared_inbox(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.from.address' => 'info@filipinohomes.com',
            'mail.mailers.smtp.username' => 'info@filipinohomes.com',
            'mail.shared_inbox_copies' => ['Inquiry@filipinohomes.com', ' inquiry@filipinohomes.com ', 'info@filipinohomes.com', 'not-an-address', ''],
        ]);

        // In To next to info@, once, and never info@ a second time.
        $this->assertSame(['info@filipinohomes.com', 'inquiry@filipinohomes.com'], SharedInbox::to('info@filipinohomes.com'));
        $this->assertSame(['info@filipinohomes.com', 'inquiry@filipinohomes.com'], SharedInbox::to());
        // An admin whose email is that mailbox is not BCC'd as well: the To copy already reaches it.
        $this->assertSame(
            ['boss@gmail.com'],
            SharedInbox::bccWithout(['inquiry@filipinohomes.com', 'boss@gmail.com', 'info@filipinohomes.com'], 'info@filipinohomes.com'),
        );
        // It receives, it is not the shared mailbox: nothing else treats it as info@.
        $this->assertFalse(SharedInbox::is('inquiry@filipinohomes.com'));
    }

    public function test_with_no_copies_the_email_goes_to_the_shared_inbox_alone(): void
    {
        config(['mail.shared_inbox_copies' => []]);

        $this->assertSame(['info@filipinohomes.com'], SharedInbox::to('info@filipinohomes.com'));
        $this->assertSame(['inquiry@filipinohomes.com'], SharedInbox::bccWithout(['inquiry@filipinohomes.com'], 'info@filipinohomes.com'));
    }

    public function test_the_default_copy_is_the_inquiry_mailbox(): void
    {
        $this->assertSame(['inquiry@filipinohomes.com'], config('mail.shared_inbox_copies'));
    }

    public function test_dedupes_case_insensitively_and_skips_blanks(): void
    {
        $this->assertSame(
            ['A@x.com'],
            SharedInbox::bccWithout(['A@x.com', 'a@X.com', '', null], 'info@filipinohomes.com'),
        );
    }
}
