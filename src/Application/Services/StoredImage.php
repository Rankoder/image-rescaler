<?php

declare(strict_types=1);

namespace App\Application\Services;

/**
 * The result of a resize: the name the storage gave the image and its public URL.
 */
final readonly class StoredImage
{
    public function __construct(
        public string $storedName,
        public string $url,
    ) {}
}
