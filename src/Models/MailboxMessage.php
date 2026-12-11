<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InnoGE\LaravelMsGraphMailbox\MailboxConfig;

/**
 * Extend this model and set it as models.message in the msgraph-mailbox config to customize it.
 *
 * @property int $id
 * @property int $mailbox_folder_id
 * @property string $message_id
 * @property string|null $change_key
 * @property CarbonImmutable $seen_at
 */
class MailboxMessage extends Model
{
    protected $table = 'mailbox_messages';

    public $timestamps = false;

    protected $fillable = ['mailbox_folder_id', 'message_id', 'change_key', 'seen_at'];

    /**
     * @return BelongsTo<MailboxFolder, $this>
     */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(MailboxConfig::folderModel(), 'mailbox_folder_id');
    }

    protected function casts(): array
    {
        return ['seen_at' => 'immutable_datetime'];
    }
}
