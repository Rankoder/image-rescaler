<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Storage;

use Kunnu\Dropbox\Dropbox;
use Kunnu\Dropbox\DropboxApp;
use Kunnu\Dropbox\DropboxFile;
use Kunnu\Dropbox\Exceptions\DropboxClientException;
use RuntimeException;

final readonly class DropboxImageStorage extends VersionedImageStorage
{
    public function __construct(
        private Dropbox $dropbox,
        private string $directory,
    ) {}

    public static function fromCredentials(string $accessToken, string $directory): self
    {
        if ($accessToken === '') {
            throw new RuntimeException('Dropbox access token is not set.');
        }

        if (!str_starts_with($directory, '/')) {
            throw new RuntimeException(sprintf('DROPBOX_DIRECTORY must start with "/", got "%s".', $directory));
        }

        return new self(new Dropbox(new DropboxApp('', '', $accessToken)), $directory);
    }

    public function publicUrlFor(string $storedName): string
    {
        $path = $this->path($storedName);

        return $this->urlOf($this->createSharedLink($path) ?? $this->existingSharedLink($path), $path);
    }

    /**
     * @return array<mixed>|null null when the file has a shared link already
     */
    private function createSharedLink(string $path): ?array
    {
        try {
            return $this->dropbox->postToAPI('/sharing/create_shared_link_with_settings', ['path' => $path])->getDecodedBody();
        } catch (DropboxClientException $e) {
            if (str_contains($e->getMessage(), 'shared_link_already_exists')) {
                return null;
            }

            throw new RuntimeException(sprintf(
                '%s is stored on Dropbox, but no shared link could be created; the token needs the sharing.write scope. Dropbox said: %s',
                $path,
                $e->getMessage(),
            ), 0, $e);
        }
    }

    private function existingSharedLink(string $path): mixed
    {
        try {
            $links = $this->dropbox->postToAPI('/sharing/list_shared_links', ['path' => $path, 'direct_only' => true])->getDecodedBody();
        } catch (DropboxClientException $e) {
            throw new RuntimeException(sprintf(
                '%s is stored on Dropbox and has a shared link, but it could not be listed; the token needs the sharing.read scope. Dropbox said: %s',
                $path,
                $e->getMessage(),
            ), 0, $e);
        }

        return is_array($links['links'] ?? null) ? ($links['links'][0] ?? null) : null;
    }

    private function urlOf(mixed $link, string $path): string
    {
        if (!is_array($link) || !is_string($link['url'] ?? null)) {
            throw new RuntimeException('Dropbox returned no link for ' . $path);
        }

        return $link['url'];
    }

    protected function createIfAbsent(string $sourcePath, string $destinationFilename): bool
    {
        try {
            // In "add" mode without autorename Dropbox refuses a taken path with a conflict instead of renaming
            $this->dropbox->upload(new DropboxFile($sourcePath), $this->path($destinationFilename), ['mode' => 'add', 'autorename' => false]);

            return true;
        } catch (DropboxClientException $e) {
            if (str_contains($e->getMessage(), 'conflict')) {
                return false;
            }

            throw new RuntimeException('File upload to Dropbox failed: ' . $e->getMessage(), 0, $e);
        }
    }

    private function path(string $filename): string
    {
        return rtrim($this->directory, '/') . '/' . $filename;
    }
}
