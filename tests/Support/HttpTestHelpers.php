<?php

declare(strict_types=1);

namespace Tests\Support;

use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ResponseValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requests to the kernel of an AppTestCase, what its answers send, and whether they match openapi.yaml.
 */
trait HttpTestHelpers
{
    private static ?ResponseValidator $contract = null;
    private SpyLogger $logger;

    /**
     * @param array<string, UploadedFile> $files
     * @param array<string, string|list<string>> $fields
     */
    private function multipartRequest(string $uri, array $files = [], array $fields = []): Request
    {
        return Request::create($uri, 'POST', $fields, files: $files, server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=contract']);
    }

    // Request::create() upper-cases the method, so the server keeps the method as the client sent it
    private static function request(string $method, string $uri): Request
    {
        $request = Request::create($uri, $method);
        $request->server->set('REQUEST_METHOD', $method);

        return $request;
    }

    private function uploadedFile(string $content, string $clientFilename, int $uploadError = UPLOAD_ERR_OK): UploadedFile
    {
        return new UploadedFile($this->files->add('uploads/' . uniqid(), $content), $clientFilename, null, $uploadError, true);
    }

    /**
     * Boots the kernel afresh, as the front controller would, with a logger to look into and the given services replaced.
     *
     * @param array<string, object> $services
     */
    private function handle(Request $request, array $services = []): Response
    {
        $kernel = self::bootKernel();
        $this->logger = new SpyLogger();
        foreach ([LoggerInterface::class => $this->logger, ...$services] as $id => $service) {
            self::getContainer()->set($id, $service);
        }

        return $kernel->handle($request);
    }

    /**
     * The bytes the response sends: a file is read from disk, and a HEAD answer has none, as on the wire.
     */
    private function body(Response $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    private function header(Response $response, string $name): string
    {
        return (string) $response->headers->get($name, '');
    }

    /**
     * @return array<mixed>
     */
    private function json(Response $response): array
    {
        $decoded = json_decode($this->body($response), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * A client error logs nothing; a server error logs one error.
     *
     * @param list<array{?string, string}> $expected field and code of every error
     */
    private function assertErrorEnvelope(int $status, array $expected, Response $response): void
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame('application/json', $this->header($response, 'Content-Type'));
        $payload = $this->json($response);
        $this->assertSame('error', $payload['status'] ?? null);
        $this->assertIsArray($payload['errors'] ?? null);
        $this->assertEqualsCanonicalizing($expected, array_map(
            static fn(mixed $error): array => is_array($error) ? [$error['field'] ?? null, $error['code'] ?? null] : [],
            $payload['errors'],
        ));
        $this->assertSame($status < 500 ? [] : ['error'], array_column($this->logger->records, 0));
    }

    private function assertMatchesContract(string $method, string $path, Response $response): void
    {
        self::$contract ??= (new ValidatorBuilder())->fromYamlFile(__DIR__ . '/../../openapi.yaml')->getResponseValidator();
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

    // The OpenAPI validator reads PSR-7 messages, so the answer is copied into one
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
