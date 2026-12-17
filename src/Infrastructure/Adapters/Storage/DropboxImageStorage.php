<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Storage;

use RuntimeException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Images in a Dropbox folder, through the Dropbox HTTP API v2; the URL is the file's shared link, created or reused.
 */
final readonly class DropboxImageStorage extends VersionedImageStorage
{
    private const string API = 'https://api.dropboxapi.com/2';
    private const string CONTENT = 'https://content.dropboxapi.com/2';

    public function __construct(
        private HttpClientInterface $http,
        private string $accessToken,
        private string $directory,
    ) {}

    public static function fromCredentials(HttpClientInterface $http, string $accessToken, string $directory): self
    {
        if ($accessToken === '') {
            throw new RuntimeException('Dropbox access token is not set.');
        }

        if (!str_starts_with($directory, '/')) {
            throw new RuntimeException(sprintf('DROPBOX_DIRECTORY must start with "/", got "%s".', $directory));
        }

        return new self($http, $accessToken, $directory);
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
            return $this->api('/sharing/create_shared_link_with_settings', ['path' => $path]);
        } catch (RuntimeException $e) {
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
            $links = $this->api('/sharing/list_shared_links', ['path' => $path, 'direct_only' => true]);
        } catch (RuntimeException $e) {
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
        // In "add" mode without autorename Dropbox refuses a taken path with a conflict instead of renaming
        $argument = ['path' => $this->path($destinationFilename), 'mode' => 'add', 'autorename' => false];

        try {
            $this->call(self::CONTENT . '/files/upload', [
                'Content-Type' => 'application/octet-stream',
                'Dropbox-API-Arg' => json_encode($argument, JSON_THROW_ON_ERROR),
            ], (string) file_get_contents($sourcePath));

            return true;
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'conflict')) {
                return false;
            }

            throw new RuntimeException('File upload to Dropbox failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<mixed>
     */
    private function api(string $endpoint, array $parameters): array
    {
        return $this->call(self::API . $endpoint, ['Content-Type' => 'application/json'], json_encode($parameters, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<mixed> the decoded answer
     */
    private function call(string $url, array $headers, string $body): array
    {
        try {
            $response = $this->http->request('POST', $url, ['auth_bearer' => $this->accessToken, 'headers' => $headers, 'body' => $body]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException('Dropbox could not be reached: ' . $e->getMessage(), 0, $e);
        }

        // An error answer carries its reason in error_summary, e.g. path/conflict/file/..
        if ($status !== 200) {
            throw new RuntimeException(sprintf('HTTP %d %s', $status, $content));
        }
        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function path(string $filename): string
    {
        return rtrim($this->directory, '/') . '/' . $filename;
    }
}
