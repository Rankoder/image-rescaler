<?php

declare(strict_types=1);

// One add to the input directory in its own process, for the test of the image limit: waits until the given moment, so all start together.

use App\Application\Validation\FileNames;
use App\Infrastructure\Adapters\Filesystem\InputDirectory;
use App\Infrastructure\Helpers\ExclusiveCopy;
use Symfony\Component\Validator\Validation;

require __DIR__ . '/../../vendor/autoload.php';

/** @var array{string, string, string, string, string, string} $arguments */
$arguments = $_SERVER['argv'];
[, $directory, $source, $name, $startAt, $limit] = $arguments;

// addWithinLimit() removes the file it is given, so each process takes a copy of its own
$temporary = $source . '.' . getmypid();
copy($source, $temporary);

time_sleep_until((float) $startAt);
echo (new InputDirectory($directory, new ExclusiveCopy(), new FileNames(Validation::createValidator())))
    ->addWithinLimit($temporary, $name, (int) $limit)
    ->name;
