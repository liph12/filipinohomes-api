<?php

namespace App\Console\Commands;

use App\Services\Mailbox\MailboxService;
use Illuminate\Console\Command;

/**
 * Copies the shared mailbox's website emails (headers + read/star state) into
 * `mailbox_messages`, so /admin/mailbox reads the database instead of logging
 * in to the mail server on every click. Scheduled every minute
 * (routes/console.php); one mail-server login per run.
 */
class MailboxSync extends Command
{
    protected $signature = 'mailbox:sync
        {--account=* : Only these mailboxes (info, inquiry). Default: every one that has a password}
        {--folder=* : Only these folder keys (inbox, sent, spam, trash, drafts, archive)}
        {--link-all : One-time catch-up: link every older inquiry email to its inquiry now}';

    protected $description = 'Sync the admin Mailbox index (website emails in info@ and inquiry@) from the mail server.';

    public function handle(MailboxService $service): int
    {
        $keys = $this->option('account') ?: MailboxService::accountKeys();
        if ($unknown = array_diff($keys, MailboxService::accountKeys())) {
            $this->error('Unknown mailbox: '.implode(', ', $unknown).'. Known: '.implode(', ', MailboxService::accountKeys()).'.');

            return self::FAILURE;
        }

        $failed = false;
        foreach ($keys as $key) {
            $mailbox = $service->forAccount($key);

            if (! $mailbox->isConfigured()) {
                $this->info("{$key}: not configured ({$mailbox->passwordEnv()}) — skipping.");

                continue;
            }

            // One mailbox failing (a wrong password, the server refusing it) must not stop the others.
            try {
                $this->syncOne($mailbox);
            } catch (\Throwable $e) {
                $failed = true;
                $this->error("{$mailbox->address()}: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function syncOne(MailboxService $mailbox): void
    {
        $this->line("<comment>{$mailbox->address()}</comment>");

        if ($this->option('link-all')) {
            $linked = $mailbox->linkAllInquiryEmails(fn ($done, $left) => $this->line("linked {$done} so far, {$left} were left before this batch"));
            $this->info("Done: linked {$linked} older inquiry emails.");

            return;
        }

        $started = microtime(true);
        $folders = $this->option('folder') ?: null;
        $stats = $mailbox->sync($folders);

        foreach ($stats as $folder => $s) {
            $this->line(match (true) {
                ! is_array($s) => "{$folder}: {$s}",
                ! empty($s['skipped']) => sprintf('%-8s unchanged', $folder),
                default => sprintf('%-8s +%d new  -%d removed  ~%d read/star changes', $folder, $s['added'], $s['removed'], $s['updated']),
            });
        }
        $this->info(sprintf('Mailbox synced in %.1fs.', microtime(true) - $started));
    }
}
