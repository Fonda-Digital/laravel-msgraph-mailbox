<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Cache;

/**
 * The app may no longer read an observed mailbox. Fired at most once a day per
 * mailbox, while the hourly subscribe run or a job keeps running into it.
 */
final readonly class MailboxAccessLost
{
    use Dispatchable;

    private const int ONCE_PER_SECONDS = 86400;

    public function __construct(
        public string $mailbox,
        public string $reason,
    ) {}

    /** @internal */
    public static function dispatchOnce(string $mailbox, string $reason): void
    {
        if (Cache::add('msgraph-mailbox:access-lost:'.hash('xxh128', $mailbox), true, self::ONCE_PER_SECONDS)) {
            self::dispatch($mailbox, $reason);
        }
    }
}
