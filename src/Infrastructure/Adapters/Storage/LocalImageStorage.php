<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Storage;

use App\Infrastructure\Helpers\ExclusiveCopy;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class LocalImageStorage extends VersionedImageStorage
{
    public function __construct(
        private string $directory,
        private UrlGeneratorInterface $urlGenerator,
        private ExclusiveCopy $copy,
    ) {}

    /**
     * The host and port come from the HTTP request; outside a request they come from DEFAULT_URI.
     */
    public function publicUrlFor(string $storedName): string
    {
        return $this->urlGenerator->generate('file', ['name' => $storedName], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    protected function createIfAbsent(string $sourcePath, string $destinationFilename): bool
    {
        return $this->copy->create($sourcePath, $this->directory, $destinationFilename);
    }
}
