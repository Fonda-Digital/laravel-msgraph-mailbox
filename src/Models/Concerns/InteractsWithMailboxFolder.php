<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Models\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxFolder as MailboxFolderContract;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxMessage;
use InnoGE\LaravelMsGraphMailbox\Enums\ChangeType;
use InnoGE\LaravelMsGraphMailbox\MailboxModels;

/**
 * Implements the MailboxFolder contract on an Eloquent model stored in the mailbox_folders table.
 *
 * @phpstan-require-extends Model
 *
 * @phpstan-require-implements MailboxFolderContract
 */
trait InteractsWithMailboxFolder
{
    public function initializeInteractsWithMailboxFolder(): void
    {
        $this->makeHidden(['client_state_hash', 'delta_link']);
        $this->mergeCasts([
            'change_types' => AsEnumCollection::of(ChangeType::class),
            'subscription_expires_at' => 'immutable_datetime',
            'walk_started_at' => 'immutable_datetime',
            'baselined_at' => 'immutable_datetime',
            'last_notification_at' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
        ]);
    }

    public function getTable(): string
    {
        return 'mailbox_folders';
    }

    /**
     * @return HasMany<Model&MailboxMessage, Model>
     */
    public function messages(): HasMany
    {
        return MailboxModels::messagesOf($this);
    }

    public function reports(ChangeType $type): bool
    {
        return $this->baselined_at !== null && $this->change_types->contains($type);
    }

    public function isWalking(): bool
    {
        return $this->walk_started_at !== null;
    }

    public function restartWalk(): void
    {
        $this->delta_link = null;
        $this->walk_started_at = CarbonImmutable::now();
        $this->save();
    }

    public function advanceTo(string $nextLink): void
    {
        $this->delta_link = $nextLink;
        $this->save();
    }

    public function completeSync(string $deltaLink): void
    {
        $this->delta_link = $deltaLink;
        $this->walk_started_at = null;
        $this->baselined_at ??= CarbonImmutable::now();
        $this->last_synced_at = CarbonImmutable::now();
        $this->save();
    }

    public function rotateClientState(): string
    {
        $clientState = Str::random(64);
        $this->client_state_hash = hash('sha256', $clientState);

        return $clientState;
    }

    public function verifiesClientState(string $clientState): bool
    {
        return $this->client_state_hash !== null && hash_equals($this->client_state_hash, hash('sha256', $clientState));
    }
}
