<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Storage;

use App\Infrastructure\Adapters\Storage\DropboxImageStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\TestFiles;

final class DropboxImageStorageTest extends TestCase
{
    private const string UPLOAD = 'https://content.dropboxapi.com/2/files/upload';
    private const string CREATE = 'https://api.dropboxapi.com/2/sharing/create_shared_link_with_settings';
    private const string LIST = 'https://api.dropboxapi.com/2/sharing/list_shared_links';
    private const string FOLDER = '/Apps/thumbnails';
    private const string STORED = '/Apps/thumbnails/thumb_v1.jpg';
    private const array PARAMS = [self::CREATE => ['path' => self::STORED], self::LIST => ['path' => self::STORED, 'direct_only' => true]];

    private TestFiles $files;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    /**
     * @return iterable<string, array{string, list<string>, string, list<string>}>
     */
    public static function uploads(): iterable
    {
        yield 'taken name moves on to the next version' => [self::FOLDER, [self::STORED], 'thumb_v2.jpg', [self::STORED, '/Apps/thumbnails/thumb_v2.jpg']];
        yield 'root folder gives a single slash' => ['/', [], 'thumb_v1.jpg', ['/thumb_v1.jpg']];
    }

    /**
     * @param list<string> $taken
     * @param list<string> $tried
     */
    #[DataProvider('uploads')]
    public function testAddsWithoutRenamingUnderTheFirstFreeVersion(string $folder, array $taken, string $stored, array $tried): void
    {
        $calls = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls, $taken): MockResponse {
            $argument = json_decode(self::header($options, 'Dropbox-API-Arg'), true);
            assert(is_array($argument));
            $calls[] = [$url, self::body($options), $argument];

            return in_array($argument['path'], $taken, true)
                ? new MockResponse('{"error_summary": "path/conflict/file/.."}', ['http_code' => 409])
                : new MockResponse('{}');
        });

        $this->assertSame($stored, $this->storage($http, $folder)->upload($this->files->withContent('image', 'thumb.jpg'), 'thumb.jpg'));
        $this->assertSame(
            array_map(static fn(string $path): array => [self::UPLOAD, 'image', ['path' => $path, 'mode' => 'add', 'autorename' => false]], $tried),
            $calls,
        );
    }

    public function testAnUploadErrorOtherThanAConflictFailsWithItsReason(): void
    {
        $http = new MockHttpClient(new MockResponse('{"error_summary": "invalid_access_token/"}', ['http_code' => 401]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid_access_token');

        $this->storage($http)->upload($this->files->withContent('image', 'thumb.jpg'), 'thumb.jpg');
    }

    /**
     * @return iterable<string, array{array<string, MockResponse>, string}>
     */
    public static function links(): iterable
    {
        yield 'new shared link' => [[self::CREATE => self::answer(['url' => 'https://www.dropbox.com/s/abc/thumb_v1.jpg?dl=0'])], 'https://www.dropbox.com/s/abc/thumb_v1.jpg?dl=0'];
        yield 'existing shared link reused' => [
            [self::CREATE => self::linkExists(), self::LIST => self::answer(['links' => [['url' => 'https://www.dropbox.com/s/old/thumb_v1.jpg?dl=0']]])],
            'https://www.dropbox.com/s/old/thumb_v1.jpg?dl=0',
        ];
    }

    /**
     * @param array<string, MockResponse> $answers
     */
    #[DataProvider('links')]
    public function testThePublicUrlIsASharedLinkToTheStoredFile(array $answers, string $url): void
    {
        $this->assertSame($url, $this->storage($this->answering($answers))->publicUrlFor('thumb_v1.jpg'));
    }

    /**
     * @return iterable<string, array{array<string, MockResponse>, list<string>}>
     */
    public static function linkFailures(): iterable
    {
        $scope = new MockResponse('{"error_summary": "missing_scope/"}', ['http_code' => 401]);

        yield 'link cannot be created' => [[self::CREATE => $scope], [self::STORED, 'sharing.write', 'missing_scope']];
        yield 'existing link cannot be listed' => [[self::CREATE => self::linkExists(), self::LIST => $scope], ['sharing.read', 'missing_scope']];
        yield 'no existing link listed' => [[self::CREATE => self::linkExists(), self::LIST => self::answer(['links' => []])], ['Dropbox returned no link for ' . self::STORED]];
    }

    /**
     * @param array<string, MockResponse> $answers
     * @param list<string> $reasons
     */
    #[DataProvider('linkFailures')]
    public function testAFailedLinkSaysWhy(array $answers, array $reasons): void
    {
        try {
            $this->storage($this->answering($answers))->publicUrlFor('thumb_v1.jpg');
            $this->fail('No exception was thrown.');
        } catch (RuntimeException $exception) {
            foreach ($reasons as $reason) {
                $this->assertStringContainsString($reason, $exception->getMessage());
            }
        }
    }

    public function testTheTokenGoesOnlyIntoTheAuthorizationHeader(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('Bearer secret-token', self::header($options, 'Authorization'));

            return self::answer(['url' => 'https://www.dropbox.com/s/abc/thumb_v1.jpg?dl=0']);
        });

        (new DropboxImageStorage($http, 'secret-token', self::FOLDER))->publicUrlFor('thumb_v1.jpg');
    }

    /**
     * @param array<mixed> $options the request options MockHttpClient passes on
     */
    private static function header(array $options, string $name): string
    {
        $values = is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers'][strtolower($name)] ?? null : null;
        assert(is_array($values) && is_string($values[0] ?? null));

        return substr($values[0], strlen($name) + 2);
    }

    /**
     * @param array<mixed> $options the request options MockHttpClient passes on
     */
    private static function body(array $options): string
    {
        assert(is_string($options['body'] ?? null));

        return $options['body'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function answer(array $body): MockResponse
    {
        return new MockResponse((string) json_encode($body));
    }

    private static function linkExists(): MockResponse
    {
        return new MockResponse('{"error_summary": "shared_link_already_exists/.."}', ['http_code' => 409]);
    }

    private function storage(MockHttpClient $http, string $folder = self::FOLDER): DropboxImageStorage
    {
        return new DropboxImageStorage($http, 'test-token', $folder);
    }

    /**
     * Dropbox answering each endpoint, to the parameters of the stored file only.
     *
     * @param array<string, MockResponse> $answers
     */
    private function answering(array $answers): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($answers): MockResponse {
            $this->assertSame(self::PARAMS[$url], json_decode(self::body($options), true));

            return $answers[$url];
        });
    }
}
