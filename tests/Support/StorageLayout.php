<?php

declare(strict_types=1);

namespace Tests\Support;

use InvalidArgumentException;

/**
 * Where the storage and the input directory lie relative to each other, for the app:storage:* tests.
 */
final class StorageLayout
{
    /**
     * Creates both directories and returns them as ['storage' => …, 'input' => …]. "storage2" is a sibling whose name starts with the
     * name of the storage directory, which a plain prefix comparison would take for a directory inside it.
     * With a missing input directory, only the storage directory is created.
     *
     * @return array{storage: string, input: string}
     */
    public static function create(TestFiles $files, string $layout = 'input inside storage'): array
    {
        $root = $files->directory();
        $storage = $root . '/storage';
        $input = match ($layout) {
            'input inside storage', 'missing input inside storage' => $storage . '/input',
            'input outside storage' => $root . '/photos',
            'input in storage2' => $root . '/storage2',
            default => throw new InvalidArgumentException($layout),
        };
        mkdir($storage);
        if ($layout !== 'missing input inside storage') {
            mkdir($input, 0o777, true);
        }

        return ['storage' => $storage, 'input' => $input];
    }
}
