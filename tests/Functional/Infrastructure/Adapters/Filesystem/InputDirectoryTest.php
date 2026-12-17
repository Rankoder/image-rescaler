<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Filesystem;

use App\Application\Validation\FileNames;
use App\Domain\Enums\ImageAddOutcome;
use App\Infrastructure\Adapters\Filesystem\InputDirectory;
use App\Infrastructure\Helpers\ExclusiveCopy;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Validator\Validation;
use Tests\Support\AppTestCase;

final class InputDirectoryTest extends AppTestCase
{
    private const array IMAGES = ['a.jpg', 'b.png', 'my photo.JPG', 'photo.jpg'];

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function lookups(): iterable
    {
        yield 'file in the directory' => ['photo.jpg', 'photo.jpg'];
        yield 'symlink pointing outside' => ['link.jpg', null];
        yield 'symlink into a subdirectory' => ['inner-link.jpg', null];
        yield 'missing file' => ['missing.jpg', null];
        yield 'directory' => ['sub.jpg', null];
        yield 'hidden file' => ['.0123-hidden.jpg', null];
        yield 'other extension' => ['notes.txt', null];
    }

    #[DataProvider('lookups')]
    public function testAPathIsTheRealPathOfAPlainImageDirectlyInTheDirectory(string $name, ?string $found): void
    {
        $this->fillInputDirectory();

        $this->assertSame($found === null ? null : realpath($this->input . '/' . $found), $this->directory()->path($name));
    }

    public function testListsOnlyThePlainImagesSorted(): void
    {
        $this->fillInputDirectory();

        $this->assertSame(self::IMAGES, $this->directory()->names());
    }

    public function testAMissingDirectoryHasNoImages(): void
    {
        $this->assertSame([], $this->directory()->names());
        $this->assertNull($this->directory()->path('photo.jpg'));
    }

    /**
     * @return iterable<string, array{string, int, ImageAddOutcome, ?string}>
     */
    public static function additions(): iterable
    {
        yield 'free name' => ['new.jpg', 10, ImageAddOutcome::Added, 'added'];
        yield 'taken name keeps the image' => ['photo.jpg', 10, ImageAddOutcome::AlreadyExists, 'photo.jpg'];
        yield 'limit reached' => ['new.jpg', 4, ImageAddOutcome::LimitReached, null];
        yield 'a symlink pointing outside is not counted' => ['new.jpg', 5, ImageAddOutcome::Added, 'added'];
    }

    #[DataProvider('additions')]
    public function testAddsWithinTheLimitUnlessTheNameIsTakenAndRemovesTheTemporaryFile(string $name, int $limit, ImageAddOutcome $outcome, ?string $content): void
    {
        $this->fillInputDirectory();
        $temporary = $this->files->add('temporary.jpg', 'added');

        $this->assertSame($outcome, $this->directory()->addWithinLimit($temporary, $name, $limit));
        $this->assertSame($content, is_file($this->input . '/' . $name) ? file_get_contents($this->input . '/' . $name) : null);
        $this->assertFileDoesNotExist($temporary);
    }

    public function testRemovesTheTemporaryFileEvenWhenStoringFails(): void
    {
        $temporary = $this->files->add('temporary.jpg', 'added');
        $blocked = $this->files->add('blocked', 'a file where the directory should be');

        try {
            @$this->directory($blocked . '/input')->addWithinLimit($temporary, 'photo.jpg', 10);
            $this->fail('Storing into a path blocked by a file succeeded.');
        } catch (RuntimeException) {
            $this->assertFileDoesNotExist($temporary);
        }
    }

    // Each image holds its own name; next to them lie the files that are not images of the directory
    private function fillInputDirectory(): void
    {
        foreach (self::IMAGES as $name) {
            $this->files->add('storage/input/' . $name, $name);
        }
        $this->files->add('storage/input/.0123-hidden.jpg', 'partial');
        $this->files->add('storage/input/notes.txt', 'notes');
        mkdir($this->input . '/sub.jpg');
        symlink($this->files->add('storage/input/inner/photo.jpg', 'inner'), $this->input . '/inner-link.jpg');
        symlink($this->files->add('secret.jpg', 'secret'), $this->input . '/link.jpg');
    }

    private function directory(?string $path = null): InputDirectory
    {
        return new InputDirectory($path ?? $this->input, new ExclusiveCopy(), new FileNames(Validation::createValidator()));
    }
}
