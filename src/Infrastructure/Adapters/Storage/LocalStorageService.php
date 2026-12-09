<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Storage;

use App\Infrastructure\Helpers\ExclusiveCopy;

final class LocalStorageService extends AbstractStorageService
{
    public function __construct(
        private readonly string $directory,
        private readonly string $publicBaseUrl,
        private readonly ExclusiveCopy $copy,
    ) {}

    public function getPublicUrl(string $filePath): string
    {
        return $this->publicBaseUrl . '/files/' . $filePath;
    }

    protected function createIfAbsent(string $sourcePath, string $destinationFilename): bool
    {
        return $this->copy->create($sourcePath, $this->directory, $destinationFilename);
    }
}
