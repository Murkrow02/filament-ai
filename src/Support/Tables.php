<?php

declare(strict_types=1);

namespace Murkrow\FilamentAi\Support;

/**
 * Resolves the package's table names from configuration.
 *
 * Every table sits behind `filament-ai.database.prefix` so the package can never
 * collide with the host application's schema, and each individual name stays
 * overridable in case a host already owns one of the defaults.
 */
final class Tables
{
    public static function name(string $key): string
    {
        $prefix = (string) config('filament-ai.database.prefix', 'rag_');
        $table = (string) config("filament-ai.database.tables.{$key}", $key);

        return $prefix.$table;
    }

    public static function documents(): string
    {
        return self::name('documents');
    }

    public static function chunks(): string
    {
        return self::name('chunks');
    }

    /**
     * How many chunks each full-text lexeme occurs in, for keyword weighting.
     */
    public static function lexemes(): string
    {
        return self::name('lexemes');
    }

    /**
     * How many chunks each whole word occurs in (the unstemmed column).
     */
    public static function words(): string
    {
        return self::name('words');
    }

    public static function runs(): string
    {
        return self::name('runs');
    }

    public static function runItems(): string
    {
        return self::name('run_items');
    }

    public static function settings(): string
    {
        return self::name('settings');
    }

    public static function queries(): string
    {
        return self::name('queries');
    }

    public static function citations(): string
    {
        return self::name('citations');
    }

    public static function conversations(): string
    {
        return self::name('conversations');
    }

    /**
     * The folders a person sorts their assistant chats into.
     */
    public static function chatFolders(): string
    {
        return self::name('chat_folders');
    }

    /**
     * Which folder each chat is in: one row per filed conversation.
     */
    public static function chatFolderItems(): string
    {
        return self::name('chat_folder_items');
    }

    public static function connection(): ?string
    {
        $connection = config('filament-ai.database.connection');

        return $connection === null ? null : (string) $connection;
    }
}
