<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Filesystem;

use App\Domain\Enums\ImageFormat;
use App\Domain\ValueObjects\StoredFileInfo;
use App\Infrastructure\Adapters\Filesystem\LocalStoredFileReader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppTestCase;
use Tests\Support\TestFiles;

final class LocalStoredFileReaderTest extends AppTestCase
{
    /**
     * @return iterable<string, array{string, bool, 2?: string}>
     */
    public static function lookups(): iterable
    {
        yield 'a stored image is found with its real path and format' => ['thumb_v1.jpg', true];
        yield 'a name with no file' => ['missing.jpg', false];
        yield 'a missing storage directory' => ['thumb_v1.jpg', false, 'no-such-dir'];
        yield 'a file that is not an image, even with an image extension' => ['fake_v1.jpg', false];
        yield 'a symlink to an image in another directory' => ['linked_v1.jpg', false];
    }

    #[DataProvider('lookups')]
    public function testFindsOnlyAnImageLyingDirectlyInTheStorage(string $name, bool $isFound, string $directory = 'storage'): void
    {
        $stored = $this->files->add('storage/thumb_v1.jpg', TestFiles::image());
        $this->files->add('storage/fake_v1.jpg', 'not an image');
        symlink($this->files->add('storage/input/photo.jpg', TestFiles::image()), $this->storage . '/linked_v1.jpg');

        $found = (new LocalStoredFileReader($this->files->directory() . '/' . $directory))->find($name);

        $this->assertEquals($isFound ? new StoredFileInfo((string) realpath($stored), ImageFormat::Jpeg) : null, $found);
    }
}
