<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Validation;

use App\Application\Validation\NameRule;
use App\Application\Validation\ResizeRequest;
use App\Domain\Enums\ImageFormat;
use App\Domain\Enums\StorageType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NameRuleTest extends TestCase
{
    public function testUsesTheRequestedNameWithTheExtensionOfTheFormat(): void
    {
        $this->assertSame('thumbnail.webp', $this->outputFilename('photo.webp', ImageFormat::Webp, 'thumbnail'));
    }

    public function testTheJpegExtensionIsAlwaysJpg(): void
    {
        $this->assertSame('thumbnail.jpg', $this->outputFilename('photo.jpeg', ImageFormat::Jpeg, 'thumbnail'));
    }

    public function testWithoutARequestedNameGeneratesOneFromTheSourceName(): void
    {
        $this->assertMatchesRegularExpression(
            '/^resized_photo_[a-z0-9]{13}\.png$/',
            $this->outputFilename('photo.png', ImageFormat::Png, null),
        );
    }

    public function testTheGeneratedNameKeepsOnlySafeCharactersOfTheSourceName(): void
    {
        $this->assertMatchesRegularExpression(
            '/^resized_my_photo__1__[a-z0-9]{13}\.jpg$/',
            $this->outputFilename('../my photo (1).jpg', ImageFormat::Jpeg, null),
        );
    }

    public function testASourceWithAnEmptyBaseNameFallsBackToImage(): void
    {
        $this->assertMatchesRegularExpression(
            '/^resized_image_[a-z0-9]{13}\.jpg$/',
            $this->outputFilename('.jpg', ImageFormat::Jpeg, null),
        );
    }

    public function testAnEmptyNameBecomesImage(): void
    {
        $this->assertSame('image', (new NameRule())->safeVersionOf(''));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function candidatesForInputImages(): iterable
    {
        yield 'JPEG' => ['photo.jpg', true];
        yield 'JPEG with its long extension' => ['photo.jpeg', true];
        yield 'PNG with digits, - and _' => ['photo_2-b.png', true];
        yield 'WebP' => ['photo.webp', true];
        yield 'longest base name' => [str_repeat('a', 100) . '.jpg', true];
        yield 'empty base name' => ['.jpg', false];
        yield 'too long base name' => [str_repeat('a', 101) . '.jpg', false];
        yield 'path' => ['../photo.jpg', false];
        yield 'space' => ['my photo.jpg', false];
        yield 'hidden file' => ['.0123-hidden.jpg', false];
        yield 'unsupported type' => ['photo.gif', false];
        yield 'no extension' => ['photo', false];
    }

    #[DataProvider('candidatesForInputImages')]
    public function testAcceptsOnlyPlainInputImages(string $name, bool $accepted): void
    {
        $this->assertSame($accepted, (new NameRule())->isInputImage($name));
    }

    private function outputFilename(string $sourceName, ImageFormat $format, ?string $outputFilename): string
    {
        $request = new ResizeRequest('/tmp/source', $sourceName, $format, 60, 40, StorageType::Local, $outputFilename);

        return (new NameRule())->outputFilenameFor($request);
    }
}
