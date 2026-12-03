<?php

declare(strict_types=1);

namespace App\Domain\Interfaces;

use App\Domain\Enums\ImageFormat;

/**
 * Writes an image into a clean temporary file in the given format; the caller removes it once stored.
 */
interface ImageProcessor
{
    /**
     * Scales the image down until it covers width × height and cuts the overflow evenly from both sides.
     */
    public function cover(string $sourcePath, int $width, int $height, ImageFormat $format): string;

    /**
     * Drops embedded metadata such as EXIF and GPS.
     */
    public function reencode(string $sourcePath, ImageFormat $format): string;
}
