<?php

declare(strict_types=1);

namespace App\Infrastructure\Helpers;

use RuntimeException;

/**
 * Directory and file chores shared by the adapters that write to the local disk.
 */
final class LocalDisk
{
    public static function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $directory));
        }
    }

    // Called from finally blocks, where a failed removal must not replace the failure being handled
    public static function removeFile(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
