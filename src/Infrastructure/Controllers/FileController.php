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
        $path = $this->storedPath($name);
        $type = $path === null ? null : $this->imageType($path);

        return match (true) {
            $path === null, $type === null => $this->responses->notFound(),
            default => $this->serve($path, $type),
        };
    }

    /**
     * Null unless the name is a plain image name whose real path is a file directly in the storage directory:
     * a symlink may point anywhere.
     */
    private function storedPath(string $name): ?string
    {
        if (preg_match($this->namePattern(), $name) !== 1) {
            return null;
        }

        $root = realpath($this->storageDirectory);
        $path = realpath($this->storageDirectory . '/' . $name);

        return $root !== false && $path !== false && dirname($path) === $root ? $path : null;
    }

    /**
     * Null for a file that is not an image. A file that exists but cannot be read is a failure, not a 404.
     */
    private function imageType(string $path): ?string
    {
        $type = @(new finfo(FILEINFO_MIME_TYPE))->file($path);

        return match (true) {
            $type === false && is_file($path) => throw new RuntimeException('Cannot read the stored file.'),
            $type === false => null,
            default => ImageFormat::tryFrom($type) === null ? null : $type,
        };
    }

    private function serve(string $path, string $type): ResponseInterface
    {
        return $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', $type)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'public, max-age=86400')
            ->withBody($this->streamFactory->createStreamFromFile($path));
    }

    // Served names use the canonical extension of each format only, as the contract says (.jpg, not .jpeg)
    private function namePattern(): string
    {
        $extensions = array_map(
            static fn(ImageFormat $format): string => $format->extension(),
            ImageFormat::cases(),
        );

        return sprintf('/^[A-Za-z0-9_-]{1,200}\.(%s)\z/', implode('|', $extensions));
    }
}
