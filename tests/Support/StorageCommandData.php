<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Data shared by the tests of both app:storage:* commands, used through #[DataProviderExternal].
 */
final class StorageCommandData
{
    /**
     * The commands that run in every environment and clean up the same way when something is wrong.
     *
     * @return iterable<string, array{string}>
     */
    public static function commands(): iterable
    {
        yield 'remove-partials' => ['app:storage:remove-partials'];
        yield 'clean' => ['app:storage:clean'];
    }
}
