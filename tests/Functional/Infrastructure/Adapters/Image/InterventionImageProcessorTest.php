<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Image;

use App\Domain\Enums\ImageFormat;
use App\Infrastructure\Adapters\Image\InterventionImageProcessor;
use GdImage;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\ImageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppTestCase;
use Tests\Support\TestFiles;

final class InterventionImageProcessorTest extends AppTestCase
{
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
        $size = getimagesize($this->processor()->cover($this->files->add('source.png', TestFiles::image('png', 150, 100)), 40, 60, $format));

        $this->assertNotFalse($size);
        $this->assertSame([40, 60, $imageType], [$size[0], $size[1], $size[2]]);
    }

    public function testCoverCutsTheOverflowEvenlyFromBothSides(): void
    {
        // 300 × 100, left half red, right half blue; scaled to 120 × 40, then 40 px cut from each side
        $image = imagecreatefrompng($this->processor()->cover($this->files->add('source.png', TestFiles::image('png', 300, 100)), 40, 40, ImageFormat::Png));
        $this->assertNotFalse($image);

        $this->assertSame([255, 0, 0], $this->rgb($image, 5, 20));
        $this->assertSame([0, 0, 255], $this->rgb($image, 34, 20));
    }

    public function testEveryCallWritesItsOwnTemporaryFile(): void
    {
        $source = $this->files->add('source.png', TestFiles::image('png', 100, 100));

        $first = $this->processor()->cover($source, 40, 40, ImageFormat::Png);
        $second = $this->processor()->cover($source, 40, 40, ImageFormat::Png);

        $this->assertNotSame($first, $second);
        $this->assertStringEndsWith('.png', $first);
        $this->assertFileExists($first);
        $this->assertFileExists($second);
    }

    /**
     * @return iterable<string, array{'jpeg'|'png'|'webp', ImageFormat, list<string>}>
     */
    public static function metadataSources(): iterable
    {
        yield 'JPEG with EXIF and GPS' => ['jpeg', ImageFormat::Jpeg, ["Exif\x00\x00", 'GPSLatitude']];
        yield 'PNG with a text chunk' => ['png', ImageFormat::Png, ['tEXt', 'GPSLatitude']];
        yield 'WebP with EXIF' => ['webp', ImageFormat::Webp, ['EXIF', 'GPSLatitude']];
    }

    /**
     * @param 'jpeg'|'png'|'webp' $type
     * @param list<string> $markers metadata the source carries and the re-encoded file must not
     */
    #[DataProvider('metadataSources')]
    public function testReencodeDropsTheMetadataOfEachFormat(string $type, ImageFormat $format, array $markers): void
    {
        $source = TestFiles::withMetadata($type, 120, 80);
        foreach ($markers as $marker) {
            $this->assertStringContainsString($marker, $source);
        }

        $result = $this->processor()->reencode($this->files->add('source', $source), $format);

        $size = getimagesize($result);
        $this->assertNotFalse($size);
        $this->assertSame([120, 80, $format->value], [$size[0], $size[1], $size['mime']]);
        foreach ($markers as $marker) {
            $this->assertStringNotContainsString($marker, (string) file_get_contents($result));
        }
    }

    private function processor(): InterventionImageProcessor
    {
        return new InterventionImageProcessor(new ImageManager(new GdDriver()), $this->files->directory());
    }

    /**
     * @return array{int, int, int}
     */
    private function rgb(GdImage $image, int $x, int $y): array
    {
        $color = (int) imagecolorat($image, $x, $y);

        return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF];
    }
}
