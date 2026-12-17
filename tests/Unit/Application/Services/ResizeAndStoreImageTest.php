<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Services;

use App\Application\Services\ResizeAndStoreImage;
use App\Application\Services\StoredImage;
use App\Application\Validation\ImageFileRules;
use App\Application\Validation\NameRule;
use App\Application\Validation\ResizeInput;
use App\Application\Validation\ResizeRequestValidator;
use App\Application\Validation\SourceFile;
use App\Domain\Enums\ImageFormat;
use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\ImageProcessor;
use App\Domain\Interfaces\StorageRegistry;
use App\Domain\Interfaces\StorageServiceInterface;
use App\Domain\ValueObjects\ImageInfo;
use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Validator\Validation;
use Tests\Support\FakeImageInspector;
use Tests\Support\InMemoryImageLibrary;

final class ResizeAndStoreImageTest extends TestCase
{
    /** @var list<array{string, int, int, string}> */
    private array $resized = [];

    public function testDoesNotResizeWhenSelectingTheStorageFails(): void
    {
        $storages = new class implements StorageRegistry {
            public function get(StorageType $type): StorageServiceInterface
            {
                throw new RuntimeException('Dropbox access token is not set.');
            }
        };

        $service = $this->service($storages);

        try {
            $service->handle(new ResizeInput(SourceFile::at('/tmp/upload', 'photo.jpg'), '60', '40', 'dropbox', 'thumb'));
            $this->fail('Expected storage selection to fail.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Dropbox access token is not set.', $failure->getMessage());
            $this->assertSame([], $this->resized);
        }
    }

    /**
     * @return iterable<string, array{StorageType}>
     */
    public static function storageTypes(): iterable
    {
        yield 'S3' => [StorageType::S3];
    }

    #[DataProvider('storageTypes')]
    public function testStoresTheResizedImageInTheChosenStorage(StorageType $type): void
    {
        $storage = new class implements StorageServiceInterface {
            /** @var list<array{string, string}> */
            public array $uploaded = [];

            public function upload(string $sourcePath, string $filename): string
            {
                $this->uploaded[] = [$sourcePath, $filename];

                return 'thumb_v1.jpg';
            }

            public function getPublicUrl(string $filePath): string
            {
                return 'https://storage.test/' . $filePath;
            }
        };
        $storages = new class ($storage) implements StorageRegistry {
            public ?StorageType $requested = null;

            public function __construct(private readonly StorageServiceInterface $storage) {}

            public function get(StorageType $type): StorageServiceInterface
            {
                $this->requested = $type;

                return $this->storage;
            }
        };

        $stored = $this->service($storages)->handle(
            new ResizeInput(SourceFile::at('/tmp/upload', 'photo.jpg'), '60', '40', $type->value, 'thumb'),
        );

        $this->assertSame($type, $storages->requested);
        $this->assertSame([['/tmp/upload', 60, 40, 'jpg']], $this->resized);
        $this->assertSame([['/tmp/cropped.jpg', 'thumb.jpg']], $storage->uploaded);
        $this->assertEquals(new StoredImage('thumb_v1.jpg', 'https://storage.test/thumb_v1.jpg'), $stored);
    }

    private function service(StorageRegistry $storages): ResizeAndStoreImage
    {
        $record = function (string $sourcePath, int $width, int $height, ImageFormat $format): void {
            $this->resized[] = [$sourcePath, $width, $height, $format->extension()];
        };

        $processor = new readonly class ($record) implements ImageProcessor {
            /** @param Closure(string, int, int, ImageFormat): void $record */
            public function __construct(private Closure $record) {}

            public function cover(string $sourcePath, int $width, int $height, ImageFormat $format): string
            {
                ($this->record)($sourcePath, $width, $height, $format);

                return '/tmp/cropped.' . $format->extension();
            }

            public function reencode(string $sourcePath, ImageFormat $format): string
            {
                throw new LogicException('ResizeAndStoreImage never re-encodes.');
            }
        };
        return new ResizeAndStoreImage(
            new ResizeRequestValidator(
                new ImageFileRules(new FakeImageInspector(image: new ImageInfo('image/jpeg', 300, 200))),
                new NameRule(Validation::createValidator()),
                new InMemoryImageLibrary(),
                Validation::createValidator(),
            ),
            new NameRule(Validation::createValidator()),
            $processor,
            $storages,
        );
    }
}
