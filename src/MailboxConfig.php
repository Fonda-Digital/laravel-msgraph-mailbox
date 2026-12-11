<?php

declare(strict_types=1);

namespace InnoGE\LaravelMsGraphMailbox;

use InnoGE\LaravelMsGraphMailbox\Exceptions\InvalidConfigurationException;
use InnoGE\LaravelMsGraphMailbox\Models\MailboxFolder;
use InnoGE\LaravelMsGraphMailbox\Models\MailboxMessage;

final class MailboxConfig
{
    /**
     * @return class-string<MailboxFolder>
     */
    public static function folderModel(): string
    {
        return self::model('folder', MailboxFolder::class);
    }

    /**
     * @return class-string<MailboxMessage>
     */
    public static function messageModel(): string
    {
        return self::model('message', MailboxMessage::class);
    }

    /**
     * @template TModel of object
     *
     * @param  class-string<TModel>  $base
     * @return class-string<TModel>
     */
    private static function model(string $key, string $base): string
    {
        $model = config("msgraph-mailbox.models.{$key}") ?? $base;

        if (! is_string($model) || ! is_a($model, $base, true)) {
            throw new InvalidConfigurationException(
                "models.{$key}",
                'expected a model class that is or extends '.$base.', got '.(is_string($model) ? "'{$model}'" : get_debug_type($model)),
            );
        }

        return $model;
    }
}
