<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

/**
 * Type and dimensions read from an image's content; for a JPEG the dimensions are those after EXIF orientation.
 */
final readonly class ImageInfo
{
    public function __construct(
        public string $mimeType,
        public int $width,
        public int $height,
    ) {}
}
