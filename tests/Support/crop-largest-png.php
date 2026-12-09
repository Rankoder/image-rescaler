<?php

declare(strict_types=1);

// Makes the largest image the service accepts and processes it in its own process for LargestImageTest.
// The caller sets the memory limit; pass --peak as the 3rd argument to print memory_get_peak_usage(true).

use App\Domain\Enums\ImageFormat;
use App\Infrastructure\Adapters\Image\InterventionImageProcessor;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;
use Tests\Support\TestFiles;

require __DIR__ . '/../../vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
$directory = $arguments[1];
$mode = $arguments[2] ?? 'cover-small';
$measure = ($arguments[3] ?? '') === '--peak';

$files = new TestFiles();
register_shutdown_function($files->remove(...));

$source = $mode === 'reencode-rotated-jpeg'
    ? $files->jpegWithOrientation(5000, 5000, 6)
    : $files->png(5000, 5000);

if ($measure) {
    gc_collect_cycles();
    memory_reset_peak_usage();
}

$processor = new InterventionImageProcessor(new ImageManager(new GdDriver()), $directory);
$result = match ($mode) {
    'cover-small' => $processor->cover($source, 60, 40, ImageFormat::Png),
    'cover-full' => $processor->cover($source, 5000, 5000, ImageFormat::Png),
    'reencode-png' => $processor->reencode($source, ImageFormat::Png),
    'reencode-rotated-jpeg' => $processor->reencode($source, ImageFormat::Jpeg),
    default => throw new InvalidArgumentException('Unknown mode: ' . $mode),
};

echo $measure ? sprintf("%s\n%d\n", $result, memory_get_peak_usage(true)) : $result;
