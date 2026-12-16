<?php

declare(strict_types=1);

// One upload in its own process, for the test of parallel uploads: waits until the given moment, so all start together.

use App\Infrastructure\Helpers\ExclusiveCopy;
use App\Infrastructure\Adapters\Storage\LocalStorageService;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

require __DIR__ . '/../../vendor/autoload.php';

/** @var array{string, string, string, string, string} $arguments */
$arguments = $_SERVER['argv'];
[, $directory, $source, $name, $startAt] = $arguments;

$temporary = $source . '.' . getmypid();
copy($source, $temporary);

time_sleep_until((float) $startAt);
// upload() does not build a url, so the generator needs no routes
echo (new LocalStorageService($directory, new UrlGenerator(new RouteCollection(), new RequestContext()), new ExclusiveCopy()))->upload($temporary, $name);
