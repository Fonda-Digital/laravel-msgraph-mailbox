<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox\Exceptions;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The app may no longer read a mailbox: the tenant's consent was withdrawn,
 * the tenant or app is gone, or the mailbox was deleted or moved out of the
 * app's Exchange RBAC scope. Retrying does not help.
 */
final class MailboxAccessDeniedException extends RuntimeException
{
    private const array MAILBOX_GONE_CODES = ['ErrorInvalidUser', 'MailboxNotEnabledForRESTAPI'];

    public function __construct(public readonly string $mailbox, public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct("Access to mailbox [{$mailbox}] was lost: {$reason}", previous: $previous);
    }

    /**
     * The exception for a failed token or Graph request that means access was lost, or null for any other failure.
     */
    public static function from(Throwable $exception, string $mailbox): ?self
    {
        if ($exception instanceof self) {
            return $exception;
        }

        if (! $exception instanceof RequestException) {
            return null;
        }

        $response = $exception->response;
        $isTokenRequest = Str::startsWith((string) $response->effectiveUri(), 'https://login.microsoftonline.com/');
        $description = $response->json('error_description');
        $code = $response->json('error.code');
        $message = $response->json('error.message');
        $message = is_string($message) ? $message : $response->reason();

        $reason = match (true) {
            $isTokenRequest => is_string($description) && Str::contains($description, 'AADSTS') ? Str::before($description, "\r\n") : null,
            in_array($response->status(), [401, 403], true) => (is_string($code) ? "{$code}: " : '').$message,
            $response->notFound() && in_array($code, self::MAILBOX_GONE_CODES, true) => "{$code}: {$message}",
            default => null,
        };

        return $reason === null ? null : new self($mailbox, Str::limit((string) $reason, 500), $exception);
    }
}
