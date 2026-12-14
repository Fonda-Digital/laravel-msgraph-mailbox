<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox;

use Carbon\CarbonImmutable;
use Closure;
use Exception;
use Illuminate\Support\Str;
use InnoGE\LaravelMsGraphMail\Graph\InvalidResponseException;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxFolder;
use InnoGE\LaravelMsGraphMailbox\Enums\ChangeType;
use InnoGE\LaravelMsGraphMailbox\Events\MailboxAccessLost;
use InnoGE\LaravelMsGraphMailbox\Exceptions\MailboxAccessDeniedException;

/** @internal */
final readonly class Subscriptions
{
    private const int MAX_LIFETIME_MINUTES = 10070;

    public function __construct(
        private GraphClients $clients,
        private Folders $folders,
        private MailboxManager $mailboxes,
    ) {}

    /**
     * @return list<array{mailbox: string, folder: string, action: string, failed: bool}>
     */
    public function reconcile(): array
    {
        $actions = [];
        $observed = [];

        foreach ($this->mailboxes->observed() as $mailbox) {
            foreach ($mailbox->folders as $folder) {
                $key = ['mailbox' => $mailbox->address, 'folder' => Folders::key($folder)];
                $row = MailboxModels::folders()->where($key)->first() ?? MailboxModels::folders()->newModelInstance()->forceFill($key);
                $row->change_types = collect($mailbox->changeTypes);
                $changeTypesChanged = $row->exists && $row->isDirty('change_types');

                $actions[] = $this->attempt($row, function () use ($row, $changeTypesChanged): string {
                    $this->folders->idOf($row);
                    $action = $this->ensure($row, $changeTypesChanged);
                    $row->save();

                    return $action;
                });

                if ($row->exists) {
                    $observed[] = $row->id;
                }
            }
        }

        MailboxModels::folders()
            ->whereNotIn('id', $observed)
            ->eachById(function (MailboxFolder $row) use (&$actions): void {
                $actions[] = $this->attempt($row, function () use ($row): string {
                    try {
                        $this->unsubscribe($row);
                    } catch (Exception $exception) {
                        // A subscription the app may no longer reach is gone for it anyway; keeping the row would fail every run.
                        throw_if(MailboxAccessDeniedException::from($exception, $row->mailbox) === null, $exception);
                    }

                    $row->delete();

                    return 'removed';
                });
            });

        return $actions;
    }

    public function refresh(MailboxFolder $folder): void
    {
        if ($folder->subscription_id !== null) {
            $graph = $this->clients->for($folder->mailbox);
            $expiresAt = $this->expiry();
            $response = $graph->request()->patch($graph->path('subscriptions', $folder->subscription_id), [
                'expirationDateTime' => $expiresAt->toIso8601ZuluString(),
            ]);

            if (! $response->notFound()) {
                $response->throw();
                $folder->subscription_expires_at = $expiresAt;
                $folder->save();

                return;
            }
        }

        $this->create($folder);
    }

    public function unsubscribe(MailboxFolder $folder): void
    {
        if ($folder->subscription_id === null) {
            return;
        }

        $graph = $this->clients->for($folder->mailbox);
        $response = $graph->request()->delete($graph->path('subscriptions', $folder->subscription_id));
        if (! $response->notFound()) {
            $response->throw();
        }

        $folder->subscription_id = null;
        $folder->client_state_hash = null;
        $folder->subscription_expires_at = null;
        $folder->save();
    }

    /**
     * @param  Closure(): string  $work
     * @return array{mailbox: string, folder: string, action: string, failed: bool}
     */
    private function attempt(MailboxFolder $folder, Closure $work): array
    {
        try {
            $action = $work();
            $failed = false;
        } catch (Exception $exception) {
            $failed = true;

            if (($denied = MailboxAccessDeniedException::from($exception, $folder->mailbox)) !== null) {
                MailboxAccessLost::dispatchOnce($denied->mailbox, $denied->reason);
                $action = Str::of($denied->reason)->limit(120)->prepend('access lost: ')->value();
            } else {
                report($exception);
                $action = Str::of($exception->getMessage())->before("\n")->limit(120)->prepend('failed: ')->value();
            }
        }

        return ['mailbox' => $folder->mailbox, 'folder' => $folder->folder, 'action' => $action, 'failed' => $failed];
    }

    private function ensure(MailboxFolder $folder, bool $changeTypesChanged): string
    {
        if (! config()->boolean('msgraph-mailbox.webhooks.enabled')) {
            $this->unsubscribe($folder);

            return 'polling';
        }

        if ($folder->subscription_id !== null && $changeTypesChanged) {
            $this->unsubscribe($folder);
        }

        if ($folder->subscription_id === null) {
            $this->create($folder);

            return 'subscribed';
        }

        $renewAfter = CarbonImmutable::now()->addMinutes(intdiv($this->lifetimeMinutes(), 2));
        if ($folder->subscription_expires_at?->isAfter($renewAfter) === true) {
            return 'ok';
        }

        $this->refresh($folder);

        return 'renewed';
    }

    private function create(MailboxFolder $folder): void
    {
        $clientState = $folder->rotateClientState();
        $expiresAt = $this->expiry();
        $notificationUrl = config('msgraph-mailbox.webhooks.notification_url') ?: route('msgraph-mailbox.webhook');

        $subscriptionId = $this->clients->for($folder->mailbox)->request()
            ->post('/subscriptions', [
                'changeType' => $folder->change_types->map(fn (ChangeType $type) => $type->value)->implode(','),
                'notificationUrl' => $notificationUrl,
                'lifecycleNotificationUrl' => $notificationUrl,
                'resource' => "users/{$folder->mailbox}/mailFolders/{$folder->folder_id}/messages",
                'expirationDateTime' => $expiresAt->toIso8601ZuluString(),
                'clientState' => $clientState,
            ])
            ->throw()
            ->json('id');

        if (! is_string($subscriptionId)) {
            throw new InvalidResponseException('Expected Microsoft Graph to return the id of the created subscription.');
        }

        $folder->subscription_id = $subscriptionId;
        $folder->subscription_expires_at = $expiresAt;
        $folder->save();
    }

    private function expiry(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes($this->lifetimeMinutes());
    }

    private function lifetimeMinutes(): int
    {
        return min(config()->integer('msgraph-mailbox.subscriptions.lifetime_minutes'), self::MAX_LIFETIME_MINUTES);
    }
}
