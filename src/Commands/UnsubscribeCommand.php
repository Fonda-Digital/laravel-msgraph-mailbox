<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Commands;

use Illuminate\Console\Command;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxFolder;
use InnoGE\LaravelMsGraphMailbox\MailboxModels;
use InnoGE\LaravelMsGraphMailbox\Subscriptions;

/** @internal */
final class UnsubscribeCommand extends Command
{
    protected $signature = 'msgraph-mailbox:unsubscribe {mailbox? : Only unsubscribe this mailbox}';

    protected $description = 'Delete the Microsoft Graph subscriptions (the delta sync state is kept)';

    public function handle(): int
    {
        $mailbox = $this->argument('mailbox');

        $deleted = 0;

        MailboxModels::folders(is_string($mailbox) ? $mailbox : null)
            ->whereNotNull('subscription_id')
            ->eachById(function (MailboxFolder $folder) use (&$deleted): void {
                $this->laravel->make(Subscriptions::class)->unsubscribe($folder);
                $deleted++;
            });

        $this->components->info("Deleted {$deleted} subscription(s).");

        return self::SUCCESS;
    }
}
