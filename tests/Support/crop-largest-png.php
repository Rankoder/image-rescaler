<?php

declare(strict_types=1);

// Makes the largest PNG the service accepts and crops it, in its own process, for the test of the largest image.
// The caller sets the memory limit; the peak is about 180 MB with the 5000 × 5000 canvas kept in memory.

use App\Domain\Enums\ImageFormat;
use App\Infrastructure\Adapters\Image\InterventionImageProcessor;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;

require __DIR__ . '/../../vendor/autoload.php';

/** @var array{string, string} $arguments */
$arguments = $_SERVER['argv'];
[, $directory] = $arguments;

$source = $directory . '/largest.png';
imagepng(imagecreatetruecolor(5000, 5000), $source);

echo (new InterventionImageProcessor(new ImageManager(new GdDriver()), $directory))
    ->cover($source, 60, 40, ImageFormat::Png);
