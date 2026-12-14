<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InnoGE\LaravelMsGraphMailbox\Events\MailboxAccessLost;
use InnoGE\LaravelMsGraphMailbox\Jobs\SyncFolder;
use InnoGE\LaravelMsGraphMailbox\Models\MailboxFolder;
use InnoGE\LaravelMsGraphMailbox\Subscriptions;

function failTokenRequest(string $description): void
{
    Http::preventStrayRequests();
    Http::fake(fn (Request $request) => Str::startsWith($request->url(), 'https://login.microsoftonline.com/')
        ? Http::response(['error' => 'invalid_client', 'error_description' => $description], 400)
        : null);
}

it('fires MailboxAccessLost once when the tenant withdrew its consent', function () {
    Event::fake([MailboxAccessLost::class]);
    failTokenRequest("AADSTS7000229: The client application is missing service principal in the tenant.\r\nTrace ID: 1");

    $first = app(Subscriptions::class)->reconcile();
    app(Subscriptions::class)->reconcile();

    expect($first[0])->toMatchArray(['failed' => true, 'action' => 'access lost: AADSTS7000229: The client application is missing service principal in the tenant.']);
    Event::assertDispatchedTimes(MailboxAccessLost::class, 1);
    Event::assertDispatched(MailboxAccessLost::class, fn (MailboxAccessLost $event) => $event->mailbox === 'support@example.com');
});

it('counts 401, 403 and a missing mailbox as lost access, not a single missing message or a 5xx', function (int $status, ?string $code, bool $isLost) {
    Event::fake([MailboxAccessLost::class]);
    fakeGraph(['GET /users/support@example.com/mailFolders/inbox' => Http::response($code === null ? [] : ['error' => ['code' => $code, 'message' => 'Nope.']], $status)]);

    app(Subscriptions::class)->reconcile();

    $isLost ? Event::assertDispatched(MailboxAccessLost::class) : Event::assertNotDispatched(MailboxAccessLost::class);
})->with([
    '401' => [401, 'InvalidAuthenticationToken', true],
    '403' => [403, 'ErrorAccessDenied', true],
    'mailbox gone' => [404, 'ErrorInvalidUser', true],
    'message gone' => [404, 'ErrorItemNotFound', false],
    'server error' => [503, null, false],
]);

it('fails a job at once when access is lost, instead of retrying', function () {
    Event::fake([MailboxAccessLost::class]);
    fakeGraph(['GET /users/support@example.com/mailFolders/inbox-id/messages/delta' => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied.']], 403)]);

    SyncFolder::dispatch(mailboxFolder());

    Event::assertDispatched(MailboxAccessLost::class, fn (MailboxAccessLost $event) => $event->reason === 'ErrorAccessDenied: Access is denied.');
});

it('removes the folder of a mailbox that is no longer observed, even when its subscription is out of reach', function () {
    Event::fake([MailboxAccessLost::class]);
    mailboxFolder(['mailbox' => 'gone@example.com', 'subscription_id' => 'sub-gone']);
    fakeGraph([
        'GET /users/support@example.com/mailFolders/inbox' => Http::response(['id' => 'inbox-id']),
        'POST /subscriptions' => Http::response(['id' => 'sub-1'], 201),
        'DELETE /subscriptions/sub-gone' => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied.']], 403),
    ]);

    app(Subscriptions::class)->reconcile();

    expect(MailboxFolder::pluck('mailbox')->all())->toBe(['support@example.com']);
});
