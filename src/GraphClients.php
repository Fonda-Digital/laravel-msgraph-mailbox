<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox;

use Illuminate\Contracts\Container\Container;
use InnoGE\LaravelMsGraphMail\Graph\GraphClient;

/**
 * Hands out the Graph client of a mailbox: the configured one, or one built
 * from the mailbox's own credentials. Building a client is cheap: its access
 * token is cached per tenant and app by laravel-msgraph-mail.
 *
 * @internal
 */
final readonly class GraphClients
{
    public function __construct(
        private Container $container,
        private MailboxManager $mailboxes,
    ) {}

    public function for(string $mailbox): GraphClient
    {
        $credentials = $this->mailboxes->credentialsFor($mailbox);

        if ($credentials === null) {
            return $this->container->make(GraphClient::class);
        }

        return new GraphClient($credentials, MailboxServiceProvider::GRAPH_PREFERENCES);
    }
}
