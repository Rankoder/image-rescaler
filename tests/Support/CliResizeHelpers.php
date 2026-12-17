<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Storage and input directories, source images and output lines for the app:image:resize tests.
 */
trait CliResizeHelpers
{
    /**
     * Creates the storage directory with its input directory inside and returns the storage path.
     */
    protected static function createStorage(TestFiles $files): string
    {
        $input = self::inputDirectory($files);
        mkdir($input, 0o777, true);

        return dirname($input);
    }

    /**
     * The one place that knows where the input directory lies inside the storage directory.
     */
    protected static function inputDirectory(TestFiles $files): string
    {
        return $files->directory() . '/' . dirname(self::inputPath('x'));
    }

    /**
     * Path of a file in the input directory, relative to the directory of the test files.
     */
    protected static function inputPath(string $name): string
    {
        return 'storage/input/' . $name;
    }

    protected static function sourceImage(TestFiles $files, string $name, int $size): void
    {
        $files->png($size, $size, self::inputPath($name));
    }

    /**
     * Files directly in the storage directory, not in the input directory next to them.
     *
     * @return list<string>
     */
    protected static function storedFiles(string $storage): array
    {
        return array_values(array_filter(glob($storage . '/*') ?: [], 'is_file'));
    }

    /**
     * @return list<string>
     */
    protected static function lines(string $text): array
    {
        return array_values(array_filter(explode("\n", $text), static fn(string $line): bool => $line !== ''));
    }
}
