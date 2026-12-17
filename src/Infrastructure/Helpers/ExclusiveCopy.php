<?php

declare(strict_types=1);

namespace App\Infrastructure\Helpers;

use RuntimeException;

/**
 * Copies a file to a name only if the name is free, and never shows a partly copied file under it.
 */
final readonly class ExclusiveCopy
{
    public function create(string $sourcePath, string $directory, string $filename): bool
    {
        $this->ensureSourceExists($sourcePath);
        $this->ensureDirectory($directory);

        $partialPath = $this->partialPathFor($directory, $filename);

        try {
            $this->copyToPartial($sourcePath, $partialPath);

            return $this->linkUnlessTaken($partialPath, $directory . '/' . $filename);
        } finally {
            $this->removePartial($partialPath);
        }
    }

    private function ensureSourceExists(string $sourcePath): void
    {
        if (!is_file($sourcePath)) {
            throw new RuntimeException("File not found at path: {$sourcePath}");
        }
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $directory));
        }
    }

    /**
     * Whether the file name is one of the partial files this class writes, so orphans left by a killed process
     * can be found and removed (by StorageCleanup).
     */
    public function isPartial(string $filename): bool
    {
        return preg_match('/^\.[0-9a-f]{16}-/', $filename) === 1;
    }

    private function partialPathFor(string $directory, string $filename): string
    {
        // Written in full under a hidden .{16 hex}-{name} file first, so a reader never sees a partly copied image;
        // isPartial() recognises the same name
        return sprintf('%s/.%s-%s', $directory, bin2hex(random_bytes(8)), $filename);
    }

    private function copyToPartial(string $sourcePath, string $partialPath): void
    {
        if (!copy($sourcePath, $partialPath)) {
            throw new RuntimeException("Failed to copy file from {$sourcePath} to {$partialPath}");
        }
    }

    private function linkUnlessTaken(string $partialPath, string $destinationPath): bool
    {
        // link() creates the name in one step and fails if it exists, so two writers never share it
        if (@link($partialPath, $destinationPath)) {
            return true;
        }
        if (file_exists($destinationPath)) {
            return false;
        }

        throw new RuntimeException("Cannot create {$destinationPath}");
    }

    private function removePartial(string $partialPath): void
    {
        if (file_exists($partialPath)) {
            @unlink($partialPath);
        }
    }
}
