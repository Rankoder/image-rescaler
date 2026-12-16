<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Filesystem;

use App\Domain\Enums\ImageFormat;
use App\Domain\ValueObjects\StoredFileInfo;
use App\Infrastructure\Adapters\Filesystem\LocalStoredFileReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestFiles;

final class LocalStoredFileReaderTest extends TestCase
{
    private TestFiles $files;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        foreach (['storage', 'storage/input'] as $directory) {
            if (!mkdir($this->files->directory() . '/' . $directory, 0o777, true) && !is_dir($this->files->directory() . '/' . $directory)) {
                throw new RuntimeException('Cannot create ' . $directory);
            }
        }
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testAStoredImageIsFoundWithItsRealPathAndFormat(): void
    {
        $stored = $this->files->jpeg(60, 40, 'storage/thumb_v1.jpg');

        $found = (new LocalStoredFileReader($this->files->directory() . '/storage'))->find('thumb_v1.jpg');

        $this->assertEquals(new StoredFileInfo((string) realpath($stored), ImageFormat::Jpeg), $found);
    }

    public function testANameWithNoFileIsNull(): void
    {
        $this->assertNull((new LocalStoredFileReader($this->files->directory()))->find('missing.jpg'));
    }

    public function testAMissingStorageDirectoryIsNull(): void
    {
        $this->assertNull((new LocalStoredFileReader($this->files->directory() . '/no-such-dir'))->find('thumb.jpg'));
    }

    public function testAFileThatIsNotAnImageIsNullEvenWithAnImageExtension(): void
    {
        $this->files->withContent('not an image', 'storage/fake_v1.jpg');

        $this->assertNull((new LocalStoredFileReader($this->files->directory() . '/storage'))->find('fake_v1.jpg'));
    }

    public function testASymlinkToAnImageInAnotherDirectoryIsNull(): void
    {
        $image = $this->files->jpeg(60, 40, 'storage/input/photo.jpg');
        symlink($image, $this->files->directory() . '/storage/linked_v1.jpg');

        $this->assertNull((new LocalStoredFileReader($this->files->directory() . '/storage'))->find('linked_v1.jpg'));
    }
}
