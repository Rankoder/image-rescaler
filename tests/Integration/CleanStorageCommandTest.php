<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\StorageLayout;
use Tests\Support\TestFiles;
use Tests\Support\UsesTemporaryDirectories;

/**
 * app:storage:clean through the Symfony console, in a temporary storage and input directory.
 */
final class CleanStorageCommandTest extends KernelTestCase
{
    use UsesTemporaryDirectories;

    private TestFiles $files;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new TestFiles();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->restoreTemporaryDirectories();
        $this->files->remove();
    }

    #[DataProvider('files')]
    public function testRemovesFilesFromTheTwoDirectoriesExceptThePlaceholders(string $directory, string $name, bool $isRemoved): void
    {
        [$storage, $input] = StorageLayout::create($this->files, 'input inside storage');
        $path = ($directory === 'storage' ? $storage : $input) . '/' . $name;
        file_put_contents($path, 'content');

        [$exitCode] = $this->runConsole($storage, $input);

        $this->assertSame([Command::SUCCESS, $isRemoved], [$exitCode, !file_exists($path)]);
    }

    /**
     * One row is one file: the directory it lies in, its name and whether it goes. A sample image would come back,
     * so none is used here.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function files(): iterable
    {
        yield 'stored image' => ['storage', 'new_v1.jpg', true];
        yield 'partial file in storage' => ['storage', '.0123456789abcdef-old_v1.jpg', true];
        yield 'placeholder in storage' => ['storage', '.gitkeep', false];
        yield 'lock file in storage' => ['storage', '.lock', true];
        yield 'added image' => ['input', 'holiday.jpg', true];
        yield 'partial file in input' => ['input', '.fedcba9876543210-old.jpg', true];
        yield 'lock file in input' => ['input', '.lock', false];
        yield 'placeholder in input' => ['input', '.gitkeep', false];
    }

    #[DataProvider('symlinks')]
    public function testRemovesASymlinkAndKeepsItsTargetAndTheSubdirectories(string $targetName, string $linkName, string $subdirectory): void
    {
        [$storage, $input] = StorageLayout::create($this->files, 'input inside storage');
        $target = $this->files->withContent('outside', $targetName);
        $link = $storage . '/' . $linkName;
        symlink($target, $link);
        mkdir($storage . '/' . $subdirectory);

        $this->runConsole($storage, $input);

        $this->assertSame([false, true, true], [is_link($link), file_exists($target), is_dir($storage . '/' . $subdirectory)]);
    }

    /**
     * One row is one symlink in the storage directory: the name of its target outside it, of the link and of a
     * subdirectory next to it.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function symlinks(): iterable
    {
        yield 'link to a file outside' => ['outside.jpg', 'link.jpg', 'archive'];
    }

    #[DataProvider('inputsOutsideStorage')]
    public function testLeavesAnInputDirectoryOutsideTheStorageAloneAndSaysSo(string $layout, string $storedName, string $photoName, string $expectedOutput): void
    {
        [$storage, $input] = StorageLayout::create($this->files, $layout);
        $stored = $this->files->withContent('stored', 'storage/' . $storedName);
        $photo = $this->files->withContent('holiday', basename($input) . '/' . $photoName);

        [$exitCode, $output] = $this->runConsole($storage, $input);

        $this->assertSame([Command::SUCCESS, false, true, $expectedOutput], [$exitCode, file_exists($stored), file_exists($photo), $output]);
        $this->assertSame([$photoName], array_map('basename', glob($input . '/*') ?: []));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function inputsOutsideStorage(): iterable
    {
        $message = "Removed 1 file.\nThe input directory is outside the storage directory and was left as it is.\n";
        yield 'a separate directory' => ['input outside storage', 'new_v1.jpg', 'holiday.jpg', $message];
        yield 'a sibling whose name starts like the storage' => ['input in storage2', 'new_v1.jpg', 'holiday.jpg', $message];
    }

    /**
     * @param list<string> $files paths in the test directory
     */
    #[DataProvider('directoriesToRestore')]
    public function testPutsTheSampleImagesBackAndReportsTheRemovedFiles(string $layout, array $files, string $expectedOutput): void
    {
        [$storage, $input] = StorageLayout::create($this->files, $layout);
        foreach ($files as $file) {
            $this->files->withContent('content', $file);
        }
        $samples = glob(dirname(__DIR__, 2) . '/resources/images/*') ?: [];

        [$exitCode, $output] = $this->runConsole($storage, $input);

        $this->assertSame([Command::SUCCESS, $expectedOutput], [$exitCode, $output]);
        $this->assertNotSame([], $samples);
        $this->assertSame(
            array_map('basename', $samples),
            array_map('basename', glob($input . '/*') ?: []),
        );
        foreach ($samples as $sample) {
            $this->assertFileEquals($sample, $input . '/' . basename($sample));
        }
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function directoriesToRestore(): iterable
    {
        yield 'files in both directories' => [
            'input inside storage',
            ['storage/new_v1.jpg', 'storage/other_v1.jpg', 'storage/input/holiday.jpg'],
            "Removed 3 files.\n",
        ];
        yield 'input directory that does not exist yet' => [
            'missing input inside storage',
            ['storage/new_v1.jpg'],
            "Removed 1 file.\n",
        ];
    }

    /**
     * @return array{int, string}
     */
    private function runConsole(string $storage, string $input): array
    {
        $this->useTemporaryDirectories($storage, $input);
        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:storage:clean'));

        return [$tester->execute([]), $tester->getDisplay()];
    }
}
