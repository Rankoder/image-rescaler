<?php

declare(strict_types=1);

namespace App\Domain\Interfaces;

/**
 * Where resized images are stored, and the public URL of each.
 */
interface ImageStorage
{
    /**
     * Stores the file under a free version of the name and removes the source file; returns the stored name.
     */
    public function upload(string $sourcePath, string $filename): string;

    public function publicUrlFor(string $storedName): string;
}
