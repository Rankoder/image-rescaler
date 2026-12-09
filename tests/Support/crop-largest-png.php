<?php

declare(strict_types=1);

// Makes the largest image the service accepts and processes it in its own process for LargestImageTest.
// The caller sets the memory limit; pass --peak as the 3rd argument to print memory_get_peak_usage(true).

use App\Domain\Enums\ImageFormat;
use App\Infrastructure\Adapters\Image\InterventionImageProcessor;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;

require __DIR__ . '/../../vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
$directory = $arguments[1];
$mode = $arguments[2] ?? 'cover-small';
$measure = ($arguments[3] ?? '') === '--peak';

$processor = new InterventionImageProcessor(new ImageManager(new GdDriver()), $directory);

$canvas = imagecreatetruecolor(5000, 5000);
if ($canvas === false) {
    throw new RuntimeException('Cannot create 5000x5000 canvas.');
}

if ($mode === 'reencode-rotated-jpeg') {
    $source = $directory . '/largest.jpg';
    imagejpeg($canvas, $source);
    unset($canvas);
    $raw = (string) file_get_contents($source);
    $payload = "Exif\x00\x00II*\x00\x08\x00\x00\x00" . pack('vvvVvvV', 1, 0x0112, 3, 1, 6, 0, 0);
    $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    file_put_contents($source, substr($raw, 0, 2) . $app1 . substr($raw, 2));
} else {
    $source = $directory . '/largest.png';
    imagepng($canvas, $source);
    unset($canvas);
}

if ($measure) {
    gc_collect_cycles();
    memory_reset_peak_usage();
}

$result = match ($mode) {
    'cover-small' => $processor->cover($source, 60, 40, ImageFormat::Png),
    'cover-full' => $processor->cover($source, 5000, 5000, ImageFormat::Png),
    'reencode-png' => $processor->reencode($source, ImageFormat::Png),
    'reencode-rotated-jpeg' => $processor->reencode($source, ImageFormat::Jpeg),
    default => throw new InvalidArgumentException('Unknown mode: ' . $mode),
};

echo $measure ? sprintf("%s\n%d\n", $result, memory_get_peak_usage(true)) : $result;
