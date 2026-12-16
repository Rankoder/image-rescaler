<?php

declare(strict_types=1);

namespace Tests\Contract;

use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ResponseValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\HttpTestHelpers;

trait MatchesContract
{
    use HttpTestHelpers;

    private static ?ResponseValidator $contract = null;

    private function assertMatchesContract(string $method, string $path, Response $response): void
    {
        self::$contract ??= (new ValidatorBuilder())
            ->fromYamlFile(__DIR__ . '/../../openapi.yaml')
            ->getResponseValidator();

        self::$contract->validate(new OperationAddress($path, $method), $this->toPsr($response));
        $this->addToAssertionCount(1);
    }

    /**
     * @param list<array{?string, string}> $expected field and code of every error
     */
    private function assertErrors(int $status, array $expected, string $method, string $path, Response $response): void
    {
        $this->assertMatchesContract($method, $path, $response);
        $this->assertErrorEnvelope($status, $expected, $response);
    }

    /**
     * The OpenAPI validator reads PSR-7 messages, so the answer is copied into one.
     */
    private function toPsr(Response $response): ResponseInterface
    {
        $factory = new Psr17Factory();

        $psr = $factory->createResponse($response->getStatusCode());
        /** @var array<string, list<string|null>> $headers */
        $headers = $response->headers->allPreserveCase();
        foreach ($headers as $name => $values) {
            foreach ($values as $value) {
                $psr = $psr->withAddedHeader($name, $value ?? '');
            }
        }

        return $psr->withBody($factory->createStream($this->body($response)));
    }
}
