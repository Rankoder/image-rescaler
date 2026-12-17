<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Filesystem;

use App\Application\Validation\FileNames;
use App\Domain\Enums\ImageAddOutcome;
use App\Domain\Interfaces\ImageLibrary;
use App\Infrastructure\Helpers\ExclusiveCopy;
use RuntimeException;

/**
 * The input directory: where the CLI and GET/POST /images read and add images. A name that resolves outside it is rejected.
 */
final readonly class InputDirectory implements ImageLibrary
{
    public function __construct(
        private string $directory,
        private ExclusiveCopy $copy,
        private FileNames $names,
    ) {}

    public function names(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }

        $names = array_values(array_filter(
            scandir($this->directory) ?: [],
            fn(string $name): bool => $this->path($name) !== null,
        ));
        sort($names);

        return $names;
    }

    public function path(string $name): ?string
    {
        return $this->names->isInputImage($name) ? $this->resolvedInside($name) : null;
    }

    /**
     * A symlink may point anywhere, so the real path must be a file directly in the directory.
     */
    private function resolvedInside(string $name): ?string
    {
        $root = realpath($this->directory);
        $path = $root !== false ? realpath("{$root}/{$name}") : false;

        return ($path !== false && dirname($path) === $root && is_file($path))
            ? $path
            : null;
    }

    public function addWithinLimit(string $sourcePath, string $name, int $limit): ImageAddOutcome
    {
        try {
            $this->ensureDirectory();
            $lock = $this->lock();

            try {
                return $this->addUnlessFull($sourcePath, $name, $limit);
            } finally {
                $this->unlock($lock);
            }
        } finally {
            $this->removeTemporary($sourcePath);
        }
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0777, true) && !is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $this->directory));
        }
    }

    /**
     * @return resource
     */
    private function lock()
    {
        $lock = fopen($this->directory . '/.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException(sprintf('Cannot open lock file in "%s"', $this->directory));
        }
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new RuntimeException(sprintf('Cannot lock directory "%s"', $this->directory));
        }

        return $lock;
    }

    private function addUnlessFull(string $sourcePath, string $name, int $limit): ImageAddOutcome
    {
        if (count($this->names()) >= $limit) {
            return ImageAddOutcome::LimitReached;
        }

        return $this->copy->create($sourcePath, $this->directory, $name)
            ? ImageAddOutcome::Added
            : ImageAddOutcome::AlreadyExists;
    }

    /**
     * @param resource $lock
     */
    private function unlock($lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    private function removeTemporary(string $sourcePath): void
    {
        if (is_file($sourcePath)) {
            unlink($sourcePath);
        }
    }
}
