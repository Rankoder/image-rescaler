<?php

declare(strict_types=1);

namespace App\Domain\Interfaces;

use App\Domain\ValueObjects\ImageInfo;

/**
 * Reads a source image for ImageFileRules from its content, never from its name.
 */
interface ImageInspector
{
    public function sizeInBytes(string $path): int;

    /**
     * Type and dimensions read from the content; null when the file is not an image.
     */
    public function inspect(string $path): ?ImageInfo;

    /**
     * Whether the whole image decodes; asked only of an image within the size limits, since decoding takes memory.
     */
    public function decodes(string $path): bool;
}
