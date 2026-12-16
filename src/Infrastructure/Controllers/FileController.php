<?php

declare(strict_types=1);

namespace App\Infrastructure\Controllers;

use App\Domain\Enums\ImageFormat;
use finfo;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves images stored with the local service; only plain names of files directly in the storage directory.
 */
#[AsController]
final readonly class FileController
{
    public function __construct(private string $storageDirectory) {}

    #[Route('/files/{name}', name: 'file', methods: ['GET'])]
    public function show(string $name): BinaryFileResponse
    {
        $path = $this->storedPath($name) ?? throw new NotFoundHttpException('Not found.');
        $type = $this->imageType($path) ?? throw new NotFoundHttpException('Not found.');

        return new BinaryFileResponse($path, 200, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ], true, null, false, false);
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
