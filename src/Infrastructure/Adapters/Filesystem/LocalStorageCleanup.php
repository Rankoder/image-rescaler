<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Filesystem;

use App\Domain\Interfaces\StorageCleanup;
use App\Domain\ValueObjects\CleanupResult;
use App\Infrastructure\Helpers\ExclusiveCopy;
use RuntimeException;

/**
 * StorageCleanup on the local disk: the storage and input directories, and the sample images shipped with the
 * application. The partial-file name is recognised by ExclusiveCopy::isPartial(), which holds the pattern. It lists
 * only the files directly in those directories, never follows a symlink and never touches S3 or Dropbox. A file it
 * cannot remove or a directory it cannot read is an exception, so the command fails instead of cleaning less.
 */
final readonly class LocalStorageCleanup implements StorageCleanup
{
    private const string PLACEHOLDER = '.gitkeep';
    private const string LOCK = '.lock';

    public function __construct(
        private string $storageDirectory,
        private string $inputDirectory,
        private string $samplesDirectory,
        private ExclusiveCopy $copy,
    ) {}

    public function removePartials(): void
    {
        foreach (array_unique([$this->storageDirectory, $this->inputDirectory]) as $directory) {
            $this->removeFiles($directory, fn(string $name): bool => $this->copy->isPartial($name), false);
        }
    }

    public function clean(): CleanupResult
    {
        $removed = $this->removeFiles($this->storageDirectory, fn(string $name): bool => $name !== self::PLACEHOLDER);

        if (!$this->inputIsInsideStorage()) {
            return new CleanupResult($removed, true);
        }

        $removed += $this->removeFiles(
            $this->inputDirectory,
            fn(string $name): bool => !in_array($name, [self::PLACEHOLDER, self::LOCK], true),
        );
        $this->restoreSamples();

        return new CleanupResult($removed, false);
    }

    /**
     * Removes the files of the directory that the filter picks, and with $withSymlinks the symlinks too; a symlink
     * goes without its target.
     *
     * @param callable(string): bool $removes
     */
    private function removeFiles(string $directory, callable $removes, bool $withSymlinks = true): int
    {
        $removed = 0;

        foreach ($this->entries($directory) as $name) {
            $path = $directory . '/' . $name;
            $isRemovable = is_link($path) ? $withSymlinks : is_file($path);
            if ($isRemovable && $removes($name)) {
                $this->remove($path);
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * A file that is already gone, removed by another container on the same volume, is not a failure.
     */
    private function remove(string $path): void
    {
        if (!@unlink($path) && (is_link($path) || file_exists($path))) {
            throw new RuntimeException(sprintf('Cannot remove "%s"', $path));
        }
    }

    /**
     * @return list<string>
     */
    private function entries(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $names = @scandir($directory);
        if ($names === false) {
            throw new RuntimeException(sprintf('Cannot read directory "%s"', $directory));
        }

        return array_values(array_diff($names, ['.', '..']));
    }

    /**
     * Compares real paths with a closing slash, so "storage2" is not taken for a directory inside "storage".
     */
    private function inputIsInsideStorage(): bool
    {
        $storage = realpath($this->storageDirectory) ?: $this->storageDirectory;
        $input = realpath($this->inputDirectory) ?: $this->inputDirectory;

        return str_starts_with($input . '/', rtrim($storage, '/') . '/');
    }

    /**
     * Existing files are kept, so an image the user added under a sample's name stays.
     */
    private function restoreSamples(): void
    {
        foreach ($this->entries($this->samplesDirectory) as $name) {
            $path = $this->samplesDirectory . '/' . $name;
            if (is_file($path)) {
                $this->copy->create($path, $this->inputDirectory, $name);
            }
        }
    }
}
