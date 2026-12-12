<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * An Eloquent model storing a message the delta sync has seen, in the mailbox_messages table. Implement
 * it with the InteractsWithMailboxMessage trait and set the model as models.message in the
 * msgraph-mailbox config.
 *
 * @phpstan-require-extends Model
 *
 * @property int $id
 * @property int $mailbox_folder_id
 * @property string $message_id
 * @property string|null $change_key
 * @property CarbonImmutable $seen_at
 */
interface MailboxMessage {}
