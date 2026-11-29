<?php

declare(strict_types=1);

namespace App\Infrastructure\Filesystem;

use App\Domain\Enums\ImageAddOutcome;
use App\Domain\Interfaces\ImageLibrary;
use App\Domain\ValueObjects\ImageName;
use RuntimeException;

/**
 * The input directory: where the CLI and GET/POST /images read and add images. A name that resolves outside it is rejected.
 */
final readonly class InputDirectory implements ImageLibrary
{
    public function __construct(
        private string $path,
        private ExclusiveCopy $copy,
    ) {}

    public function names(): array
    {
        if (!is_dir($this->path)) {
            return [];
        }

        $names = array_values(array_filter(
            scandir($this->path) ?: [],
            fn(string $name): bool => $this->path($name) !== null,
        ));
        sort($names);

        return $names;
    }

    public function path(string $name): ?string
    {
        $root = realpath($this->path);
        if ($root === false) {
            return null;
        }
        if (!ImageName::isValid($name)) {
            return null;
        }

        $path = realpath($root . '/' . $name);
        if ($path === false || !is_file($path)) {
            return null;
        }
        // A symlink inside the directory may still point outside it
        if (!str_starts_with($path, $root . '/')) {
            return null;
        }

        return $path;
    }

    public function addWithinLimit(string $sourcePath, string $name, int $limit): ImageAddOutcome
    {
        try {
            if (!is_dir($this->path) && !mkdir($this->path, 0777, true) && !is_dir($this->path)) {
                throw new RuntimeException(sprintf('Directory "%s" was not created', $this->path));
            }

            $lock = fopen($this->path . '/.lock', 'c');
            if ($lock === false) {
                throw new RuntimeException(sprintf('Cannot open lock file in "%s"', $this->path));
            }

            try {
                if (!flock($lock, LOCK_EX)) {
                    throw new RuntimeException(sprintf('Cannot lock directory "%s"', $this->path));
                }

                if (count($this->names()) >= $limit) {
                    return ImageAddOutcome::LimitReached;
                }

                return $this->copy->create($sourcePath, $this->path, $name)
                    ? ImageAddOutcome::Added
                    : ImageAddOutcome::AlreadyExists;
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } finally {
            if (is_file($sourcePath)) {
                unlink($sourcePath);
            }
        }
    }
}
