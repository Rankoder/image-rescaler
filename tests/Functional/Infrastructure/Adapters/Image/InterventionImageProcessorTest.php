<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Image;

use App\Domain\Enums\ImageFormat;
use App\Infrastructure\Adapters\Image\InterventionImageProcessor;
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
     * @return iterable<string, array{ImageFormat, int}>
     */
    public static function formats(): iterable
    {
        yield 'JPEG' => [ImageFormat::Jpeg, IMAGETYPE_JPEG];
        yield 'PNG' => [ImageFormat::Png, IMAGETYPE_PNG];
        yield 'WebP' => [ImageFormat::Webp, IMAGETYPE_WEBP];
    }

    #[DataProvider('formats')]
    public function testCoverFillsTheFrameExactlyInTheRequestedFormat(ImageFormat $format, int $imageType): void
    {
        $source = match ($format) {
            ImageFormat::Jpeg => $this->files->jpeg(150, 100),
            ImageFormat::Png => $this->files->png(150, 100),
            ImageFormat::Webp => $this->files->webp(150, 100),
        };

        $size = getimagesize($this->processor->cover($source, 40, 60, $format));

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

    public function testReencodeDropsExifAndGpsMetadataFromJpeg(): void
    {
        $source = $this->files->jpegWithExif(120, 80);
        $this->assertStringContainsString("Exif\x00\x00", (string) file_get_contents($source));
        $this->assertStringContainsString('GPSLatitude', (string) file_get_contents($source));

        $result = $this->processor->reencode($source, ImageFormat::Jpeg);

        $size = getimagesize($result);
        $this->assertNotFalse($size);
        $this->assertSame(120, $size[0]);
        $this->assertSame(80, $size[1]);
        $this->assertSame('image/jpeg', $size['mime']);
        $bytes = (string) file_get_contents($result);
        $this->assertStringNotContainsString("Exif\x00\x00", $bytes);
        $this->assertStringNotContainsString('GPSLatitude', $bytes);
    }

    public function testReencodePreservesPngAndWebpFormats(): void
    {
        $png = $this->processor->reencode($this->files->png(60, 40), ImageFormat::Png);
        $webp = $this->processor->reencode($this->files->webp(60, 40), ImageFormat::Webp);

        $pngInfo = getimagesize($png);
        $webpInfo = getimagesize($webp);
        $this->assertNotFalse($pngInfo);
        $this->assertNotFalse($webpInfo);
        $this->assertSame('image/png', $pngInfo['mime']);
        $this->assertSame('image/webp', $webpInfo['mime']);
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
