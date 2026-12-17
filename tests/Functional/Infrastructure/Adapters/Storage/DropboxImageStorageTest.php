<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Storage;

use App\Infrastructure\Adapters\Storage\DropboxImageStorage;
use Kunnu\Dropbox\Dropbox;
use Kunnu\Dropbox\DropboxFile;
use Kunnu\Dropbox\DropboxResponse;
use Kunnu\Dropbox\Exceptions\DropboxClientException;
use Kunnu\Dropbox\Models\FileMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestFiles;
use Throwable;

final class DropboxImageStorageTest extends TestCase
{
    private const string CREATE = '/sharing/create_shared_link_with_settings';
    private const string LIST = '/sharing/list_shared_links';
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
        $dropbox = $this->createStub(Dropbox::class);
        $dropbox->method('upload')->willReturnCallback(
            static function (DropboxFile $file, string $path, array $options) use (&$calls, $taken): FileMetadata {
                $calls[] = [$path, $options];

                return in_array($path, $taken, true)
                    ? throw new DropboxClientException('{"error_summary": "path/conflict/file/.."}', 409)
                    : new FileMetadata([]);
            },
        );

        $this->assertSame($stored, (new DropboxImageStorage($dropbox, $folder))->upload($this->files->withContent('image', 'thumb.jpg'), 'thumb.jpg'));
        $this->assertSame(
            array_map(static fn(string $path): array => [$path, ['mode' => 'add', 'autorename' => false]], $tried),
            $calls,
        );
    }

    public function testAnUploadErrorOtherThanAConflictFailsWithItsCause(): void
    {
        $cause = new DropboxClientException('{"error_summary": "invalid_access_token/"}', 401);
        $dropbox = $this->createStub(Dropbox::class);
        $dropbox->method('upload')->willThrowException($cause);

        try {
            $this->storage($dropbox)->upload($this->files->withContent('image', 'thumb.jpg'), 'thumb.jpg');
            $this->fail('The upload did not fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($cause, $exception->getPrevious());
        }
    }

    /**
     * @return iterable<string, array{array<string, array<string, mixed>|Throwable>, string}>
     */
    public static function links(): iterable
    {
        yield 'new shared link' => [[self::CREATE => ['url' => 'https://www.dropbox.com/s/abc/thumb_v1.jpg?dl=0']], 'https://www.dropbox.com/s/abc/thumb_v1.jpg?dl=0'];
        yield 'existing shared link reused' => [
            [self::CREATE => self::linkExists(), self::LIST => ['links' => [['url' => 'https://www.dropbox.com/s/old/thumb_v1.jpg?dl=0']]]],
            'https://www.dropbox.com/s/old/thumb_v1.jpg?dl=0',
        ];
    }

    /**
     * @param array<string, array<string, mixed>|Throwable> $answers
     */
    #[DataProvider('links')]
    public function testThePublicUrlIsASharedLinkToTheStoredFile(array $answers, string $url): void
    {
        $this->assertSame($url, $this->storage($this->answering($answers))->publicUrlFor('thumb_v1.jpg'));
    }

    /**
     * @return iterable<string, array{array<string, array<string, mixed>|Throwable>, ?Throwable, string}>
     */
    public static function linkFailures(): iterable
    {
        $scope = new DropboxClientException('{"error_summary": "missing_scope/"}', 401);

        yield 'link cannot be created' => [[self::CREATE => $scope], $scope, self::STORED];
        yield 'existing link cannot be listed' => [[self::CREATE => self::linkExists(), self::LIST => $scope], $scope, 'sharing.read'];
        yield 'no existing link listed' => [[self::CREATE => self::linkExists(), self::LIST => ['links' => []]], null, 'Dropbox returned no link for ' . self::STORED];
    }

    /**
     * @param array<string, array<string, mixed>|Throwable> $answers
     */
    #[DataProvider('linkFailures')]
    public function testAFailedLinkSaysWhyAndKeepsItsCause(array $answers, ?Throwable $cause, string $message): void
    {
        try {
            $this->storage($this->answering($answers))->publicUrlFor('thumb_v1.jpg');
            $this->fail('No exception was thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($cause, $exception->getPrevious());
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private static function linkExists(): DropboxClientException
    {
        return new DropboxClientException('{"error_summary": "shared_link_already_exists/.."}', 409);
    }

    private function storage(Dropbox $dropbox): DropboxImageStorage
    {
        return new DropboxImageStorage($dropbox, self::FOLDER);
    }

    /**
     * Dropbox answering each endpoint with a body or an exception, to the parameters of the stored file only.
     *
     * @param array<string, array<string, mixed>|Throwable> $answers
     */
    private function answering(array $answers): Dropbox
    {
        $dropbox = $this->createStub(Dropbox::class);
        $dropbox->method('postToAPI')->willReturnCallback(function (string $endpoint, array $params) use ($answers): DropboxResponse {
            $this->assertSame(self::PARAMS[$endpoint], $params);
            $answer = $answers[$endpoint];
            if ($answer instanceof Throwable) {
                throw $answer;
            }
            $response = $this->createStub(DropboxResponse::class);
            $response->method('getDecodedBody')->willReturn($answer);

            return $response;
        });

        return $dropbox;
    }
}
