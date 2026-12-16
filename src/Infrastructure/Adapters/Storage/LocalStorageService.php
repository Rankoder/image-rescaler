<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Storage;

use App\Infrastructure\Helpers\ExclusiveCopy;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class LocalStorageService extends AbstractStorageService
{
    public function __construct(
        private readonly string $directory,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ExclusiveCopy $copy,
    ) {}

    /**
     * The host and port come from the HTTP request; outside a request they come from DEFAULT_URI.
     */
    public function getPublicUrl(string $filePath): string
    {
        return $this->urlGenerator->generate('file', ['name' => $filePath], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    protected function createIfAbsent(string $sourcePath, string $destinationFilename): bool
    {
        return $this->copy->create($sourcePath, $this->directory, $destinationFilename);
    }
}
