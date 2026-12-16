<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Filesystem;

use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\StoredFileReader;
use App\Domain\ValueObjects\StoredFileInfo;
use finfo;
use RuntimeException;

/**
 * The stored files of the local service: an image file directly in the storage directory.
 * A symlink may point anywhere, so the real path must be such a file.
 */
final readonly class LocalStoredFileReader implements StoredFileReader
{
    public function __construct(private string $storageDirectory) {}

    public function find(string $name): ?StoredFileInfo
    {
        $path = $this->storedPath($name);
        if ($path === null) {
            return null;
        }

        $format = $this->imageFormat($path);

        return $format === null ? null : new StoredFileInfo($path, $format);
    }

    /**
     * Null unless the real path of the name is a file directly in the storage directory.
     */
    private function storedPath(string $name): ?string
    {
        $root = realpath($this->storageDirectory);
        $path = realpath($this->storageDirectory . '/' . $name);

        return $root !== false && $path !== false && dirname($path) === $root ? $path : null;
    }

    /**
     * Null for a file that is not an image. A file that exists but cannot be read is a failure, not a 404.
     */
    private function imageFormat(string $path): ?ImageFormat
    {
        $type = @(new finfo(FILEINFO_MIME_TYPE))->file($path);

        return match (true) {
            $type === false && is_file($path) => throw new RuntimeException('Cannot read the stored file.'),
            $type === false => null,
            default => ImageFormat::tryFrom($type),
        };
    }
}
