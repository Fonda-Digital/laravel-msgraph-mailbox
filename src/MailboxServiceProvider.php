<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox;

use Illuminate\Console\Scheduling\Schedule;
use InnoGE\LaravelMsGraphMail\Graph\ClientCertificate;
use InnoGE\LaravelMsGraphMail\Graph\ClientSecret;
use InnoGE\LaravelMsGraphMail\Graph\GraphClient;
use InnoGE\LaravelMsGraphMail\Graph\GraphCredentials;
use InnoGE\LaravelMsGraphMailbox\Commands\InstallCommand;
use InnoGE\LaravelMsGraphMailbox\Commands\StatusCommand;
use InnoGE\LaravelMsGraphMailbox\Commands\SubscribeCommand;
use InnoGE\LaravelMsGraphMailbox\Commands\SyncCommand;
use InnoGE\LaravelMsGraphMailbox\Commands\UnsubscribeCommand;
use InnoGE\LaravelMsGraphMailbox\Contracts\MessageGateway;
use InnoGE\LaravelMsGraphMailbox\Exceptions\MissingCredentialsException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class MailboxServiceProvider extends PackageServiceProvider
{
    /** @internal Graph returns ids that survive a move, which the package relies on. */
    public const array GRAPH_PREFERENCES = ['IdType="ImmutableId"'];

    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-msgraph-mailbox')
            ->hasConfigFile('msgraph-mailbox')
            ->hasMigration('create_mailbox_tables')
            ->hasCommands([
                InstallCommand::class,
                SubscribeCommand::class,
                SyncCommand::class,
                UnsubscribeCommand::class,
                StatusCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(GraphClient::class, fn () => new GraphClient($this->credentials(), self::GRAPH_PREFERENCES));
        $this->app->singleton(MailboxManager::class);
        $this->app->bind(MessageGateway::class, GraphMessageGateway::class);
    }

    private function credentials(): GraphCredentials
    {
        $credentials = config()->array('msgraph-mailbox.credentials');
        $value = fn (string $key): ?string => is_string($found = data_get($credentials, $key)) && $found !== '' ? $found : null;

        $certificate = $value('client_certificate.certificate');
        $secret = $certificate === null ? $value('client_secret') : $value('client_certificate.private_key');

        if ($value('tenant_id') === null || $value('client_id') === null || $secret === null) {
            throw new MissingCredentialsException;
        }

        return new GraphCredentials(
            tenantId: (string) $value('tenant_id'),
            clientId: (string) $value('client_id'),
            authentication: $certificate === null
                ? new ClientSecret($secret)
                : new ClientCertificate($certificate, $secret, $value('client_certificate.passphrase')),
        );
    }

    public function packageBooted(): void
    {
        MailboxModels::validate();

        if (config()->boolean('msgraph-mailbox.webhooks.enabled') && config()->boolean('msgraph-mailbox.webhooks.register_route')) {
            $this->app->make(MailboxManager::class)->routes();
        }

        if (config()->boolean('msgraph-mailbox.schedule')) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command(SubscribeCommand::class)->cron(config()->string('msgraph-mailbox.subscriptions.cron'))->onOneServer()->withoutOverlapping();
                $schedule->command(SyncCommand::class)->cron(config()->string('msgraph-mailbox.sync.cron'))->onOneServer();
            });
        }
    }
}
