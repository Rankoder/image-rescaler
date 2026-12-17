<?php

declare(strict_types=1);

// One operation of the app in a process of its own, for ChildProcessTest; it prints the result.
//   store|add <directory> <source> <name> <start at>    waits until the start, so racing processes start together
//   cover|reencode <directory> <png|jpeg> [<width> <height>]
// cover and reencode take the largest image the service accepts, 5000 × 5000 px (a JPEG rotated by EXIF), and the
// processor of a booted kernel, so the memory of the Symfony stack counts against the limit the caller sets.

use App\Application\Validation\FileNames;
use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageProcessor;
use App\Infrastructure\Adapters\Filesystem\InputDirectory;
use App\Infrastructure\Adapters\Storage\LocalImageStorage;
use App\Infrastructure\Helpers\ExclusiveCopy;
use App\Infrastructure\Kernel;
use Psr\Container\ContainerInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Validator\Validation;
use Tests\Support\TestFiles;

require __DIR__ . '/../../vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
[, $operation, $directory] = $arguments;

if (in_array($operation, ['store', 'add'], true)) {
    [, , , $source, $name, $startAt] = $arguments;
    // both remove the file they are given, so each process takes a copy of its own
    $temporary = $source . '.' . getmypid();
    copy($source, $temporary);
    time_sleep_until((float) $startAt);
    // upload() builds no url, so the generator needs no routes
    echo $operation === 'store'
        ? (new LocalImageStorage($directory, new UrlGenerator(new RouteCollection(), new RequestContext()), new ExclusiveCopy()))->upload($temporary, $name)
        : (new InputDirectory($directory, new ExclusiveCopy(), new FileNames(Validation::createValidator())))->addWithinLimit($temporary, $name, 10)->name;
    exit;
}

$type = $arguments[3];
$files = new TestFiles();
register_shutdown_function($files->remove(...));
$source = $files->add('source', $type === 'png' ? TestFiles::image('png', 5000, 5000) : TestFiles::rotatedJpeg(5000, 5000, 6));

$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
assert($container instanceof ContainerInterface);
$processor = $container->get(ImageProcessor::class);
assert($processor instanceof ImageProcessor);
$format = ImageFormat::from('image/' . $type);
$result = $operation === 'cover'
    ? $processor->cover($source, (int) $arguments[4], (int) $arguments[5], $format)
    : $processor->reencode($source, $format);

// the result goes to the caller's directory, which the test removes
$moved = $directory . '/' . basename($result);
rename($result, $moved);
echo $moved;
