<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Image;

use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageProcessor;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\ImageManager;

/**
 * ImageProcessor on Intervention Image with the GD driver.
 */
final readonly class InterventionImageProcessor implements ImageProcessor
{
    public function __construct(
        private ImageManager $imageManager,
        private string $temporaryDirectory,
    ) {}

    public function cover(string $sourcePath, int $width, int $height, ImageFormat $format): string
    {
        $image = $this->imageManager->decodePath($sourcePath);
        $image->cover($width, $height);

        return $this->write($image, $format);
    }

    public function reencode(string $sourcePath, ImageFormat $format): string
    {
        return $this->write($this->imageManager->decodePath($sourcePath), $format);
    }

    // Unique per call, so parallel requests never overwrite each other's files
    private function write(ImageInterface $image, ImageFormat $format): string
    {
        $path = sprintf('%s/%s.%s', $this->temporaryDirectory, bin2hex(random_bytes(8)), $format->extension());
        $image->save($path);

        return $path;
    }
}
