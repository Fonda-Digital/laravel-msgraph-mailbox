<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InnoGE\LaravelMsGraphMail\Graph\GraphCredentials;
use InnoGE\LaravelMsGraphMailbox\Contracts\MessageGateway;
use InnoGE\LaravelMsGraphMailbox\Exceptions\InvalidConfigurationException;
use InnoGE\LaravelMsGraphMailbox\Exceptions\MailboxNotAllowedException;
use InnoGE\LaravelMsGraphMailbox\Http\WebhookController;
use InvalidArgumentException;

final class MailboxManager
{
    /** @var (Closure(): iterable<array-key, mixed>)|iterable<array-key, mixed>|null */
    private Closure|iterable|null $observed = null;

    /** @var (Closure(string): GraphCredentials)|null */
    private ?Closure $credentials = null;

    public function __construct(private readonly Container $container) {}

    /**
     * Get a client for the given observed or allowed mailbox.
     */
    public function for(string $address): MailboxClient
    {
        if (! $this->allows($address)) {
            throw new MailboxNotAllowedException($address);
        }

        return $this->forUnrestricted($address);
    }

    /**
     * Get a client for any mailbox. Authorizing the address is up to the caller.
     */
    public function forUnrestricted(string $address): MailboxClient
    {
        $address = ObservedMailbox::normalize($address);
        if (! ObservedMailbox::isAddress($address)) {
            throw new InvalidArgumentException("Expected an email address as mailbox, got [{$address}].");
        }

        return new MailboxClient($address, $this->container->make(MessageGateway::class));
    }

    /**
     * Determine if the given mailbox may be acted on.
     */
    public function allows(string $address): bool
    {
        $address = ObservedMailbox::normalize($address);

        foreach ($this->observed() as $mailbox) {
            if ($mailbox->address === $address) {
                return true;
            }
        }

        $patterns = array_map(Str::lower(...), array_filter(config()->array('msgraph-mailbox.allowed_mailboxes'), is_string(...)));

        return $patterns !== [] && Str::is($patterns, $address);
    }

    /**
     * Register the webhook route.
     */
    public function routes(): void
    {
        Route::post(config()->string('msgraph-mailbox.webhooks.path'), WebhookController::class)
            ->middleware(array_filter(config()->array('msgraph-mailbox.webhooks.middleware'), is_string(...)))
            ->name('msgraph-mailbox.webhook');
    }

    /**
     * Observe the given mailboxes instead of the configured ones.
     *
     * @param  (Closure(): iterable<array-key, mixed>)|iterable<array-key, mixed>  $mailboxes
     */
    public function observe(Closure|iterable $mailboxes): void
    {
        $this->observed = $mailboxes;
    }

    /**
     * Resolve the credentials per mailbox, e.g. to read the mailboxes of several Microsoft tenants with one
     * multi-tenant Entra app. Without a resolver, the configured credentials are used.
     *
     * @param  Closure(string $mailbox): GraphCredentials  $resolver  Gets the lowercase address.
     */
    public function credentialsUsing(Closure $resolver): void
    {
        $this->credentials = $resolver;
    }

    /**
     * The credentials of the given mailbox, or null for the configured ones.
     *
     * @internal
     */
    public function credentialsFor(string $address): ?GraphCredentials
    {
        return $this->credentials === null ? null : ($this->credentials)(ObservedMailbox::normalize($address));
    }

    /**
     * Get the mailboxes the application observes.
     *
     * @return list<ObservedMailbox>
     */
    public function observed(): array
    {
        $mailboxes = [];
        $observed = $this->observed ?? config()->array('msgraph-mailbox.mailboxes');

        foreach ($observed instanceof Closure ? $observed() : $observed as $key => $value) {
            $mailboxes[] = match (true) {
                is_int($key) && is_string($value) => new ObservedMailbox($value),
                is_string($key) && is_array($value) => new ObservedMailbox(
                    $key,
                    (array) ($value['folders'] ?? ObservedMailbox::DEFAULT_FOLDERS),
                    (array) ($value['events'] ?? ObservedMailbox::DEFAULT_EVENTS),
                ),
                default => throw new InvalidConfigurationException('mailboxes', 'expected a list of addresses or a map of address => options'),
            };
        }

        return $mailboxes;
    }
}
