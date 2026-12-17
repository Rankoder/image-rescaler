<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Validation;

use App\Application\Validation\ErrorCode;
use App\Application\Validation\Field;
use App\Application\Validation\FileNames;
use App\Application\Validation\ImageFileRules;
use App\Application\Validation\ResizeInput;
use App\Application\Validation\ResizeRequest;
use App\Application\Validation\ResizeRequestValidator;
use App\Application\Validation\SourceFile;
use App\Domain\Enums\ImageFormat;
use App\Domain\Enums\StorageType;
use App\Domain\ValueObjects\ImageInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Tests\Support\AssertsValidationFailure;
use Tests\Support\FakeImageInspector;
use Tests\Support\InMemoryImageLibrary;

final class ResizeRequestValidatorTest extends TestCase
{
    use AssertsValidationFailure;

    private const array LIBRARY = ['portrait.png' => '/data/input/portrait.png', 'tiny.png' => '/data/input/tiny.png'];

    /**
     * @return iterable<string, array{FakeImageInspector, ResizeInput, ResizeRequest}>
     */
    public static function validInputs(): iterable
    {
        yield 'every field given' => [
            self::inspector('image/png'),
            new ResizeInput(self::upload('photo.png'), '60', '40', 's3', 'thumbnail'),
            new ResizeRequest('/tmp/upload', 'photo.png', ImageFormat::Png, 60, 40, StorageType::S3, 'thumbnail'),
        ];
        yield 'empty service and output name are optional' => [
            self::inspector('image/jpeg'),
            new ResizeInput(self::upload('photo.jpeg'), '60', '40', '', ''),
            new ResizeRequest('/tmp/upload', 'photo.jpeg', ImageFormat::Jpeg, 60, 40, StorageType::Local, null),
        ];
        yield 'the limits themselves' => [
            new FakeImageInspector(5 * 1024 * 1024, new ImageInfo('image/webp', 5000, 5000)),
            new ResizeInput(self::upload('photo.webp'), '5000', '40', null, str_repeat('a', 100)),
            new ResizeRequest('/tmp/upload', 'photo.webp', ImageFormat::Webp, 5000, 40, StorageType::Local, str_repeat('a', 100)),
        ];
        yield 'image from the input directory' => [
            self::inspector('image/png'),
            new ResizeInput(null, '60', '40', image: 'portrait.png'),
            new ResizeRequest('/data/input/portrait.png', 'portrait.png', ImageFormat::Png, 60, 40, StorageType::Local, null),
        ];
    }

    #[DataProvider('validInputs')]
    public function testAValidInputBecomesARequest(FakeImageInspector $inspector, ResizeInput $input, ResizeRequest $expected): void
    {
        $this->assertEquals($expected, $this->validator($inspector)->validate($input));
    }

