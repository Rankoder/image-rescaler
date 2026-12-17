<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Storage;

use App\Domain\Interfaces\ImageStorage;
use App\Infrastructure\Helpers\LocalDisk;
use RuntimeException;

/**
 * The base of every storage: upload() stores under the first free name with a _v<n> suffix (_v1, _v2, …) and removes
 * the source file, so nothing stored is ever overwritten. A storage adds publicUrlFor() and createIfAbsent(), which must
 * create the file only if the name is still free, in one step, so two uploads at the same moment never get the same name.
 */
abstract readonly class VersionedImageStorage implements ImageStorage
{
    private const int MAX_VERSIONS = 1000;

    public function upload(string $sourcePath, string $filename): string
    {
        try {
            $baseName = pathinfo($filename, PATHINFO_FILENAME);
            $extension = pathinfo($filename, PATHINFO_EXTENSION);
            $extension = $extension === '' ? '' : '.' . $extension;

            for ($version = 1; $version <= self::MAX_VERSIONS; $version++) {
                $versionedName = "{$baseName}_v{$version}{$extension}";
                if ($this->createIfAbsent($sourcePath, $versionedName)) {
                    return $versionedName;
                }
            }

            throw new RuntimeException(sprintf('No free name for %s after %d versions.', $filename, self::MAX_VERSIONS));
        } finally {
            LocalDisk::removeFile($sourcePath);
        }
    }

    /**
     * Stores the file under the name unless something is stored there already; false when the name is taken.
     */
    abstract protected function createIfAbsent(string $sourcePath, string $destinationFilename): bool;
}
