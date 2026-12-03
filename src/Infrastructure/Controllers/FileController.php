<?php

declare(strict_types=1);

namespace App\Infrastructure\Controllers;

use App\Domain\Enums\ImageFormat;
use App\Infrastructure\Http\JsonResponses;
use finfo;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

/**
 * Serves images stored with the local service; only plain names of files directly in the storage directory.
 */
final readonly class FileController
{
    public function __construct(
        private string $storageDirectory,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private JsonResponses $responses,
    ) {}

    public function show(string $name): ResponseInterface
    {
        $path = $this->storageDirectory . '/' . $name;
        if (preg_match($this->namePattern(), $name) !== 1) {
            return $this->responses->notFound();
        }

        $type = @(new finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($type === false) {
            if (!is_file($path)) {
                return $this->responses->notFound();
            }

            throw new RuntimeException('Cannot read the stored file.');
        }
        if (ImageFormat::tryFrom($type) === null) {
            return $this->responses->notFound();
        }

        return $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', $type)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'public, max-age=86400')
            ->withBody($this->streamFactory->createStreamFromFile($path));
    }

    private function namePattern(): string
    {
        $extensions = array_map(
            static fn(ImageFormat $format): string => $format->extension(),
            ImageFormat::cases(),
        );

        return sprintf('/^[A-Za-z0-9_-]{1,200}\.(%s)\z/', implode('|', $extensions));
    }
}
