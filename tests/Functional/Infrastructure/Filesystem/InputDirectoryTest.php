<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Filesystem;

use App\Application\Validation\NameRule;
use App\Domain\Enums\ImageAddOutcome;
use App\Infrastructure\Helpers\ExclusiveCopy;
use App\Infrastructure\Adapters\Filesystem\InputDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestFiles;

final class InputDirectoryTest extends TestCase
{
    private TestFiles $outside;
    private TestFiles $input;

    protected function setUp(): void
    {
        $this->outside = new TestFiles();
        $this->input = new TestFiles();
    }

    protected function tearDown(): void
    {
        $this->input->remove();
        $this->outside->remove();
    }

    public function testFindsAFileInTheDirectory(): void
    {
        $path = $this->input->jpeg(50, 50, 'photo.jpg');

        $this->assertSame(
            (string) realpath($path),
            (new InputDirectory($this->input->directory(), new ExclusiveCopy(), new NameRule()))->path('photo.jpg'),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesOutside(): iterable
    {
        yield 'parent directory' => ['../secret.jpg'];
        yield 'parent directory in the middle' => ['sub/../../secret.jpg'];
        yield 'absolute path' => ['/etc/passwd'];
    }

    #[DataProvider('namesOutside')]
    public function testRejectsANameThatLeadsOutside(string $name): void
    {
        $this->assertNull((new InputDirectory($this->input->directory(), new ExclusiveCopy(), new NameRule()))->path($name));
    }

    public function testRejectsASymlinkThatPointsOutsideOrIntoASubdirectory(): void
    {
        $directory = $this->input->directory();
        symlink($this->outside->jpeg(50, 50, 'secret.jpg'), $directory . '/link.jpg');
        mkdir($directory . '/inner');
        $this->input->jpeg(50, 50, 'inner/photo.jpg');
        symlink($directory . '/inner/photo.jpg', $directory . '/inner-link.jpg');

        $inputs = new InputDirectory($directory, new ExclusiveCopy(), new NameRule());

        $this->assertNull($inputs->path('link.jpg'));
        $this->assertNull($inputs->path('inner-link.jpg'));

        unlink($directory . '/inner-link.jpg');
        unlink($directory . '/inner/photo.jpg');
        rmdir($directory . '/inner');
    }

    public function testAMissingFileIsNotFound(): void
    {
        $this->assertNull((new InputDirectory($this->input->directory(), new ExclusiveCopy(), new NameRule()))->path('missing.jpg'));
    }

    public function testADirectoryIsNotAFile(): void
    {
        mkdir($this->input->directory() . '/sub.jpg');

        $found = (new InputDirectory($this->input->directory(), new ExclusiveCopy(), new NameRule()))->path('sub.jpg');
        rmdir($this->input->directory() . '/sub.jpg');

        $this->assertNull($found);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonInputImages(): iterable
    {
        yield 'hidden file' => ['.0123-hidden.jpg'];
        yield 'other extension' => ['notes.txt'];
        yield 'file with spaces' => ['my photo.jpg'];
        yield 'file in a subdirectory' => ['sub/photo.jpg'];
    }

    #[DataProvider('nonInputImages')]
    public function testRejectsNamesThatAreNotPlainInputImages(string $name): void
    {
        mkdir($this->input->directory() . '/sub');
        $this->input->jpeg(50, 50, '.0123-hidden.jpg');
        $this->input->withContent('notes', 'notes.txt');
        $this->input->jpeg(50, 50, 'my photo.jpg');
        $this->input->jpeg(50, 50, 'sub/photo.jpg');

        $found = (new InputDirectory($this->input->directory(), new ExclusiveCopy(), new NameRule()))->path($name);
        unlink($this->input->directory() . '/sub/photo.jpg');
        rmdir($this->input->directory() . '/sub');

        $this->assertNull($found);
    }

    public function testNothingIsFoundWhenTheDirectoryDoesNotExist(): void
    {
        $this->assertNull((new InputDirectory($this->input->directory() . '/missing', new ExclusiveCopy(), new NameRule()))->path('photo.jpg'));
    }

    public function testListsOnlyPlainInputImagesSorted(): void
    {
        $this->input->png(10, 10, 'b.png');
        $this->input->jpeg(10, 10, 'a.jpg');
        $this->input->withContent('partial', '.0123-c.jpg');
        $this->input->withContent('notes', 'notes.txt');
        mkdir($this->input->directory() . '/sub.jpg');

        $names = (new InputDirectory($this->input->directory(), new ExclusiveCopy(), new NameRule()))->names();
        rmdir($this->input->directory() . '/sub.jpg');

        $this->assertSame(['a.jpg', 'b.png'], $names);
    }

    public function testOmitsASymlinkThatPointsOutsideFromNamesAndLimit(): void
    {
        $target = $this->outside->jpeg(50, 50, 'secret.jpg');
        symlink($target, $this->input->directory() . '/link.jpg');
        $this->input->jpeg(10, 10, 'inside.jpg');
        $added = $this->outside->withContent('second', 'second.jpg');
        $directory = new InputDirectory($this->input->directory(), new ExclusiveCopy(), new NameRule());

        $this->assertSame(['inside.jpg'], $directory->names());
        $this->assertSame(ImageAddOutcome::Added, $directory->addWithinLimit($added, 'second.jpg', 2));
        $this->assertSame(['inside.jpg', 'second.jpg'], $directory->names());
    }

    public function testAddsAFileUnlessTheNameIsTaken(): void
    {
        $directory = new InputDirectory($this->input->directory(), new ExclusiveCopy(), new NameRule());
        $first = $this->outside->withContent('first', 'first.jpg');
        $second = $this->outside->withContent('second', 'second.jpg');

        $this->assertSame(ImageAddOutcome::Added, $directory->addWithinLimit($first, 'photo.jpg', 10));
        $this->assertSame(ImageAddOutcome::AlreadyExists, $directory->addWithinLimit($second, 'photo.jpg', 10));
        $this->assertStringEqualsFile($this->input->directory() . '/photo.jpg', 'first');
        $this->assertFileDoesNotExist($first);
        $this->assertFileDoesNotExist($second);
    }

    public function testEnforcesTheImageLimitWhenAdding(): void
    {
        $directory = new InputDirectory($this->input->directory(), new ExclusiveCopy(), new NameRule());
        $first = $this->outside->withContent('first', 'first.jpg');
        $second = $this->outside->withContent('second', 'second.jpg');
        $third = $this->outside->withContent('third', 'third.jpg');

        $this->assertSame(ImageAddOutcome::Added, $directory->addWithinLimit($first, 'one.jpg', 2));
        $this->assertSame(ImageAddOutcome::Added, $directory->addWithinLimit($second, 'two.jpg', 2));
        $this->assertSame(ImageAddOutcome::LimitReached, $directory->addWithinLimit($third, 'three.jpg', 2));
        $this->assertSame(['one.jpg', 'two.jpg'], $directory->names());
        $this->assertFileDoesNotExist($first);
        $this->assertFileDoesNotExist($second);
        $this->assertFileDoesNotExist($third);
    }

    public function testRemovesTheTemporaryFileEvenWhenStoringFails(): void
    {
        $temporary = $this->outside->withContent('image', 'temp.jpg');
        $blocked = $this->outside->withContent('a file where the directory should be', 'blocked');
        $directory = new InputDirectory($blocked . '/input', new ExclusiveCopy(), new NameRule());

        try {
            @$directory->addWithinLimit($temporary, 'photo.jpg', 10);
            $this->fail('Storing into a path blocked by a file succeeded.');
        } catch (RuntimeException) {
            $this->assertFileDoesNotExist($temporary);
        }
    }
}
