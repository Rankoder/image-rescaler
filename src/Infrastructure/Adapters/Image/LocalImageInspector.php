<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Image;

use App\Domain\Interfaces\ImageInspector;
use App\Domain\ValueObjects\ImageInfo;
use finfo;
use RuntimeException;

/**
 * ImageInspector on finfo, getimagesize() and EXIF; only decodes() decodes the image, with GD.
 */
final readonly class LocalImageInspector implements ImageInspector
{
    public function sizeInBytes(string $path): int
    {
        $size = @filesize($path);
        if ($size === false) {
            throw new RuntimeException('Cannot read the size of the source file.');
        }

        return $size;
    }

    public function inspect(string $path): ?ImageInfo
    {
        $mimeType = $this->mimeType($path);
        $size = str_starts_with($mimeType, 'image/') ? @getimagesize($path) : false;

        return $size === false ? null : $this->imageInfo($path, $mimeType, $size[0], $size[1]);
    }

    // A valid header does not make a decodable image: an animated WebP or a truncated JPEG fails only here
    public function decodes(string $path): bool
    {
        $content = @file_get_contents($path);

        return is_string($content) && @imagecreatefromstring($content) !== false;
    }

    private function mimeType(string $path): string
    {
        $mimeType = @(new finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($mimeType === false) {
            throw new RuntimeException('Cannot read the source file.');
        }

        return $mimeType;
    }

    // Intervention Image auto-orients only JPEGs, so only a JPEG turned a quarter has its sides swapped
    private function imageInfo(string $path, string $mimeType, int $width, int $height): ImageInfo
    {
        return $mimeType === 'image/jpeg' && $this->isRotatedQuarterTurn($path)
            ? new ImageInfo($mimeType, $height, $width)
            : new ImageInfo($mimeType, $width, $height);
    }

    private function isRotatedQuarterTurn(string $path): bool
    {
        $exif = @exif_read_data($path, 'IFD0');
        $orientation = is_array($exif) ? ($exif['Orientation'] ?? null) : null;

        return is_numeric($orientation) && in_array((int) $orientation, [5, 6, 7, 8], true);
    }
}
