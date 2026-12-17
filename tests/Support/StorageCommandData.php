<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Data shared by the tests of both app:storage:* commands, used through #[DataProviderExternal].
 */
final class StorageCommandData
{
    /**
     * The commands that run in every environment and behave alike when a directory is missing or the disk fails,
     * with the storage and input paths of a missing directory (relative to the test directory) and the failure.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function commands(): iterable
    {
        yield 'remove-partials' => ['app:storage:remove-partials', 'missing', 'missing/input', 'disk is gone'];
        yield 'clean' => ['app:storage:clean', 'missing', 'missing/input', 'disk is gone'];
    }
}
