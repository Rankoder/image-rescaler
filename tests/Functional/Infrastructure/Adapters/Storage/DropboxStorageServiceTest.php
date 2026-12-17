<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Storage;

use App\Infrastructure\Adapters\Storage\DropboxStorageService;
use Kunnu\Dropbox\Dropbox;
use Kunnu\Dropbox\DropboxFile;
use Kunnu\Dropbox\DropboxResponse;
use Kunnu\Dropbox\Exceptions\DropboxClientException;
use Kunnu\Dropbox\Models\FileMetadata;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestFiles;

final class DropboxStorageServiceTest extends TestCase
{
    private const string CONFLICT = '{"error_summary": "path/conflict/file/..", "error": {".tag": "path", "reason": {".tag": "conflict"}}}';

    private TestFiles $files;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testAddsToTheConfiguredFolderAndMovesOnToTheNextVersionOnAConflict(): void
    {
        $source = $this->files->withContent('image', 'thumb.jpg');
        $dropbox = $this->createMock(Dropbox::class);
        $dropbox->expects($this->exactly(2))
            ->method('upload')
            ->willReturnCallback(function (DropboxFile $file, string $path, array $options): FileMetadata {
                $this->assertSame(['mode' => 'add', 'autorename' => false], $options);

                if ($path === '/Apps/thumbnails/thumb_v1.jpg') {
                    throw new DropboxClientException(self::CONFLICT, 409);
                }

                $this->assertSame('/Apps/thumbnails/thumb_v2.jpg', $path);

                return new FileMetadata([]);
            });

        $this->assertSame('thumb_v2.jpg', $this->service($dropbox)->upload($source, 'thumb.jpg'));
    }

    public function testTheRootFolderGivesASingleSlash(): void
    {
        $dropbox = $this->createMock(Dropbox::class);
        $dropbox->expects($this->once())
            ->method('upload')
            ->with($this->isInstanceOf(DropboxFile::class), '/thumb_v1.jpg', $this->anything())
            ->willReturn(new FileMetadata([]));

        $this->assertSame('thumb_v1.jpg', $this->service($dropbox, '/')->upload($this->files->withContent('x', 'thumb.jpg'), 'thumb.jpg'));
    }

    public function testAnErrorOtherThanAConflictFailsWithItsCause(): void
    {
        $source = $this->files->withContent('image', 'thumb.jpg');
        $cause = new DropboxClientException('{"error_summary": "invalid_access_token/"}', 401);
        $dropbox = $this->createStub(Dropbox::class);
        $dropbox->method('upload')->willThrowException($cause);

        try {
            $this->service($dropbox)->upload($source, 'thumb.jpg');
            $this->fail('The upload did not fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($cause, $exception->getPrevious());
        }
    }

    public function testThePublicUrlIsANewSharedLinkToTheFile(): void
    {
        $dropbox = $this->createMock(Dropbox::class);
        $dropbox->expects($this->once())
            ->method('postToAPI')
            ->with('/sharing/create_shared_link_with_settings', ['path' => '/Apps/thumbnails/thumb_v1.jpg'])
            ->willReturn($this->response(['url' => 'https://www.dropbox.com/s/abc/thumb_v1.jpg?dl=0']));

        $this->assertSame('https://www.dropbox.com/s/abc/thumb_v1.jpg?dl=0', $this->service($dropbox)->getPublicUrl('thumb_v1.jpg'));
    }

    public function testAnExistingSharedLinkIsReused(): void
    {
        $dropbox = $this->createStub(Dropbox::class);
        $dropbox->method('postToAPI')->willReturnCallback(
            function (string $endpoint, array $params): DropboxResponse {
                if ($endpoint === '/sharing/create_shared_link_with_settings') {
                    throw new DropboxClientException('{"error_summary": "shared_link_already_exists/.."}', 409);
                }

                $this->assertSame('/sharing/list_shared_links', $endpoint);
                $this->assertSame(['path' => '/Apps/thumbnails/thumb_v1.jpg', 'direct_only' => true], $params);

                return $this->response(['links' => [['url' => 'https://www.dropbox.com/s/old/thumb_v1.jpg?dl=0']]]);
            },
        );

        $this->assertSame('https://www.dropbox.com/s/old/thumb_v1.jpg?dl=0', $this->service($dropbox)->getPublicUrl('thumb_v1.jpg'));
    }

    public function testAFailedLinkKeepsItsCause(): void
    {
        $cause = new DropboxClientException('{"error_summary": "missing_scope/"}', 401);
        $dropbox = $this->createStub(Dropbox::class);
        $dropbox->method('postToAPI')->willThrowException($cause);

        try {
            $this->service($dropbox)->getPublicUrl('thumb_v1.jpg');
            $this->fail('No exception was thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($cause, $exception->getPrevious());
            $this->assertStringContainsString('/Apps/thumbnails/thumb_v1.jpg', $exception->getMessage());
        }
    }

    public function testAnExistingLinkWhoseListingFailsKeepsItsCause(): void
    {
        $cause = new DropboxClientException('{"error_summary": "missing_scope/"}', 401);
        $dropbox = $this->createStub(Dropbox::class);
        $dropbox->method('postToAPI')->willReturnCallback(
            static fn(string $endpoint): never => throw ($endpoint === '/sharing/create_shared_link_with_settings'
                ? new DropboxClientException('{"error_summary": "shared_link_already_exists/.."}', 409)
                : $cause),
        );

        try {
            $this->service($dropbox)->getPublicUrl('thumb_v1.jpg');
            $this->fail('No exception was thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($cause, $exception->getPrevious());
            $this->assertStringContainsString('sharing.read', $exception->getMessage());
        }
    }

    public function testAnExistingLinkThatCannotBeListedFails(): void
    {
        $dropbox = $this->createStub(Dropbox::class);
        $dropbox->method('postToAPI')->willReturnCallback(
            function (string $endpoint): DropboxResponse {
                if ($endpoint === '/sharing/create_shared_link_with_settings') {
                    throw new DropboxClientException('{"error_summary": "shared_link_already_exists/.."}', 409);
                }

                return $this->response(['links' => []]);
            },
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Dropbox returned no link for /Apps/thumbnails/thumb_v1.jpg');
        $this->service($dropbox)->getPublicUrl('thumb_v1.jpg');
    }

    private function service(Dropbox $dropbox, string $directory = '/Apps/thumbnails'): DropboxStorageService
    {
        return new DropboxStorageService($dropbox, $directory);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function response(array $body): DropboxResponse
    {
        $response = $this->createStub(DropboxResponse::class);
        $response->method('getDecodedBody')->willReturn($body);

        return $response;
    }
}
