<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Image;

use App\Domain\Enums\ImageFormat;
use App\Infrastructure\Adapters\Image\InterventionImageProcessor;
use Closure;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestFiles;

final class InterventionImageProcessorTest extends TestCase
{
    private TestFiles $files;
    private InterventionImageProcessor $processor;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->processor = new InterventionImageProcessor(new ImageManager(new GdDriver()), $this->files->directory());
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    /**
     * @return iterable<string, array{ImageFormat, int, Closure(TestFiles): string}>
     */
    public static function formats(): iterable
    {
        yield 'JPEG' => [ImageFormat::Jpeg, IMAGETYPE_JPEG, static fn(TestFiles $files): string => $files->jpeg(150, 100)];
        yield 'PNG' => [ImageFormat::Png, IMAGETYPE_PNG, static fn(TestFiles $files): string => $files->png(150, 100)];
        yield 'WebP' => [ImageFormat::Webp, IMAGETYPE_WEBP, static fn(TestFiles $files): string => $files->webp(150, 100)];
    }

    /**
     * @param Closure(TestFiles): string $source
     */
    #[DataProvider('formats')]
    public function testCoverFillsTheFrameExactlyInTheRequestedFormat(ImageFormat $format, int $imageType, Closure $source): void
    {
        $size = getimagesize($this->processor->cover($source($this->files), 40, 60, $format));

        $this->assertNotFalse($size);
        $this->assertSame([40, 60, $imageType], [$size[0], $size[1], $size[2]]);
    }

    public function testCoverCutsTheOverflowEvenlyFromBothSides(): void
    {
        // 300 × 100, left half red, right half blue; scaled to 120 × 40, then 40 px cut from each side
        $image = imagecreatefrompng($this->processor->cover($this->files->png(300, 100), 40, 40, ImageFormat::Png));
        $this->assertNotFalse($image);

        $this->assertSame([255, 0, 0], $this->rgb($image, 5, 20));
        $this->assertSame([0, 0, 255], $this->rgb($image, 34, 20));
    }

    public function testEveryCallWritesItsOwnTemporaryFile(): void
    {
        $source = $this->files->png(100, 100);

        $first = $this->processor->cover($source, 40, 40, ImageFormat::Png);
        $second = $this->processor->cover($source, 40, 40, ImageFormat::Png);

        $this->assertNotSame($first, $second);
        $this->assertStringEndsWith('.png', $first);
        $this->assertFileExists($first);
        $this->assertFileExists($second);
    }

    /**
     * @return iterable<string, array{Closure(TestFiles): string, ImageFormat, string, list<string>}>
     */
    public static function metadataSources(): iterable
    {
        yield 'JPEG with EXIF and GPS' => [
            static fn(TestFiles $files): string => $files->jpegWithExif(120, 80),
            ImageFormat::Jpeg,
            'image/jpeg',
            ["Exif\x00\x00", 'GPSLatitude'],
        ];
        yield 'PNG with a text chunk' => [
            static fn(TestFiles $files): string => $files->pngWithText(120, 80),
            ImageFormat::Png,
            'image/png',
            ['tEXt', 'GPSLatitude'],
        ];
        yield 'WebP with EXIF' => [
            static fn(TestFiles $files): string => $files->webpWithExif(120, 80),
            ImageFormat::Webp,
            'image/webp',
            ['EXIF', 'GPSLatitude'],
        ];
    }

    /**
     * @param Closure(TestFiles): string $source
     * @param list<string> $markers metadata the source carries and the re-encoded file must not
     */
    #[DataProvider('metadataSources')]
    public function testReencodeDropsTheMetadataOfEachFormat(Closure $source, ImageFormat $format, string $mimeType, array $markers): void
    {
        $path = $source($this->files);
        foreach ($markers as $marker) {
            $this->assertStringContainsString($marker, (string) file_get_contents($path));
        }

        $result = $this->processor->reencode($path, $format);

        $size = getimagesize($result);
        $this->assertNotFalse($size);
        $this->assertSame([120, 80, $mimeType], [$size[0], $size[1], $size['mime']]);
        $bytes = (string) file_get_contents($result);
        foreach ($markers as $marker) {
            $this->assertStringNotContainsString($marker, $bytes);
        }
    }

    /**
     * @return array{int, int, int}
     */
    private function rgb(\GdImage $image, int $x, int $y): array
    {
        $color = (int) imagecolorat($image, $x, $y);

        return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF];
    }
}
