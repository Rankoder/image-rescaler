<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Storage;

use App\Infrastructure\Helpers\ExclusiveCopy;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The local storage: files directly in the storage directory, served by GET /files/{name}. The URL takes its host
 * from the HTTP request, and outside one from DEFAULT_URI.
 */
final readonly class LocalImageStorage extends VersionedImageStorage
{
    public function __construct(
        private string $directory,
        private UrlGeneratorInterface $urlGenerator,
        private ExclusiveCopy $copy,
    ) {}

    public function publicUrlFor(string $storedName): string
    {
        return $this->urlGenerator->generate('file', ['name' => $storedName], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    protected function createIfAbsent(string $sourcePath, string $destinationFilename): bool
    {
        return $this->copy->create($sourcePath, $this->directory, $destinationFilename);
    }
}
