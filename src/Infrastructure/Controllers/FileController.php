<?php

declare(strict_types=1);

namespace App\Infrastructure\Controllers;

use App\Application\Services\FindStoredFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves the images stored with the local service.
 */
#[AsController]
final readonly class FileController
{
    public function __construct(private FindStoredFile $findStoredFile) {}

    #[Route('/files/{name}', name: 'file', methods: ['GET'])]
    public function show(string $name): BinaryFileResponse
    {
        $file = $this->findStoredFile->handle($name) ?? throw new NotFoundHttpException('Not found.');

        return new BinaryFileResponse($file->path, 200, [
            'Content-Type' => $file->format->value,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ], true, null, false, false);
    }
}
