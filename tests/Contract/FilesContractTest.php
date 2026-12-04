<?php

declare(strict_types=1);

namespace Tests\Contract;

use Closure;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AsUnprivilegedUser;
use Tests\Support\TestFiles;
use Tests\Support\Wiring;

final class FilesContractTest extends TestCase
{
    use MatchesContract;

    private TestFiles $files;
    private Wiring $wiring;
    private string $stored;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->wiring = Wiring::forDirectory($this->files->directory());
        $this->stored = $this->files->jpeg(60, 40, 'storage/thumb_v1.jpg');
        $this->files->withContent('not served', 'storage/notes.txt');
        $this->files->withContent('not an image', 'storage/fake_v1.jpg');
        $this->files->withContent('partial', 'storage/.0123456789abcdef-thumb_v1.jpg');
        copy($this->stored, $this->files->directory() . '/storage/input/photo.jpg');
        symlink($this->files->directory() . '/storage/input/photo.jpg', $this->files->directory() . '/storage/linked_inside_v1.jpg');
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testServesAStoredImageWithItsType(): void
    {
        $response = $this->wiring->httpKernel()->handle(new ServerRequest('GET', '/files/thumb_v1.jpg'));

        $this->assertSame([200, 'image/jpeg'], [$response->getStatusCode(), $response->getHeaderLine('Content-Type')]);
        $this->assertStringEqualsFile($this->stored, (string) $response->getBody());
        $this->assertMatchesContract('get', '/files/{name}', $response);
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

        $response = $this->wiring->httpKernel()->handle(new ServerRequest('GET', '/files/' . $name));

        $this->assertSame([200, $mimeType], [$response->getStatusCode(), $response->getHeaderLine('Content-Type')]);
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('public, max-age=86400', $response->getHeaderLine('Cache-Control'));
        $this->assertStringEqualsFile($stored, (string) $response->getBody());
        $this->assertMatchesContract('get', '/files/{name}', $response);
    }

    public function testServesAStoredImageAtTheMaximumNameLength(): void
    {
        $name = str_repeat('a', 200) . '.jpg';
        $stored = $this->files->jpeg(60, 40, 'storage/' . $name);

        $response = $this->wiring->httpKernel()->handle(new ServerRequest('GET', '/files/' . $name));

        $this->assertSame([200, 'image/jpeg'], [$response->getStatusCode(), $response->getHeaderLine('Content-Type')]);
        $this->assertStringEqualsFile($stored, (string) $response->getBody());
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
        yield 'raw trailing newline' => ["thumb_v1.jpg\n"];
        yield 'over 200 characters' => [str_repeat('a', 201) . '.jpg'];
        yield 'other extension' => ['notes.txt'];
        yield 'partial file' => ['.0123456789abcdef-thumb_v1.jpg'];
        yield 'symlink to an image in a subdirectory' => ['linked_inside_v1.jpg'];
        yield 'text named like a JPEG' => ['fake_v1.jpg'];
    }

    #[DataProvider('namesNotServed')]
    public function testAnythingElseIsNotFound(string $name): void
    {
        $response = $this->wiring->httpKernel()->handle(new ServerRequest('GET', '/files/' . $name));

        $this->assertErrors(404, [[null, 'not_found']], 'get', '/files/{name}', $response);
    }

    public function testAnUnreadableStoredFileIsAServerErrorThatLeaksNoPath(): void
    {
        $locked = $this->files->jpeg(60, 40, 'storage/locked.jpg');
        chmod($locked, 0o000);

        $response = AsUnprivilegedUser::run(fn() => $this->wiring->httpKernel()->handle(new ServerRequest('GET', '/files/locked.jpg')));

        $this->assertErrors(500, [[null, 'server_error']], 'get', '/files/{name}', $response);
        $this->assertStringNotContainsString($this->files->directory(), (string) $response->getBody());
        $this->assertStringNotContainsString('Warning', (string) $response->getBody());
    }
}
