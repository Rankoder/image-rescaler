<?php

declare(strict_types=1);

// Makes the largest image the service accepts and processes it in its own process for LargestImageTest,
// with the processor from a booted kernel, so the memory of the Symfony stack counts against the limit.
// The caller sets the memory limit; pass --peak as the 3rd argument to print memory_get_peak_usage(true).

use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageProcessor;
use App\Infrastructure\Kernel;
use Psr\Container\ContainerInterface;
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

$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
assert($container instanceof ContainerInterface);
$processor = $container->get(ImageProcessor::class);
assert($processor instanceof ImageProcessor);
$result = match ($mode) {
    'cover-small' => $processor->cover($source, 60, 40, ImageFormat::Png),
    'cover-full' => $processor->cover($source, 5000, 5000, ImageFormat::Png),
    'reencode-png' => $processor->reencode($source, ImageFormat::Png),
    'reencode-rotated-jpeg' => $processor->reencode($source, ImageFormat::Jpeg),
    default => throw new InvalidArgumentException('Unknown mode: ' . $mode),
};

// The result goes to the caller's directory, which the test removes
$moved = $directory . '/' . basename($result);
rename($result, $moved);

echo $measure ? sprintf("%s\n%d\n", $moved, memory_get_peak_usage(true)) : $moved;
