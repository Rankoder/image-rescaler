<?php

declare(strict_types=1);

namespace Tests\Support;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Sends a PSR-7 request through the Symfony kernel and returns the answer as PSR-7, so the tests keep their requests.
 * The body is what the response really sends, so a HEAD answer has none, as on the wire.
 */
final readonly class PsrHttpKernel
{
    public function __construct(private HttpKernelInterface $kernel) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->kernel->handle((new HttpFoundationFactory())->createRequest($request));

        return $this->toPsr($response);
    }

    private function toPsr(Response $response): ResponseInterface
    {
        $factory = new Psr17Factory();

        ob_start();
        $response->sendContent();
        $body = (string) ob_get_clean();

        $psr = $factory->createResponse($response->getStatusCode());
        /** @var array<string, list<string|null>> $headers */
        $headers = $response->headers->allPreserveCase();
        foreach ($headers as $name => $values) {
            foreach ($values as $value) {
                $psr = $psr->withAddedHeader($name, $value ?? '');
            }
        }

        return $psr->withBody($factory->createStream($body));
    }
}
