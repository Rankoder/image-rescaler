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
     * @return iterable<string, array{ResizeInput, FakeImageInspector, ResizeRequest}>
     */
    public static function validInputs(): iterable
    {
        yield 'every field given' => [
            self::input(service: 's3', output: 'thumbnail'),
            self::inspector(),
            new ResizeRequest('/tmp/upload', 'photo.png', ImageFormat::Png, 60, 40, StorageType::S3, 'thumbnail'),
        ];
        yield 'empty service and output name are optional' => [
            self::input('photo.jpeg', service: '', output: ''),
            self::inspector('image/jpeg'),
            new ResizeRequest('/tmp/upload', 'photo.jpeg', ImageFormat::Jpeg, 60, 40, StorageType::Local, null),
        ];
        yield 'the limits themselves' => [
            self::input('photo.webp', '5000', output: str_repeat('a', 100)),
            self::inspector('image/webp', 5000, 5000, 5 * 1024 * 1024),
            new ResizeRequest('/tmp/upload', 'photo.webp', ImageFormat::Webp, 5000, 40, StorageType::Local, str_repeat('a', 100)),
        ];
        yield 'image from the input directory' => [
            self::input(null, image: 'portrait.png'),
            self::inspector(),
            new ResizeRequest('/data/input/portrait.png', 'portrait.png', ImageFormat::Png, 60, 40, StorageType::Local, null),
        ];
    }

    #[DataProvider('validInputs')]
    public function testAValidInputBecomesARequest(ResizeInput $input, FakeImageInspector $inspector, ResizeRequest $expected): void
    {
        $this->assertEquals($expected, $this->validator($inspector)->validate($input));
    }

    /**
     * @return iterable<string, array{ResizeInput, FakeImageInspector, list<array{Field, ErrorCode}>}>
     */
    public static function invalidInputs(): iterable
    {
        yield 'empty file' => [self::input(), self::inspector(bytes: 0), [[Field::File, ErrorCode::Empty]]];
        yield 'one byte over 5 MB' => [self::input(), self::inspector(bytes: 5 * 1024 * 1024 + 1), [[Field::File, ErrorCode::TooLarge]]];
        yield 'refused by PHP as too large' => [self::input(refusedByPhp: true), self::inspector(), [[Field::File, ErrorCode::TooLarge]]];
        yield 'not an image' => [self::input(), self::inspector(null), [[Field::File, ErrorCode::UnsupportedType]]];
        yield 'GIF' => [self::input('photo.gif'), self::inspector('image/gif'), [[Field::File, ErrorCode::UnsupportedType]]];
        yield 'extension of another format' => [self::input('photo.jpg'), self::inspector(), [[Field::File, ErrorCode::ExtensionMismatch]]];
        yield 'over 5000 px high' => [self::input(), self::inspector(height: 5001), [[Field::File, ErrorCode::DimensionsTooLarge]]];
        yield 'narrower than the frame' => [self::input(), self::inspector(width: 59), [[Field::File, ErrorCode::SmallerThanFrame]]];
        yield 'lower than the frame' => [self::input(), self::inspector(height: 39), [[Field::File, ErrorCode::SmallerThanFrame]]];
        yield 'does not decode' => [self::input(), self::inspector(decodes: false), [[Field::File, ErrorCode::UnsupportedType]]];
        yield 'not compared with an invalid frame' => [self::input(width: '6000'), self::inspector(width: 50, height: 50), [[Field::MaxWidth, ErrorCode::OutOfRange]]];
        yield 'negative width' => [self::input(width: '-1'), self::inspector(), [[Field::MaxWidth, ErrorCode::OutOfRange]]];
        yield 'negative height' => [self::input(height: '-1'), self::inspector(), [[Field::MaxHeight, ErrorCode::OutOfRange]]];
        yield 'minus zero' => [self::input(width: '-0'), self::inspector(), [[Field::MaxWidth, ErrorCode::OutOfRange]]];
        yield 'huge negative number' => [self::input(height: '-99999999999999999999999'), self::inspector(), [[Field::MaxHeight, ErrorCode::OutOfRange]]];
        yield 'huge number does not overflow' => [self::input(height: '99999999999999999999999'), self::inspector(), [[Field::MaxHeight, ErrorCode::OutOfRange]]];
        yield 'trailing newline' => [
            self::input(width: "60\n", output: "thumbnail\n"),
            self::inspector(),
            [[Field::MaxWidth, ErrorCode::NotInteger], [Field::OutputFilename, ErrorCode::InvalidCharacters]],
        ];
        yield 'image missing from the input directory' => [self::input(null, image: 'missing.png'), self::inspector(), [[Field::Image, ErrorCode::NotFound]]];
        yield 'file and image together, alongside other errors' => [
            self::input(width: '39', image: 'portrait.png'),
            self::inspector(),
            [[Field::Image, ErrorCode::ConflictsWithFile], [Field::MaxWidth, ErrorCode::OutOfRange]],
        ];
        yield 'file rules reported for the image field' => [self::input(null, image: 'tiny.png'), self::inspector(width: 30, height: 20), [[Field::Image, ErrorCode::SmallerThanFrame]]];
        yield 'every invalid field, in the order of the fields' => [
            self::input(null, null, '4.5', 'S3', str_repeat('a', 101)),
            self::inspector(null),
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
    public function testAnInvalidInputFailsWithEveryError(ResizeInput $input, FakeImageInspector $inspector, array $expected): void
    {
        $this->assertValidationFails($expected, fn() => $this->validator($inspector)->validate($input));
    }

    // A valid input but for what the row names: an uploaded photo.png and the 60 × 40 frame
    private static function input(
        ?string $file = 'photo.png',
        ?string $width = '60',
        ?string $height = '40',
        ?string $service = null,
        ?string $output = null,
        ?string $image = null,
        bool $refusedByPhp = false,
    ): ResizeInput {
        $source = $refusedByPhp ? SourceFile::tooLarge((string) $file) : ($file === null ? null : SourceFile::at('/tmp/upload', $file));

        return new ResizeInput($source, $width, $height, $service, $output, $image);
    }

    // A 300 × 200 PNG of 1000 bytes that decodes, but for what the row names; a null type is a file that is no image
    private static function inspector(?string $mimeType = 'image/png', int $width = 300, int $height = 200, int $bytes = 1000, bool $decodes = true): FakeImageInspector
    {
        return new FakeImageInspector($bytes, $mimeType === null ? null : new ImageInfo($mimeType, $width, $height), $decodes);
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
