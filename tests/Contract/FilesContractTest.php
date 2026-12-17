<?php

declare(strict_types=1);

namespace Tests\Contract;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppTestCase;
use Tests\Support\HttpTestHelpers;
use Tests\Support\TestFiles;

final class FilesContractTest extends AppTestCase
{
    use HttpTestHelpers;

    /**
     * @return iterable<string, array{'jpeg'|'png'|'webp', string, string}>
     */
    public static function servedImages(): iterable
    {
        yield 'JPEG' => ['jpeg', 'served.jpg', 'image/jpeg'];
        yield 'PNG' => ['png', 'served.png', 'image/png'];
        yield 'WebP' => ['webp', 'served.webp', 'image/webp'];
        yield 'a name with a dash' => ['jpeg', 'thumb-v1.jpg', 'image/jpeg'];
        yield 'a name of 200 characters' => ['jpeg', str_repeat('a', 200) . '.jpg', 'image/jpeg'];
    }

    /**
     * @param 'jpeg'|'png'|'webp' $type
     */
    #[DataProvider('servedImages')]
    public function testServesEachFormatWithItsHeaders(string $type, string $name, string $mimeType): void
    {
        $stored = $this->files->add('storage/' . $name, TestFiles::image($type, 60, 40));

        $response = $this->handle(self::request('GET', '/files/' . $name));

        $this->assertMatchesContract('get', '/files/{name}', $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($mimeType, $this->header($response, 'Content-Type'));
        $this->assertSame('nosniff', $this->header($response, 'X-Content-Type-Options'));
        $this->assertSame('max-age=86400, public', $this->header($response, 'Cache-Control'));
        $this->assertStringEqualsFile($stored, $this->body($response));
    }

    /**
     * @return iterable<string, array{string, int, string, int<0, max>}> the Range header and the Content-Range, where %d is the size of the image, and the length of the body
     */
    public static function ranges(): iterable
    {
        yield 'a part of the image' => ['bytes=0-9', 206, 'bytes 0-9/%d', 10];
        yield 'a range beyond the image' => ['bytes=%d-', 416, 'bytes */%d', 0];
    }

    /**
     * @param int<0, max> $bodyLength
     */
    #[DataProvider('ranges')]
    public function testARangeIsServedOrNotSatisfiable(string $range, int $status, string $contentRange, int $bodyLength): void
    {
        $stored = $this->files->add('storage/part.jpg', TestFiles::image('jpeg', 60, 40));
        $request = self::request('GET', '/files/part.jpg');
        $request->headers->set('Range', sprintf($range, filesize($stored)));

        $response = $this->handle($request);

        $this->assertMatchesContract('get', '/files/{name}', $response);
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(sprintf($contentRange, filesize($stored)), $this->header($response, 'Content-Range'));
        $this->assertSame((string) file_get_contents($stored, length: $bodyLength), $this->body($response));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesWithoutAFile(): iterable
    {
        yield 'missing file' => ['missing.jpg'];
        yield 'parent directory' => ['../README.md'];
        yield 'encoded traversal' => ['..%2F..%2Fetc%2Fpasswd'];
        yield 'dotenv' => ['.env'];
        yield 'null byte' => ['thumb.jpg%00.png'];
    }

    #[DataProvider('namesWithoutAFile')]
    public function testANameWithoutAStoredFileIsNotFound(string $name): void
    {
        $response = $this->handle(self::request('GET', '/files/' . $name));

        $this->assertErrors(404, [[null, 'not_found']], 'get', '/files/{name}', $response);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedNames(): iterable
    {
        yield 'a newline at the end' => ["thumb.jpg\n"];
        yield 'over 200 characters' => [str_repeat('a', 201) . '.jpg'];
        yield 'other extension' => ['notes.txt'];
        yield 'partial file' => ['.0123456789abcdef-thumb_v1.jpg'];
    }

    #[DataProvider('refusedNames')]
    public function testAStoredImageUnderANameTheRulesRefuseIsNotFound(string $name): void
    {
        $this->files->add('storage/' . $name, TestFiles::image('jpeg', 60, 40));

        $response = $this->handle(self::request('GET', '/files/' . rawurlencode($name)));

        $this->assertErrors(404, [[null, 'not_found']], 'get', '/files/{name}', $response);
    }

    public function testAnUnreadableStoredFileIsAServerErrorThatLeaksNoPath(): void
    {
        chmod($this->files->add('storage/locked.jpg', TestFiles::image('jpeg', 60, 40)), 0o000);

        $response = TestFiles::asUnprivileged(fn() => $this->handle(self::request('GET', '/files/locked.jpg')));

        $this->assertErrors(500, [[null, 'server_error']], 'get', '/files/{name}', $response);
        $this->assertStringNotContainsString($this->files->directory(), $this->body($response));
        $this->assertStringNotContainsString('Warning', $this->body($response));
    }
}
