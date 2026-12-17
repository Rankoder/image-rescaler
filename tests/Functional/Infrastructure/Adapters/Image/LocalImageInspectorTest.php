<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Image;

use App\Domain\ValueObjects\ImageInfo;
use App\Infrastructure\Adapters\Image\LocalImageInspector;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\AsUnprivilegedUser;
use Tests\Support\TestFiles;
use Tests\Support\UndecodableImageData;

final class LocalImageInspectorTest extends TestCase
{
    private TestFiles $files;
    private LocalImageInspector $inspector;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->inspector = new LocalImageInspector();
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    /**
     * @return iterable<string, array{Closure(TestFiles): string, ?ImageInfo}>
     */
    public static function inspections(): iterable
    {
        yield 'JPEG named .png' => [static fn(TestFiles $f): string => $f->jpeg(30, 20, 'image.png'), new ImageInfo('image/jpeg', 30, 20)];
        yield 'PNG named .jpg' => [static fn(TestFiles $f): string => $f->png(30, 20, 'image.jpg'), new ImageInfo('image/png', 30, 20)];
        yield 'WebP without an extension' => [static fn(TestFiles $f): string => $f->webp(30, 20, 'image'), new ImageInfo('image/webp', 30, 20)];
        yield 'JPEG orientation 5' => [static fn(TestFiles $f): string => $f->jpegWithOrientation(30, 20, 5), new ImageInfo('image/jpeg', 20, 30)];
        yield 'JPEG orientation 6' => [static fn(TestFiles $f): string => $f->jpegWithOrientation(30, 20, 6), new ImageInfo('image/jpeg', 20, 30)];
        yield 'JPEG orientation 7' => [static fn(TestFiles $f): string => $f->jpegWithOrientation(30, 20, 7), new ImageInfo('image/jpeg', 20, 30)];
        yield 'JPEG orientation 8' => [static fn(TestFiles $f): string => $f->jpegWithOrientation(30, 20, 8), new ImageInfo('image/jpeg', 20, 30)];
        yield 'JPEG ASCII orientation 6' => [static fn(TestFiles $f): string => $f->jpegWithOrientation(30, 20, '6'), new ImageInfo('image/jpeg', 20, 30)];
        yield 'JPEG orientation 1' => [static fn(TestFiles $f): string => $f->jpegWithOrientation(30, 20, 1), new ImageInfo('image/jpeg', 30, 20)];
        yield 'JPEG with GPS EXIF only' => [static fn(TestFiles $f): string => $f->jpegWithExif(30, 20), new ImageInfo('image/jpeg', 30, 20)];
        yield 'WebP with EXIF' => [static fn(TestFiles $f): string => $f->webpWithExif(30, 20), new ImageInfo('image/webp', 30, 20)];
        yield 'PHP named .jpg' => [static fn(TestFiles $f): string => $f->withContent('<?php echo 1;', 'shell.jpg'), null];
        yield 'empty file' => [static fn(TestFiles $f): string => $f->withContent('', 'empty.jpg'), null];
        yield 'directory' => [static fn(TestFiles $f): string => $f->directory(), null];
    }

    /**
     * @param Closure(TestFiles): string $source
     */
    #[DataProvider('inspections')]
    public function testReadsTypeAndDimensionsFromTheContentAfterTheJpegOrientation(Closure $source, ?ImageInfo $expected): void
    {
        $this->assertEquals($expected, $this->inspector->inspect($source($this->files)));
    }

    public function testAValidImageDecodes(): void
    {
        $this->assertTrue($this->inspector->decodes($this->files->webp(30, 20)));
    }

    #[DataProviderExternal(UndecodableImageData::class, 'images')]
    public function testAnImageGdCannotDecodeIsNotDecodable(string $name, string $content): void
    {
        $path = $this->files->withContent($content, $name);

        $this->assertNotNull($this->inspector->inspect($path));
        $this->assertFalse($this->inspector->decodes($path));
    }

    public function testAMissingFileCannotBeMeasured(): void
    {
        $this->expectException(RuntimeException::class);

        $this->inspector->sizeInBytes($this->files->directory() . '/missing');
    }

    public function testAnUnreadableFileIsAFailureNotAWarning(): void
    {
        $path = $this->files->jpeg(30, 20, 'locked.jpg');
        chmod($path, 0o000);

        $this->expectException(RuntimeException::class);

        AsUnprivilegedUser::run(fn() => $this->inspector->inspect($path));
    }
}
