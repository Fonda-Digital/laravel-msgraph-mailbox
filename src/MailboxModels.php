<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxFolder as MailboxFolderContract;
use InnoGE\LaravelMsGraphMailbox\Contracts\MailboxMessage as MailboxMessageContract;
use InnoGE\LaravelMsGraphMailbox\Exceptions\InvalidConfigurationException;
use InnoGE\LaravelMsGraphMailbox\Models\MailboxFolder;
use InnoGE\LaravelMsGraphMailbox\Models\MailboxMessage;

/** @internal */
final class MailboxModels
{
    /**
     * Fails fast on a misconfigured model, so a typo surfaces at boot instead of in a queued job.
     */
    public static function validate(): void
    {
        self::folder();
        self::message();
    }

    /**
     * @return class-string<Model&MailboxFolderContract>
     */
    public static function folder(): string
    {
        return self::resolve('folder', MailboxFolderContract::class, MailboxFolder::class);
    }

    /**
     * @return class-string<Model&MailboxMessageContract>
     */
    public static function message(): string
    {
        return self::resolve('message', MailboxMessageContract::class, MailboxMessage::class);
    }

    /**
     * @return Builder<Model&MailboxFolderContract>
     */
    public static function folders(?string $mailbox = null): Builder
    {
        return self::folder()::query()->when($mailbox, fn (Builder $query, string $mailbox) => $query->where('mailbox', ObservedMailbox::normalize($mailbox)));
    }

    /**
     * The folder's tracked messages. They share the folder's connection: the foreign key, its cascade and
     * the sync transaction only hold within one database.
     *
     * @return HasMany<Model&MailboxMessageContract, Model>
     */
    public static function messagesOf(MailboxFolderContract $folder): HasMany
    {
        $messages = $folder->hasMany(self::message(), 'mailbox_folder_id');

        if ($messages->getRelated()->getConnectionName() !== $folder->getConnectionName()) {
            throw new InvalidConfigurationException('models.message', 'the message model must use the folder model\'s connection');
        }

        return $messages;
    }

    /**
     * @template TContract of object
     *
     * @param  class-string<TContract>  $contract
     * @param  class-string<Model&TContract>  $default
     * @return class-string<Model&TContract>
     */
    private static function resolve(string $key, string $contract, string $default): string
    {
        $model = config("msgraph-mailbox.models.{$key}") ?? $default;

        if (! is_string($model) || ! is_subclass_of($model, Model::class) || ! is_a($model, $contract, true)) {
            throw new InvalidConfigurationException(
                "models.{$key}",
                'expected an Eloquent model implementing '.$contract.', got '.(is_string($model) ? "'{$model}'" : get_debug_type($model)),
            );
        }

        return $model;
    }
}
