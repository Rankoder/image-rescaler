<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Filesystem;

use App\Application\Validation\FileNames;
use App\Domain\Enums\ImageAddOutcome;
use App\Infrastructure\Adapters\Filesystem\InputDirectory;
use App\Infrastructure\Helpers\ExclusiveCopy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Validator\Validation;
use Tests\Support\TestFiles;

final class InputDirectoryTest extends TestCase
{
    private const array IMAGES = ['a.jpg', 'b.png', 'my photo.JPG', 'photo.jpg'];

    private TestFiles $outside;
    private TestFiles $input;

    /**
     * Each image holds its own name; next to them lie the files that are not images of the directory.
     */
    protected function setUp(): void
    {
        $this->outside = new TestFiles();
        $this->input = new TestFiles();
        $directory = $this->input->directory();

        foreach (self::IMAGES as $name) {
            $this->input->withContent($name, $name);
        }
        $this->input->withContent('partial', '.0123-hidden.jpg');
        $this->input->withContent('notes', 'notes.txt');
        mkdir($directory . '/sub.jpg');
        mkdir($directory . '/inner');
        $this->input->withContent('inner', 'inner/photo.jpg');
        symlink($directory . '/inner/photo.jpg', $directory . '/inner-link.jpg');
        symlink($this->outside->withContent('secret', 'secret.jpg'), $directory . '/link.jpg');
    }

    protected function tearDown(): void
    {
        $this->input->remove();
        $this->outside->remove();
    }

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
        $expected = $found === null ? null : realpath($this->input->directory() . '/' . $found);

        $this->assertSame($expected, $this->directory()->path($name));
    }

    public function testListsOnlyThePlainImagesSorted(): void
    {
        $this->assertSame(self::IMAGES, $this->directory()->names());
    }

    public function testAMissingDirectoryHasNoImages(): void
    {
        $missing = $this->directory($this->input->directory() . '/missing');

        $this->assertSame([[], null], [$missing->names(), $missing->path('photo.jpg')]);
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
        $temporary = $this->outside->withContent('added', 'temporary.jpg');
        $stored = $this->input->directory() . '/' . $name;

        $this->assertSame($outcome, $this->directory()->addWithinLimit($temporary, $name, $limit));
        $this->assertSame($content, is_file($stored) ? file_get_contents($stored) : null);
        $this->assertFileDoesNotExist($temporary);
    }

    public function testRemovesTheTemporaryFileEvenWhenStoringFails(): void
    {
        $temporary = $this->outside->withContent('image', 'temp.jpg');
        $blocked = $this->outside->withContent('a file where the directory should be', 'blocked');

        try {
            @$this->directory($blocked . '/input')->addWithinLimit($temporary, 'photo.jpg', 10);
            $this->fail('Storing into a path blocked by a file succeeded.');
        } catch (RuntimeException) {
            $this->assertFileDoesNotExist($temporary);
        }
    }

    private function directory(?string $path = null): InputDirectory
    {
        return new InputDirectory($path ?? $this->input->directory(), new ExclusiveCopy(), new FileNames(Validation::createValidator()));
    }
}
