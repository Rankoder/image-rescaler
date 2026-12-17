<?php

declare(strict_types=1);

namespace Tests\Contract;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AsUnprivilegedUser;
use Tests\Support\HttpKernelTestCase;
use Tests\Support\TestFiles;

final class FilesContractTest extends HttpKernelTestCase
{
    use MatchesContract;

    protected function setUp(): void
    {
        parent::setUp();

        $stored = $this->files->jpeg(60, 40, 'storage/thumb_v1.jpg');
        $this->files->withContent('not served', 'storage/notes.txt');
        $this->files->withContent('not an image', 'storage/fake_v1.jpg');
        $this->files->withContent('partial', 'storage/.0123456789abcdef-thumb_v1.jpg');
        copy($stored, $this->input . '/photo.jpg');
        symlink($this->input . '/photo.jpg', $this->storage . '/linked_inside_v1.jpg');
    }

    /**
     * @return iterable<string, array{Closure(TestFiles): string, string, string}>
     */
    public static function servedFormats(): iterable
    {
        yield 'JPEG' => [static fn(TestFiles $files): string => $files->jpeg(60, 40, 'storage/served.jpg'), 'served.jpg', 'image/jpeg'];
        yield 'PNG' => [static fn(TestFiles $files): string => $files->png(60, 40, 'storage/served.png'), 'served.png', 'image/png'];
        yield 'WebP' => [static fn(TestFiles $files): string => $files->webp(60, 40, 'storage/served.webp'), 'served.webp', 'image/webp'];
    }

    /**
     * @param Closure(TestFiles): string $source
     */
    #[DataProvider('servedFormats')]
    public function testServesEachFormatWithItsHeaders(Closure $source, string $name, string $mimeType): void
    {
        $stored = $source($this->files);

        $response = $this->handle(self::request('GET', '/files/' . $name));

        $this->assertSame([200, $mimeType], [$response->getStatusCode(), $this->header($response, 'Content-Type')]);
        $this->assertSame('nosniff', $this->header($response, 'X-Content-Type-Options'));
        $this->assertSame('max-age=86400, public', $this->header($response, 'Cache-Control'));
        $this->assertStringEqualsFile($stored, $this->body($response));
        $this->assertMatchesContract('get', '/files/{name}', $response);
    }

    public function testAPartOfAStoredImageIsServedForARange(): void
    {
        $stored = $this->files->jpeg(60, 40, 'storage/part.jpg');
        $size = (int) filesize($stored);

        $request = self::request('GET', '/files/part.jpg');
        $request->headers->set('Range', 'bytes=0-9');

        $response = $this->handle($request);

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('bytes 0-9/' . $size, $this->header($response, 'Content-Range'));
        $this->assertSame((string) file_get_contents($stored, length: 10), $this->body($response));
        $this->assertMatchesContract('get', '/files/{name}', $response);
    }

    public function testARangeBeyondTheImageIsNotSatisfiable(): void
    {
        $stored = $this->files->jpeg(60, 40, 'storage/part.jpg');
        $size = (int) filesize($stored);

        $request = self::request('GET', '/files/part.jpg');
        $request->headers->set('Range', 'bytes=' . $size . '-');

        $response = $this->handle($request);

        $this->assertSame(416, $response->getStatusCode());
        $this->assertSame('bytes */' . $size, $this->header($response, 'Content-Range'));
        $this->assertSame('', $this->body($response));
        $this->assertMatchesContract('get', '/files/{name}', $response);
    }

    public function testAStoredNameWithANewlineAtItsEndIsNotFound(): void
    {
        $this->files->jpeg(60, 40, "storage/thumb.jpg\n");

        $response = $this->handle(self::request('GET', '/files/thumb.jpg%0A'));

        $this->assertErrors(404, [[null, 'not_found']], 'get', '/files/{name}', $response);
    }

    public function testServesAStoredImageAtTheMaximumNameLength(): void
    {
        $name = str_repeat('a', 200) . '.jpg';
        $stored = $this->files->jpeg(60, 40, 'storage/' . $name);

        $response = $this->handle(self::request('GET', '/files/' . $name));

        $this->assertSame([200, 'image/jpeg'], [$response->getStatusCode(), $this->header($response, 'Content-Type')]);
        $this->assertStringEqualsFile($stored, $this->body($response));
        $this->assertMatchesContract('get', '/files/{name}', $response);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesNotServed(): iterable
    {
        yield 'missing file' => ['missing.jpg'];
        yield 'parent directory' => ['../README.md'];
        yield 'encoded traversal' => ['..%2F..%2Fetc%2Fpasswd'];
        yield 'dotenv' => ['.env'];
        yield 'null byte' => ['thumb.jpg%00.png'];
        yield 'over 200 characters' => [str_repeat('a', 201) . '.jpg'];
        yield 'other extension' => ['notes.txt'];
        yield 'partial file' => ['.0123456789abcdef-thumb_v1.jpg'];
        yield 'symlink to an image in a subdirectory' => ['linked_inside_v1.jpg'];
        yield 'text named like a JPEG' => ['fake_v1.jpg'];
    }

    #[DataProvider('namesNotServed')]
    public function testAnythingElseIsNotFound(string $name): void
    {
        $response = $this->handle(self::request('GET', '/files/' . $name));

        $this->assertErrors(404, [[null, 'not_found']], 'get', '/files/{name}', $response);
    }

    public function testAnUnreadableStoredFileIsAServerErrorThatLeaksNoPath(): void
    {
        $locked = $this->files->jpeg(60, 40, 'storage/locked.jpg');
        chmod($locked, 0o000);

        $response = AsUnprivilegedUser::run(fn() => $this->handle(self::request('GET', '/files/locked.jpg')));

        $this->assertErrors(500, [[null, 'server_error']], 'get', '/files/{name}', $response);
        $this->assertStringNotContainsString($this->files->directory(), $this->body($response));
        $this->assertStringNotContainsString('Warning', $this->body($response));
    }
}
