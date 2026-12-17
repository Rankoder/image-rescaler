<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Services;

use App\Application\Services\ResizeAndStoreImage;
use App\Application\Services\StoredImage;
use App\Application\Validation\FileNames;
use App\Application\Validation\ImageFileRules;
use App\Application\Validation\ResizeInput;
use App\Application\Validation\ResizeRequestValidator;
use App\Application\Validation\SourceFile;
use App\Domain\Enums\ImageFormat;
use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\ImageProcessor;
use App\Domain\Interfaces\ImageStorage;
use App\Domain\Interfaces\StorageRegistry;
use App\Domain\ValueObjects\ImageInfo;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Validator\Validation;
use Tests\Support\FakeImageInspector;
use Tests\Support\InMemoryImageLibrary;

final class ResizeAndStoreImageTest extends TestCase
{
    public function testStoresTheResizedImageInTheChosenStorage(): void
    {
        $world = $this->world();

        $stored = $this->service($world)->handle(new ResizeInput(SourceFile::at('/tmp/upload', 'photo.jpg'), '60', '40', 's3', 'thumb'));

        $this->assertSame([['get', 's3'], ['cover', '/tmp/upload', 60, 40, 'jpg'], ['upload', '/tmp/cropped.jpg', 'thumb.jpg']], $world->calls);
        $this->assertEquals(new StoredImage('thumb_v1.jpg', 'https://storage.test/thumb_v1.jpg'), $stored);
    }

    public function testDoesNotResizeWhenSelectingTheStorageFails(): void
    {
        $failure = new RuntimeException('Dropbox access token is not set.');
        $world = $this->world($failure);

        try {
            $this->service($world)->handle(new ResizeInput(SourceFile::at('/tmp/upload', 'photo.jpg'), '60', '40', 'dropbox', 'thumb'));
            $this->fail('Expected storage selection to fail.');
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
            $this->assertSame([['get', 'dropbox']], $world->calls);
        }
    }

    /**
     * The processor, the registry and its storage in one, recording each call in order.
     *
     * @return ImageProcessor&StorageRegistry&ImageStorage&object{calls: list<list<int|string>>}
     */
    private function world(?RuntimeException $storageFailure = null): object
    {
        return new class ($storageFailure) implements ImageProcessor, StorageRegistry, ImageStorage {
            /** @var list<list<int|string>> */
            public array $calls = [];

            public function __construct(private readonly ?RuntimeException $storageFailure) {}

            public function get(StorageType $type): ImageStorage
            {
                $this->calls[] = ['get', $type->value];

                return $this->storageFailure === null ? $this : throw $this->storageFailure;
            }

            public function cover(string $sourcePath, int $width, int $height, ImageFormat $format): string
            {
                $this->calls[] = ['cover', $sourcePath, $width, $height, $format->extension()];

                return '/tmp/cropped.' . $format->extension();
            }

            public function reencode(string $sourcePath, ImageFormat $format): string
            {
                throw new LogicException('ResizeAndStoreImage never re-encodes.');
            }

            public function upload(string $sourcePath, string $filename): string
            {
                $this->calls[] = ['upload', $sourcePath, $filename];

                return 'thumb_v1.jpg';
            }

            public function publicUrlFor(string $storedName): string
            {
                return 'https://storage.test/' . $storedName;
            }
        };
    }

    private function service(ImageProcessor&StorageRegistry $world): ResizeAndStoreImage
    {
        $names = new FileNames(Validation::createValidator());
        $rules = new ImageFileRules(new FakeImageInspector(image: new ImageInfo('image/jpeg', 300, 200)));

        return new ResizeAndStoreImage(
            new ResizeRequestValidator($rules, $names, new InMemoryImageLibrary(), Validation::createValidator()),
            $names,
            $world,
            $world,
        );
    }
}
