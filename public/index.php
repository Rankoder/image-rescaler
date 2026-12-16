<?php

declare(strict_types=1);

use App\Infrastructure\Http\JsonErrorListener;
use App\Infrastructure\Kernel;
use Symfony\Component\HttpFoundation\Request;

require __DIR__ . '/../vendor/autoload.php';

$request = Request::createFromGlobals();

try {
    $kernel = Kernel::fromEnvironment();
    $response = $kernel->handle($request);
    // send() flushes the output, which makes PHP answer with chunked transfer instead of Content-Length
    $response->send(false);
    $kernel->terminate($request, $response);
} catch (Throwable $failure) {
    error_log((string) $failure);
    JsonErrorListener::serverError()->prepare($request)->send(false);
}
