<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

trait HttpTestHelpers
{
    /**
     * @param array<string, UploadedFile> $files
     * @param array<string, string|list<string>> $fields
     */
    private function multipartRequest(
        string $path,
        array $files = [],
        array $fields = [],
        string $contentType = 'multipart/form-data; boundary=contract',
    ): Request {
        return Request::create($path, 'POST', $fields, files: $files, server: ['CONTENT_TYPE' => $contentType]);
    }

    /**
     * Request::create() upper-cases the method, so the server keeps the method as the client sent it.
     */
    private static function request(string $method, string $uri): Request
    {
        $request = Request::create($uri, $method);
        $request->server->set('REQUEST_METHOD', $method);

        return $request;
    }

    private function uploadedFile(string $source, string $clientFilename, int $uploadError = UPLOAD_ERR_OK): UploadedFile
    {
        return new UploadedFile($source, $clientFilename, null, $uploadError, true);
    }

    /** Boots the kernel afresh and answers the request, as the front controller would. */
    private function handle(Request $request): Response
    {
        return self::bootKernel()->handle($request);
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
     * @param list<array{?string, string}> $expected field and code of every error
     */
    private function assertErrorEnvelope(int $status, array $expected, Response $response): void
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame('application/json', $this->header($response, 'Content-Type'));

        $payload = $this->json($response);
        $this->assertSame('error', $payload['status'] ?? null);
        $errors = $payload['errors'] ?? null;
        $this->assertIsArray($errors);

        $actual = [];
        foreach ($errors as $error) {
            $this->assertIsArray($error);
            $actual[] = [$error['field'] ?? null, $error['code'] ?? null];
        }
        $this->assertEqualsCanonicalizing($expected, $actual);
    }
}
