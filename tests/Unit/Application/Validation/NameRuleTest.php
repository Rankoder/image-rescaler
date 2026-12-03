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
    /**
     * @return iterable<string, array{string, ImageFormat, ?string, string}>
     */
    public static function outputNames(): iterable
    {
        yield 'chosen name with the extension of its format' => ['photo.webp', ImageFormat::Webp, 'thumbnail', '/^thumbnail\.webp$/'];
        yield 'chosen name of a JPEG ends with jpg' => ['photo.jpeg', ImageFormat::Jpeg, 'thumbnail', '/^thumbnail\.jpg$/'];
        yield 'generated from the source name' => ['photo.png', ImageFormat::Png, null, '/^resized_photo_[a-z0-9]{13}\.png$/'];
        yield 'generated keeps only safe characters' => ['../my photo (1).jpg', ImageFormat::Jpeg, null, '/^resized_my_photo__1__[a-z0-9]{13}\.jpg$/'];
        yield 'generated without a base name falls back to image' => ['.jpg', ImageFormat::Jpeg, null, '/^resized_image_[a-z0-9]{13}\.jpg$/'];
    }

    #[DataProvider('outputNames')]
    public function testTheOutputNameIsChosenOrGeneratedFromTheSource(string $sourceName, ImageFormat $format, ?string $chosen, string $pattern): void
    {
        $request = new ResizeRequest('/tmp/source', $sourceName, $format, 60, 40, StorageType::Local, $chosen);

        $this->assertMatchesRegularExpression($pattern, (new NameRule())->outputFilenameFor($request));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function plainNames(): iterable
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

    #[DataProvider('plainNames')]
    public function testOnlyAPlainNameOfAnImageIsAnInputImage(string $name, bool $accepted): void
    {
        $this->assertSame($accepted, (new NameRule())->isInputImage($name));
    }
}
