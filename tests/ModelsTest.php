<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use InnoGE\LaravelMsGraphMailbox\Exceptions\InvalidConfigurationException;
use InnoGE\LaravelMsGraphMailbox\Jobs\SyncFolder;
use InnoGE\LaravelMsGraphMailbox\MailboxConfig;
use InnoGE\LaravelMsGraphMailbox\Models\MailboxFolder;
use InnoGE\LaravelMsGraphMailbox\Models\MailboxMessage;
use InnoGE\LaravelMsGraphMailbox\Subscriptions;
use InnoGE\LaravelMsGraphMailbox\Testing\WebhookPayload;
use InnoGE\LaravelMsGraphMailbox\Tests\Fixtures\Models\CustomFolder;
use InnoGE\LaravelMsGraphMailbox\Tests\Fixtures\Models\CustomMessage;

function useCustomModels(): void
{
    config()->set('msgraph-mailbox.models', ['folder' => CustomFolder::class, 'message' => CustomMessage::class]);
}

it('uses the package models by default', function () {
    expect(MailboxConfig::folderModel())->toBe(MailboxFolder::class)
        ->and(MailboxConfig::messageModel())->toBe(MailboxMessage::class);

    config()->set('msgraph-mailbox.models', null);

    expect(MailboxConfig::folderModel())->toBe(MailboxFolder::class)
        ->and(MailboxConfig::messageModel())->toBe(MailboxMessage::class);
});

it('resolves the configured models', function () {
    useCustomModels();

    expect(MailboxConfig::folderModel())->toBe(CustomFolder::class)
        ->and(MailboxConfig::messageModel())->toBe(CustomMessage::class);
});

it('rejects models that do not extend the package models', function (string $key, mixed $model, string $message) {
    config()->set("msgraph-mailbox.models.{$key}", $model);

    expect(fn () => $key === 'folder' ? MailboxConfig::folderModel() : MailboxConfig::messageModel())
        ->toThrow(InvalidConfigurationException::class, "msgraph-mailbox.models.{$key} is invalid: {$message}");
})->with([
    'unrelated folder model' => ['folder', CustomMessage::class, 'expected a model class that is or extends '.MailboxFolder::class.", got '".CustomMessage::class."'"],
    'unknown message model' => ['message', 'App\\Models\\Missing', 'expected a model class that is or extends '.MailboxMessage::class.", got 'App\\Models\\Missing'"],
    'not a string' => ['folder', 42, 'expected a model class that is or extends '.MailboxFolder::class.', got int'],
]);

it('keeps the package tables for models with other names', function () {
    useCustomModels();

    $folder = new CustomFolder;
    $message = new CustomMessage;

    expect($folder->getTable())->toBe('mailbox_folders')
        ->and($message->getTable())->toBe('mailbox_messages')
        ->and($folder->messages()->getForeignKeyName())->toBe('mailbox_folder_id')
        ->and($message->folder()->getForeignKeyName())->toBe('mailbox_folder_id');
});

it('stores observed folders with the configured model', function () {
    useCustomModels();
    fakeGraph([
        'GET /users/support@example.com/mailFolders/inbox' => Http::response(['id' => 'inbox-id']),
        'POST /subscriptions' => Http::response(['id' => 'sub-1'], 201),
    ]);

    app(Subscriptions::class)->reconcile();

    expect(CustomFolder::sole())->subscription_id->toBe('sub-1');
});

it('relates folders and messages through the configured models', function () {
    useCustomModels();

    $folder = CustomFolder::query()->findOrFail(mailboxFolder()->id);
    $folder->messages()->create(['message_id' => 'm1', 'seen_at' => now()]);

    $message = $folder->messages()->sole();

    expect($message)->toBeInstanceOf(CustomMessage::class)
        ->and($message->folder)->toBeInstanceOf(CustomFolder::class)
        ->and($message->folder->is($folder))->toBeTrue();
});

it('hands the configured folder model to the queued sync', function () {
    Bus::fake();
    useCustomModels();

    $this->postJson('/webhooks/msgraph-mailbox', WebhookPayload::change(mailboxFolder()))->assertAccepted();

    Bus::assertDispatched(SyncFolder::class, fn (SyncFolder $job) => $job->folder instanceof CustomFolder);
});
