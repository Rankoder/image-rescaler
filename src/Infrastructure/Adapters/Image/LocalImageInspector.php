<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Image;

use App\Domain\Interfaces\ImageInspector;
use App\Domain\ValueObjects\ImageInfo;
use finfo;
use RuntimeException;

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
        $mimeType = @(new finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($mimeType === false) {
            throw new RuntimeException('Cannot read the source file.');
        }
        if (!str_starts_with($mimeType, 'image/')) {
            return null;
        }

        $size = @getimagesize($path);
        if ($size === false) {
            return null;
        }

        [$width, $height] = $mimeType === 'image/jpeg' && $this->isRotatedQuarterTurn($path)
            ? [$size[1], $size[0]]
            : [$size[0], $size[1]];

        return new ImageInfo($mimeType, $width, $height);
    }

    // A valid header does not make a decodable image: an animated WebP or a truncated JPEG fails only here
    public function decodes(string $path): bool
    {
        $content = @file_get_contents($path);

        return is_string($content) && @imagecreatefromstring($content) !== false;
    }

    // Intervention Image auto-orients only JPEGs; PNG and WebP keep their stored pixel dimensions
    private function isRotatedQuarterTurn(string $path): bool
    {
        $exif = @exif_read_data($path, 'IFD0');
        $orientation = is_array($exif) ? ($exif['Orientation'] ?? null) : null;

        return is_numeric($orientation) && in_array((int) $orientation, [5, 6, 7, 8], true);
    }
}
