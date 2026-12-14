<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InnoGE\LaravelMsGraphMail\Graph\ClientSecret;
use InnoGE\LaravelMsGraphMail\Graph\GraphClient;
use InnoGE\LaravelMsGraphMail\Graph\GraphCredentials;
use InnoGE\LaravelMsGraphMailbox\Exceptions\MissingCredentialsException;
use InnoGE\LaravelMsGraphMailbox\Facades\Mailbox;
use InnoGE\LaravelMsGraphMailbox\GraphClients;
use InnoGE\LaravelMsGraphMailbox\Models\MailboxFolder;
use InnoGE\LaravelMsGraphMailbox\Subscriptions;

function resolveTenantByDomain(): void
{
    Mailbox::credentialsUsing(fn (string $mailbox): GraphCredentials => new GraphCredentials(
        tenantId: Str::after($mailbox, '@') === 'contoso.example' ? 'tenant-contoso' : 'tenant-fabrikam',
        clientId: 'multi-tenant-app',
        authentication: new ClientSecret('secret'),
    ));
}

function fakeTenants(array $routes = []): void
{
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($routes) {
        if (preg_match('#^https://login\.microsoftonline\.com/([^/]+)/#', $request->url(), $tenant)) {
            return Http::response(['access_token' => "token-{$tenant[1]}", 'expires_in' => 3599]);
        }

        $path = rawurldecode(Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/v1.0'));

        foreach ($routes as $route => $response) {
            [$method, $pattern] = explode(' ', $route, 2);

            if ($request->method() === $method && Str::is($pattern, $path)) {
                return $response;
            }
        }

        return null;
    });
}

function sentWithToken(string $method, string $path, string $token): bool
{
    return Http::recorded()->contains(fn (array $pair) => $pair[0]->method() === $method
        && rawurldecode((string) parse_url($pair[0]->url(), PHP_URL_PATH)) === "/v1.0{$path}"
        && $pair[0]->header('Authorization') === ["Bearer {$token}"]);
}

it('reads each mailbox with a token of its own tenant, also to refresh and delete its subscription', function () {
    config()->set('msgraph-mailbox.mailboxes', ['orders@contoso.example', 'sales@fabrikam.example']);
    resolveTenantByDomain();
    fakeTenants([
        'GET /users/*/mailFolders/inbox' => Http::response(['id' => 'inbox-id']),
        'POST /subscriptions' => Http::response(['id' => 'sub-'.Str::random(4)], 201),
        'PATCH /subscriptions/*' => Http::response([]),
        'DELETE /subscriptions/*' => Http::response([], 204),
    ]);

    app(Subscriptions::class)->reconcile();
    $contoso = MailboxFolder::where('mailbox', 'orders@contoso.example')->sole();
    $subscriptionId = $contoso->subscription_id;
    app(Subscriptions::class)->refresh($contoso);
    app(Subscriptions::class)->unsubscribe($contoso);

    expect(sentWithToken('GET', '/users/orders@contoso.example/mailFolders/inbox', 'token-tenant-contoso'))->toBeTrue()
        ->and(sentWithToken('GET', '/users/sales@fabrikam.example/mailFolders/inbox', 'token-tenant-fabrikam'))->toBeTrue()
        ->and(sentWithToken('PATCH', "/subscriptions/{$subscriptionId}", 'token-tenant-contoso'))->toBeTrue()
        ->and(sentWithToken('DELETE', "/subscriptions/{$subscriptionId}", 'token-tenant-contoso'))->toBeTrue();
});

it('uses the configured credentials without a resolver, and only fails when a mailbox is used without them', function () {
    expect(app(GraphClients::class)->for('support@example.com'))->toBe(app(GraphClient::class));

    $this->bootWith(['msgraph-mailbox.credentials' => []]);

    expect(fn () => app(GraphClients::class)->for('support@example.com'))->toThrow(MissingCredentialsException::class);
});
