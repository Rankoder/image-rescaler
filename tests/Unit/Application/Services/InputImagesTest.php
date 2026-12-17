<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Services;

use App\Application\Services\InputImages;
use App\Application\Validation\ErrorCode;
use App\Application\Validation\Field;
use App\Application\Validation\FileNames;
use App\Application\Validation\ImageFileRules;
use App\Application\Validation\SourceFile;
use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageProcessor;
use App\Domain\ValueObjects\ImageInfo;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Tests\Support\AssertsValidationFailure;
use Tests\Support\FakeImageInspector;
use Tests\Support\InMemoryImageLibrary;

final class InputImagesTest extends TestCase
{
    use AssertsValidationFailure;

    /**
     * @return iterable<string, array{ImageInfo, string, ?string, string}>
     */
    public static function additions(): iterable
    {
        yield 'chosen name with the extension of the type' => [new ImageInfo('image/webp', 300, 200), 'photo.webp', 'holiday', 'holiday.webp'];
        yield 'safe version of the file\'s own name' => [new ImageInfo('image/jpeg', 300, 200), '../my photo (1).jpeg', null, 'my_photo__1_.jpg'];
        yield 'no minimum size' => [new ImageInfo('image/png', 40, 40), 'tiny.png', null, 'tiny.png'];
    }

    #[DataProvider('additions')]
    public function testAddsTheReencodedImageUnderItsName(ImageInfo $image, string $fileName, ?string $chosen, string $expected): void
    {
        $library = new InMemoryImageLibrary();

        $this->assertSame($expected, $this->images($library, $image)->add(SourceFile::at('/tmp/upload', $fileName), $chosen));
        $this->assertSame([$expected => '/tmp/upload.reencoded.' . pathinfo($expected, PATHINFO_EXTENSION)], $library->images);
    }

    /**
     * @return iterable<string, array{list<string>, ?ImageInfo, string, string, list<array{?Field, ErrorCode}>}>
     */
    public static function rejections(): iterable
    {
        yield 'file and name errors together' => [[], null, 'notes.txt', '../x', [[Field::File, ErrorCode::UnsupportedType], [Field::Name, ErrorCode::InvalidCharacters]]];
        yield 'limit and field errors together' => [
            array_map(static fn(int $i): string => "img_{$i}.jpg", range(1, 10)),
            new ImageInfo('image/jpeg', 100, 100),
            'extra.jpg',
            '../bad',
            [[null, ErrorCode::LimitReached], [Field::Name, ErrorCode::InvalidCharacters]],
        ];
        yield 'name taken' => [['holiday.jpg'], new ImageInfo('image/jpeg', 100, 100), 'photo.jpg', 'holiday', [[Field::Name, ErrorCode::AlreadyExists]]];
    }

    /**
     * @param list<string> $existing
     * @param list<array{?Field, ErrorCode}> $expected
     */
    #[DataProvider('rejections')]
    public function testRejectsWithEveryErrorAndAddsNothing(array $existing, ?ImageInfo $image, string $fileName, string $chosen, array $expected): void
    {
        $library = new InMemoryImageLibrary(array_fill_keys($existing, '/existing'));

        $this->assertValidationFails($expected, fn() => $this->images($library, $image)->add(SourceFile::at('/tmp/upload', $fileName), $chosen));
        $this->assertSame(array_fill_keys($existing, '/existing'), $library->images);
    }

    private function images(InMemoryImageLibrary $library, ?ImageInfo $image): InputImages
    {
        $processor = new readonly class implements ImageProcessor {
            public function cover(string $sourcePath, int $width, int $height, ImageFormat $format): string
            {
                throw new LogicException('InputImages never crops.');
            }

            public function reencode(string $sourcePath, ImageFormat $format): string
            {
                return $sourcePath . '.reencoded.' . $format->extension();
            }
        };

        return new InputImages($library, new ImageFileRules(new FakeImageInspector(image: $image)), new FileNames(Validation::createValidator()), $processor);
    }
}
