<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Models;

use Illuminate\Database\Eloquent\Model;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxFolder as MailboxFolderContract;
use InnoGE\LaravelMsGraphMailbox\Models\Concerns\InteractsWithMailboxFolder;

/** @internal */
final class MailboxFolder extends Model implements MailboxFolderContract
{
    use InteractsWithMailboxFolder;

    protected $fillable = ['mailbox', 'folder', 'change_types'];
}
