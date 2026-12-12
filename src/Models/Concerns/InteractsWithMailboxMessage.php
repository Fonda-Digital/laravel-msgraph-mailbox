<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxMessage as MailboxMessageContract;

/**
 * Implements the MailboxMessage contract on an Eloquent model stored in the mailbox_messages table.
 *
 * @phpstan-require-extends Model
 *
 * @phpstan-require-implements MailboxMessageContract
 */
trait InteractsWithMailboxMessage
{
    public function initializeInteractsWithMailboxMessage(): void
    {
        $this->mergeCasts(['seen_at' => 'immutable_datetime']);
    }

    public function getTable(): string
    {
        return 'mailbox_messages';
    }

    public function usesTimestamps(): bool
    {
        return false;
    }
}
