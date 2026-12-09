<?php

declare(strict_types=1);

use App\Infrastructure\Http\HttpKernel;
use App\Infrastructure\Http\JsonResponses;
use App\Infrastructure\Kernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface;

require __DIR__ . '/vendor/autoload.php';

$rawEnv = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? (getenv('APP_ENV') ?: null);
$env = is_string($rawEnv) && $rawEnv !== '' ? $rawEnv : 'prod';
$rawDebug = $_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? (getenv('APP_DEBUG') !== false ? getenv('APP_DEBUG') : null);
$debug = $rawDebug !== null ? filter_var($rawDebug, FILTER_VALIDATE_BOOL) : $env !== 'prod';

$factory = new Psr17Factory();
$request = (new ServerRequestCreator($factory, $factory, $factory, $factory))->fromGlobals();

try {
    $kernel = new Kernel($env, $debug);
    $kernel->boot();
    $httpKernel = $kernel->getContainer()->get(HttpKernel::class);
    assert($httpKernel instanceof HttpKernel);
    $response = $httpKernel->handle($request);
} catch (Throwable $failure) {
    error_log((string) $failure);
    $response = (new JsonResponses($factory, $factory))->serverError();
    if ($request->getMethod() === 'HEAD') {
        $response = $response->withBody($factory->createStream());
    }
}

$emit = function (ResponseInterface $response): void {
    http_response_code($response->getStatusCode());
    foreach ($response->getHeaders() as $name => $values) {
        foreach ($values as $value) {
            header(sprintf('%s: %s', $name, $value), false);
        }
    }
    echo $response->getBody();
};

$emit($response);
