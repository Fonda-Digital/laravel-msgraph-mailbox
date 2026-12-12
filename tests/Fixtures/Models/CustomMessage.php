<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxMessage;
use InnoGE\LaravelMsGraphMailbox\Models\Concerns\InteractsWithMailboxMessage;

final class CustomMessage extends Model implements MailboxMessage
{
    use InteractsWithMailboxMessage;

    protected $table = 'messages';

    public $timestamps = true;
}
