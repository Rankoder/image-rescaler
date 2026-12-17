<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Image;

use App\Domain\ValueObjects\ImageInfo;
use App\Infrastructure\Adapters\Image\LocalImageInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AppTestCase;
use Tests\Support\SharedData;
use Tests\Support\TestFiles;

final class LocalImageInspectorTest extends AppTestCase
{
    /**
     * @return iterable<string, array{string, string, ?ImageInfo}>
     */
    public static function inspections(): iterable
    {
        $jpeg = new ImageInfo('image/jpeg', 30, 20);
        $upright = new ImageInfo('image/jpeg', 20, 30);

        yield 'JPEG named .png' => ['image.png', TestFiles::image('jpeg', 30, 20), $jpeg];
        yield 'PNG named .jpg' => ['image.jpg', TestFiles::image('png', 30, 20), new ImageInfo('image/png', 30, 20)];
        yield 'WebP without an extension' => ['image', TestFiles::image('webp', 30, 20), new ImageInfo('image/webp', 30, 20)];
        yield 'JPEG orientation 5' => ['image.jpg', TestFiles::rotatedJpeg(30, 20, 5), $upright];
        yield 'JPEG orientation 6' => ['image.jpg', TestFiles::rotatedJpeg(30, 20, 6), $upright];
        yield 'JPEG orientation 7' => ['image.jpg', TestFiles::rotatedJpeg(30, 20, 7), $upright];
        yield 'JPEG orientation 8' => ['image.jpg', TestFiles::rotatedJpeg(30, 20, 8), $upright];
        yield 'JPEG ASCII orientation 6' => ['image.jpg', TestFiles::rotatedJpeg(30, 20, '6'), $upright];
        yield 'JPEG orientation 1' => ['image.jpg', TestFiles::rotatedJpeg(30, 20, 1), $jpeg];
        yield 'JPEG with GPS EXIF only' => ['image.jpg', TestFiles::withMetadata('jpeg', 30, 20), $jpeg];
        yield 'WebP with EXIF' => ['image.webp', TestFiles::withMetadata('webp', 30, 20), new ImageInfo('image/webp', 30, 20)];
        yield 'PHP named .jpg' => ['shell.jpg', '<?php echo 1;', null];
        yield 'empty file' => ['empty.jpg', '', null];
    }

    #[DataProvider('inspections')]
    public function testReadsTypeAndDimensionsFromTheContentAfterTheJpegOrientation(string $name, string $content, ?ImageInfo $expected): void
    {
        $this->assertEquals($expected, (new LocalImageInspector())->inspect($this->files->add($name, $content)));
    }

    public function testADirectoryIsNotAnImage(): void
    {
        $this->assertNull((new LocalImageInspector())->inspect($this->files->directory()));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function decodings(): iterable
    {
        yield 'a valid image decodes' => ['image.webp', TestFiles::image('webp', 30, 20), true];
        foreach (SharedData::undecodableImages() as $label => [$name, $content]) {
            yield $label => [$name, $content, false];
        }
    }

    #[DataProvider('decodings')]
    public function testOnlyAnImageGdCanDecodeIsDecodable(string $name, string $content, bool $decodes): void
    {
        $path = $this->files->add($name, $content);

        $this->assertNotNull((new LocalImageInspector())->inspect($path));
        $this->assertSame($decodes, (new LocalImageInspector())->decodes($path));
    }

    public function testAMissingFileCannotBeMeasured(): void
    {
        $this->expectException(RuntimeException::class);

        (new LocalImageInspector())->sizeInBytes($this->files->directory() . '/missing');
    }

    public function testAnUnreadableFileIsAFailureNotAWarning(): void
    {
        $path = $this->files->add('locked.jpg', TestFiles::image('jpeg', 30, 20));
        chmod($path, 0o000);

        $this->expectException(RuntimeException::class);

        TestFiles::asUnprivileged(fn() => (new LocalImageInspector())->inspect($path));
    }
}
