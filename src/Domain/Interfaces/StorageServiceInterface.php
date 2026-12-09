<?php

declare(strict_types=1);

namespace App\Domain\Interfaces;

interface StorageServiceInterface
{
    public function upload(string $sourcePath, string $filename): string;

    public function getPublicUrl(string $filePath): string;
}
