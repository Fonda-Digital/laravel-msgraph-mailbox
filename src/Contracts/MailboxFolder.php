<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InnoGE\LaravelMsGraphMailbox\Enums\ChangeType;

/**
 * An Eloquent model storing an observed folder in the mailbox_folders table. Implement it with the
 * InteractsWithMailboxFolder trait and set the model as models.folder in the msgraph-mailbox config.
 *
 * @phpstan-require-extends Model
 *
 * @property int $id
 * @property string $mailbox
 * @property string $folder
 * @property string|null $folder_id
 * @property Collection<int, ChangeType> $change_types
 * @property string|null $subscription_id
 * @property string|null $client_state_hash
 * @property CarbonImmutable|null $subscription_expires_at
 * @property string|null $delta_link
 * @property CarbonImmutable|null $walk_started_at
 * @property CarbonImmutable|null $baselined_at
 * @property CarbonImmutable|null $last_notification_at
 * @property CarbonImmutable|null $last_synced_at
 */
interface MailboxFolder
{
    public function reports(ChangeType $type): bool;

    public function isWalking(): bool;

    public function restartWalk(): void;

    public function advanceTo(string $nextLink): void;

    public function completeSync(string $deltaLink): void;

    public function rotateClientState(): string;

    public function verifiesClientState(string $clientState): bool;
}
