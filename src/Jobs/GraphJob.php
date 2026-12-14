<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Jobs;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use InnoGE\LaravelMsGraphMailbox\Events\MailboxAccessLost;
use InnoGE\LaravelMsGraphMailbox\Exceptions\MailboxAccessDeniedException;
use InnoGE\LaravelMsGraphMailbox\Jobs\Middleware\ThrottleGraphRequests;
use Throwable;

/** @internal */
abstract class GraphJob implements ShouldQueue
{
    use Queueable;

    public int $maxExceptions;

    public function __construct()
    {
        $connection = config('msgraph-mailbox.queue.connection');
        $queue = config('msgraph-mailbox.queue.queue');

        $this->maxExceptions = config()->integer('msgraph-mailbox.throttle.max_exceptions');
        $this->onConnection(is_string($connection) ? $connection : null);
        $this->onQueue(is_string($queue) ? $queue : null);
    }

    abstract protected function mailbox(): string;

    public function retryUntil(): CarbonImmutable
    {
        return CarbonImmutable::now()->addHours(config()->integer('msgraph-mailbox.throttle.retry_until_hours'));
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            new ThrottleGraphRequests($this->mailbox()),
            // Lost access does not come back on a retry: fail at once instead of retrying for hours.
            function (self $job, Closure $next): mixed {
                try {
                    return $next($job);
                } catch (RequestException $exception) {
                    $denied = MailboxAccessDeniedException::from($exception, $job->mailbox());

                    if ($denied === null) {
                        throw $exception;
                    }

                    $job->fail($denied);

                    return null;
                }
            },
        ];
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception instanceof MailboxAccessDeniedException) {
            MailboxAccessLost::dispatchOnce($exception->mailbox, $exception->reason);
        }
    }
}
