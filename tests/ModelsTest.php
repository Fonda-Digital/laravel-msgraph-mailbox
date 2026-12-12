<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxFolder as MailboxFolderContract;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxMessage as MailboxMessageContract;
use InnoGE\LaravelMsGraphMailbox\Enums\ChangeType;
use InnoGE\LaravelMsGraphMailbox\Events\MessageReceived;
use InnoGE\LaravelMsGraphMailbox\Exceptions\InvalidConfigurationException;
use InnoGE\LaravelMsGraphMailbox\Jobs\SyncFolder;
use InnoGE\LaravelMsGraphMailbox\MailboxModels;
use InnoGE\LaravelMsGraphMailbox\Models\Concerns\InteractsWithMailboxMessage;
use InnoGE\LaravelMsGraphMailbox\Models\MailboxFolder;
use InnoGE\LaravelMsGraphMailbox\Models\MailboxMessage;
use InnoGE\LaravelMsGraphMailbox\Subscriptions;
use InnoGE\LaravelMsGraphMailbox\Sync\DeltaSync;
use InnoGE\LaravelMsGraphMailbox\Testing\WebhookPayload;
use InnoGE\LaravelMsGraphMailbox\Tests\Fixtures\Models\CustomFolder;
use InnoGE\LaravelMsGraphMailbox\Tests\Fixtures\Models\CustomMessage;
use InnoGE\LaravelMsGraphMailbox\Tests\Fixtures\Models\MailConnectionFolder;

/**
 * A baselined folder of the configured model, whose next delta page reports one new message.
 */
function folderWithNewMessage(): MailboxFolderContract
{
    $link = 'https://graph.microsoft.com/v1.0/users/support%40example.com/mailFolders/inbox-id/messages/delta';
    fakeGraph([
        'GET /users/support@example.com/mailFolders/inbox-id/messages/delta' => Http::response([
            'value' => [['id' => 'm1', 'changeKey' => 'c1']],
            '@odata.deltaLink' => $link.'?$deltatoken=d2',
        ]),
    ]);

    $folder = new (MailboxModels::folder());
    $folder->forceFill([
        'mailbox' => 'support@example.com',
        'folder' => 'inbox',
        'folder_id' => 'inbox-id',
        'change_types' => collect([ChangeType::Created]),
        'baselined_at' => now()->subDay(),
        'delta_link' => $link.'?$deltatoken=d1',
    ])->save();

    return $folder;
}

it('uses the package models by default', function () {
    expect(MailboxModels::folder())->toBe(MailboxFolder::class)
        ->and(MailboxModels::message())->toBe(MailboxMessage::class);

    config()->set('msgraph-mailbox.models', null);

    expect(MailboxModels::folder())->toBe(MailboxFolder::class)
        ->and(MailboxModels::message())->toBe(MailboxMessage::class);
});

it('rejects models that are no Eloquent model implementing the contract', function (string $key, mixed $model, string $contract, string $got) {
    config()->set("msgraph-mailbox.models.{$key}", $model);

    expect(fn () => $key === 'folder' ? MailboxModels::folder() : MailboxModels::message())
        ->toThrow(InvalidConfigurationException::class, "msgraph-mailbox.models.{$key} is invalid: expected an Eloquent model implementing {$contract}, got {$got}.");
})->with([
    'model without the contract' => ['folder', CustomMessage::class, MailboxFolderContract::class, "'".CustomMessage::class."'"],
    'contract without a model' => ['message', WebhookPayload::class, MailboxMessageContract::class, "'".WebhookPayload::class."'"],
    'unknown class' => ['message', 'App\\Models\\Missing', MailboxMessageContract::class, "'App\\Models\\Missing'"],
    'not a string' => ['folder', 42, MailboxFolderContract::class, 'int'],
]);

it('refuses to boot with an invalid model', function () {
    $this->bootWith(['msgraph-mailbox.models.folder' => 'App\\Models\\Missing']);
})->throws(InvalidConfigurationException::class, 'msgraph-mailbox.models.folder is invalid');

it('stores app models in the package tables', function () {
    // The fixtures set their own table and timestamps, the package's must win.
    expect((new CustomFolder)->getTable())->toBe('mailbox_folders')
        ->and((new CustomMessage)->getTable())->toBe('mailbox_messages')
        ->and((new CustomMessage)->usesTimestamps())->toBeFalse()
        ->and((new CustomFolder)->messages()->getForeignKeyName())->toBe('mailbox_folder_id');
});

it('leaves mass assignment to the app model', function () {
    expect((new CustomFolder)->isFillable('notes'))->toBeTrue()
        ->and((new CustomMessage)->isFillable('message_id'))->toBeFalse();
});

it('rejects a message model on another connection than the folder', function () {
    $message = new class extends Model implements MailboxMessageContract
    {
        use InteractsWithMailboxMessage;

        protected $connection = 'mail';
    };
    config()->set('database.connections.mail', ['driver' => 'sqlite', 'database' => ':memory:']);
    config()->set('msgraph-mailbox.models.message', $message::class);

    expect(fn () => (new MailboxFolder)->messages())
        ->toThrow(InvalidConfigurationException::class, "msgraph-mailbox.models.message is invalid: the message model must use the folder model's connection.");
});

describe('with app models', function () {
    beforeEach(fn () => config()->set('msgraph-mailbox.models', ['folder' => CustomFolder::class, 'message' => CustomMessage::class]));

    it('stores observed folders', function () {
        fakeGraph([
            'GET /users/support@example.com/mailFolders/inbox' => Http::response(['id' => 'inbox-id']),
            'POST /subscriptions' => Http::response(['id' => 'sub-1'], 201),
        ]);

        app(Subscriptions::class)->reconcile();

        expect(CustomFolder::sole())->subscription_id->toBe('sub-1');
    });

    it('hands the folder to the queued sync', function () {
        Bus::fake();

        $this->postJson('/webhooks/msgraph-mailbox', WebhookPayload::change(CustomFolder::query()->findOrFail(mailboxFolder()->id)))->assertAccepted();

        Bus::assertDispatched(SyncFolder::class, fn (SyncFolder $job) => $job->folder instanceof CustomFolder);
    });

    it('tracks synced messages', function () {
        $folder = folderWithNewMessage();

        app(DeltaSync::class)->run($folder, 1);

        expect($folder)->toBeInstanceOf(CustomFolder::class)
            ->and($folder->messages()->sole())->toBeInstanceOf(CustomMessage::class)
            ->message_id->toBe('m1');
    });
});

it('rolls a tracked message back with its event on the folder connection', function () {
    config()->set('database.connections.mail', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('mail');
    (include __DIR__.'/../database/migrations/create_mailbox_tables.php.stub')->up();
    DB::setDefaultConnection($default);
    config()->set('msgraph-mailbox.models.folder', MailConnectionFolder::class);

    $folder = folderWithNewMessage();
    Event::listen(MessageReceived::class, fn () => throw new RuntimeException('listener failed'));

    expect(fn () => app(DeltaSync::class)->run($folder, 1))->toThrow(RuntimeException::class, 'listener failed')
        ->and(DB::connection('mail')->table('mailbox_folders')->count())->toBe(1)
        ->and(DB::connection('mail')->table('mailbox_messages')->count())->toBe(0);
});

arch('the package models are final')
    ->expect([MailboxFolder::class, MailboxMessage::class])
    ->toBeFinal();
