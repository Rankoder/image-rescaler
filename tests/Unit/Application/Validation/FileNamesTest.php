<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Validation;

use App\Application\Validation\CheckedImage;
use App\Application\Validation\FileNames;
use App\Application\Validation\ResizeRequest;
use App\Application\Validation\SourceFile;
use App\Domain\Enums\ImageFormat;
use App\Domain\Enums\StorageType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class FileNamesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string, string}>
     */
    public static function outputNames(): iterable
    {
        yield 'chosen name of a JPEG ends with jpg' => ['photo.jpeg', 'thumbnail', '/^thumbnail\.jpg$/'];
        yield 'generated without a base name falls back to image' => ['.jpg', null, '/^resized_image_\w+\.jpg$/'];
        yield 'generated from a Polish source name' => ['żółw.jpg', null, '/^resized_zolw_\w+\.jpg$/'];
    }

    #[DataProvider('outputNames')]
    public function testTheOutputNameIsChosenOrGeneratedFromTheSource(string $sourceName, ?string $chosen, string $pattern): void
    {
        $request = new ResizeRequest('/tmp/source', $sourceName, ImageFormat::Jpeg, 60, 40, StorageType::Local, $chosen);

        $this->assertMatchesRegularExpression($pattern, $this->names()->outputFilenameFor($request));
    }

    /**
     * @return iterable<string, array{string, ?string, string}>
     */
    public static function inputNames(): iterable
    {
        yield 'chosen name with the canonical extension' => ['photo.jpeg', 'holiday', 'holiday.jpg'];
        yield 'safe name is kept' => ['photo-1_a.jpg', null, 'photo-1_a.jpg'];
        yield 'path and extension dropped' => ['../photo.jpeg', null, 'photo.jpg'];
        yield 'Polish letters' => ['żółw.jpg', null, 'zolw.jpg'];
        yield 'every Polish letter' => ['ąćęłńóśźż ĄĆĘŁŃÓŚŹŻ.jpg', null, 'acelnoszz_ACELNOSZZ.jpg'];
        yield 'other multibyte letter' => ['café.jpg', null, 'caf_.jpg'];
        yield 'emoji' => ['a😀b.jpg', null, 'a_b.jpg'];
        yield 'not UTF-8' => ["a\xFFb.jpg", null, 'a_b.jpg'];
        yield 'nothing left' => ['.jpg', null, 'image.jpg'];
    }

    #[DataProvider('inputNames')]
    public function testTheInputNameIsChosenOrASafeVersionOfTheFilesOwn(string $fileName, ?string $chosen, string $expected): void
    {
        $image = new CheckedImage(SourceFile::at('/tmp/upload', $fileName), ImageFormat::Jpeg);

        $this->assertSame($expected, $this->names()->inputFilenameFor($image, $chosen));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function inputImageNames(): iterable
    {
        yield 'JPEG' => ['photo.jpg', true];
        yield 'WebP with a dash and an underscore' => ['a-b_1.webp', true];
        yield 'longest allowed name' => [str_repeat('a', 100) . '.jpg', true];
        yield 'hidden file' => ['.hidden.jpg', false];
        yield 'space in the name' => ['a b.jpg', true];
        yield 'upper-case extension' => ['photo.JPG', true];
        yield 'mixed-case extension' => ['Photo.JpEg', true];
        yield 'leading space' => [' photo.jpg', false];
        yield 'tab in the name' => ["a\tb.jpg", false];
        yield 'newline in the name' => ["a\nb.jpg", false];
        yield 'partial copy' => ['.0123456789abcdef-photo.jpg', false];
        yield 'backslash' => ['sub\\x.jpg', false];
        yield 'upper-case other extension' => ['x.TXT', false];
        yield 'subdirectory' => ['sub/x.jpg', false];
        yield 'parent directory' => ['../x.jpg', false];
        yield 'absolute path' => ['/etc/passwd', false];
        yield 'other extension' => ['x.txt', false];
        yield 'one character over the limit' => [str_repeat('a', 101) . '.jpg', false];
    }

    #[DataProvider('inputImageNames')]
    public function testOnlyPlainImageNamesAreInputImages(string $name, bool $isInputImage): void
    {
        $this->assertSame($isInputImage, $this->names()->isInputImage($name));
    }

    private function names(): FileNames
    {
        return new FileNames(Validation::createValidator());
    }
}
