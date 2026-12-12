<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxFolder;
use InnoGE\LaravelMsGraphMailbox\Models\Concerns\InteractsWithMailboxFolder;

final class CustomFolder extends Model implements MailboxFolder
{
    use InteractsWithMailboxFolder;

    protected $table = 'folders';

    protected $guarded = [];
}