    /**
     * @return iterable<string, array{FakeImageInspector, ResizeInput, list<array{Field, ErrorCode}>}>
     */
    public static function invalidInputs(): iterable
    {
        $file = static fn(string $name, string $width = '60', string $height = '40'): ResizeInput => new ResizeInput(self::upload($name), $width, $height);

        yield 'empty file' => [new FakeImageInspector(0), $file('photo.jpg'), [[Field::File, ErrorCode::Empty]]];
        yield 'one byte over 5 MB' => [new FakeImageInspector(5 * 1024 * 1024 + 1, new ImageInfo('image/jpeg', 300, 200)), $file('photo.jpg'), [[Field::File, ErrorCode::TooLarge]]];
        yield 'refused by PHP as too large' => [self::inspector('image/jpeg'), new ResizeInput(SourceFile::tooLarge('photo.jpg'), '60', '40'), [[Field::File, ErrorCode::TooLarge]]];
        yield 'not an image' => [new FakeImageInspector(), $file('photo.jpg'), [[Field::File, ErrorCode::UnsupportedType]]];
        yield 'GIF' => [self::inspector('image/gif'), $file('photo.gif'), [[Field::File, ErrorCode::UnsupportedType]]];
        yield 'extension of another format' => [self::inspector('image/png'), $file('photo.jpg'), [[Field::File, ErrorCode::ExtensionMismatch]]];
        yield 'over 5000 px high' => [self::inspector('image/png', 300, 5001), $file('photo.png'), [[Field::File, ErrorCode::DimensionsTooLarge]]];
        yield 'narrower than the frame' => [self::inspector('image/png', 59), $file('photo.png'), [[Field::File, ErrorCode::SmallerThanFrame]]];
        yield 'lower than the frame' => [self::inspector('image/png', 300, 39), $file('photo.png'), [[Field::File, ErrorCode::SmallerThanFrame]]];
        yield 'does not decode' => [new FakeImageInspector(1000, new ImageInfo('image/webp', 300, 200), decodes: false), $file('photo.webp'), [[Field::File, ErrorCode::UnsupportedType]]];
        yield 'not compared with an invalid frame' => [self::inspector('image/png', 50, 50), $file('photo.png', '6000'), [[Field::MaxWidth, ErrorCode::OutOfRange]]];
        yield 'negative width' => [self::inspector('image/png'), $file('photo.png', '-1'), [[Field::MaxWidth, ErrorCode::OutOfRange]]];
        yield 'negative height' => [self::inspector('image/png'), $file('photo.png', '60', '-1'), [[Field::MaxHeight, ErrorCode::OutOfRange]]];
        yield 'minus zero' => [self::inspector('image/png'), $file('photo.png', '-0'), [[Field::MaxWidth, ErrorCode::OutOfRange]]];
        yield 'huge negative number' => [self::inspector('image/png'), $file('photo.png', '60', '-99999999999999999999999'), [[Field::MaxHeight, ErrorCode::OutOfRange]]];
        yield 'huge number does not overflow' => [self::inspector('image/png'), $file('photo.png', '60', '99999999999999999999999'), [[Field::MaxHeight, ErrorCode::OutOfRange]]];
        yield 'trailing newline' => [
            self::inspector('image/png'),
            new ResizeInput(self::upload('photo.png'), "60\n", '40', null, "thumbnail\n"),
            [[Field::MaxWidth, ErrorCode::NotInteger], [Field::OutputFilename, ErrorCode::InvalidCharacters]],
        ];
        yield 'image missing from the input directory' => [
            self::inspector('image/png'),
            new ResizeInput(null, '60', '40', image: 'missing.png'),
            [[Field::Image, ErrorCode::NotFound]],
        ];
        yield 'file and image together, alongside other errors' => [
            self::inspector('image/png'),
            new ResizeInput(self::upload('photo.png'), '39', '40', image: 'portrait.png'),
            [[Field::Image, ErrorCode::ConflictsWithFile], [Field::MaxWidth, ErrorCode::OutOfRange]],
        ];
        yield 'file rules reported for the image field' => [
            self::inspector('image/png', 30, 20),
            new ResizeInput(null, '60', '40', image: 'tiny.png'),
            [[Field::Image, ErrorCode::SmallerThanFrame]],
        ];
        yield 'every invalid field, in the order of the fields' => [
            new FakeImageInspector(),
            new ResizeInput(null, null, '4.5', 'S3', str_repeat('a', 101)),
            [
                [Field::File, ErrorCode::Required],
                [Field::MaxWidth, ErrorCode::Required],
                [Field::MaxHeight, ErrorCode::NotInteger],
                [Field::Service, ErrorCode::Unsupported],
                [Field::OutputFilename, ErrorCode::TooLong],
            ],
        ];
    }

    /**
     * @param list<array{Field, ErrorCode}> $expected
     */
    #[DataProvider('invalidInputs')]
    public function testAnInvalidInputFailsWithEveryError(FakeImageInspector $inspector, ResizeInput $input, array $expected): void
    {
        $this->assertValidationFails($expected, fn() => $this->validator($inspector)->validate($input));
    }

    private static function inspector(string $mimeType, int $width = 300, int $height = 200): FakeImageInspector
    {
        return new FakeImageInspector(1000, new ImageInfo($mimeType, $width, $height));
    }

    private static function upload(string $name): SourceFile
    {
        return SourceFile::at('/tmp/upload', $name);
    }

    private function validator(FakeImageInspector $inspector): ResizeRequestValidator
    {
        return new ResizeRequestValidator(
            new ImageFileRules($inspector),
            new FileNames(Validation::createValidator()),
            new InMemoryImageLibrary(self::LIBRARY),
            Validation::createValidator(),
        );
    }
}
