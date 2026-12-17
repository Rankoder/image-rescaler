<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Data shared by the tests of both app:storage:* commands, used through #[DataProviderExternal].
 */
final class StorageCommandData
{
    /**
     * Each command with the storage and input paths of a missing directory, relative to the test directory.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function missingDirectories(): iterable
    {
        foreach (self::commands() as $name => [$command]) {
            yield $name => [$command, 'missing', 'missing/input'];
        }
    }

    /**
     * Each command with the name of a file it cannot remove: a partial file, which both commands remove.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function failures(): iterable
    {
        foreach (self::commands() as $name => [$command]) {
            yield $name => [$command, '.0123456789abcdef-x.jpg'];
        }
    }

    /**
     * The commands that run in every environment and behave alike when something is wrong.
     *
     * @return iterable<string, array{string}>
     */
    private static function commands(): iterable
    {
        yield 'remove-partials' => ['app:storage:remove-partials'];
        yield 'clean' => ['app:storage:clean'];
    }
}
