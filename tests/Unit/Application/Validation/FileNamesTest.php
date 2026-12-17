<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Validation;

use App\Application\Validation\FileNames;
use App\Application\Validation\ResizeRequest;
use App\Domain\Enums\ImageFormat;
use App\Domain\Enums\StorageType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class FileNamesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ImageFormat, ?string, string}>
     */
    public static function outputNames(): iterable
    {
        yield 'chosen name of a JPEG ends with jpg' => ['photo.jpeg', ImageFormat::Jpeg, 'thumbnail', '/^thumbnail\.jpg$/'];
        yield 'generated without a base name falls back to image' => ['.jpg', ImageFormat::Jpeg, null, '/^resized_image_\w+\.jpg$/'];
        yield 'generated from a Polish source name' => ['żółw.jpg', ImageFormat::Jpeg, null, '/^resized_zolw_\w+\.jpg$/'];
    }

    #[DataProvider('outputNames')]
    public function testTheOutputNameIsChosenOrGeneratedFromTheSource(string $sourceName, ImageFormat $format, ?string $chosen, string $pattern): void
    {
        $request = new ResizeRequest('/tmp/source', $sourceName, $format, 60, 40, StorageType::Local, $chosen);

        $this->assertMatchesRegularExpression($pattern, (new FileNames(Validation::createValidator()))->outputFilenameFor($request));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function looseNames(): iterable
    {
        yield 'safe name is kept' => ['photo-1_a', 'photo-1_a'];
        yield 'Polish letters' => ['żółw', 'zolw'];
        yield 'every Polish letter' => ['ąćęłńóśźż ĄĆĘŁŃÓŚŹŻ', 'acelnoszz_ACELNOSZZ'];
        yield 'other multibyte letter' => ['café', 'caf_'];
        yield 'emoji' => ['a😀b', 'a_b'];
        yield 'not UTF-8' => ["a\xFFb", 'a_b'];
        yield 'nothing left' => ['', 'image'];
    }

    #[DataProvider('looseNames')]
    public function testALooseNameIsMadeSafePerCharacter(string $name, string $expected): void
    {
        $this->assertSame($expected, (new FileNames(Validation::createValidator()))->safeVersionOf($name));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function names(): iterable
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

    #[DataProvider('names')]
    public function testOnlyPlainImageNamesAreInputImages(string $name, bool $isInputImage): void
    {
        $this->assertSame($isInputImage, (new FileNames(Validation::createValidator()))->isInputImage($name));
    }
}
