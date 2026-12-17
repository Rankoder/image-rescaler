<?php

declare(strict_types=1);

namespace Tests\Integration;

use Symfony\Component\Console\Command\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\StorageLayout;
use Tests\Support\TestFiles;
use Tests\Support\UsesTemporaryDirectories;

/**
 * app:storage:remove-partials through the Symfony console, in a temporary storage and input directory.
 */
final class RemovePartialsCommandTest extends KernelTestCase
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
    public function testRemovesOnlyThePartialFilesLyingDirectlyInTheTwoDirectories(string $layout, string $directory, string $name, bool $isRemoved): void
    {
        [$storage, $input] = StorageLayout::create($this->files, $layout);
        $path = ($directory === 'storage' ? $storage : $input) . '/' . $name;
        file_put_contents($path, 'content');

        [$exitCode, $output] = $this->runConsole($storage, $input);

        $this->assertSame([Command::SUCCESS, '', $isRemoved], [$exitCode, $output, !file_exists($path)]);
    }

    /**
     * One row is one file: the layout of the two directories, the directory it lies in, its name and whether it goes.
     *
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function files(): iterable
    {
        $inside = 'input inside storage';
        yield 'partial in storage' => [$inside, 'storage', '.0123456789abcdef-old_v1.jpg', true];
        yield 'partial in input inside storage' => [$inside, 'input', '.fedcba9876543210-old.jpg', true];
        yield 'partial in input outside storage' => ['input outside storage', 'input', '.fedcba9876543210-old.jpg', true];
        yield 'partial in input next to storage2' => ['input in storage2', 'input', '.fedcba9876543210-old.jpg', true];
        yield 'lock file' => [$inside, 'input', '.lock', false];
        yield 'placeholder' => [$inside, 'storage', '.gitkeep', false];
        yield 'prefix too short' => [$inside, 'storage', '.1234-photo.jpg', false];
        yield 'prefix in upper case' => [$inside, 'storage', '.0123456789ABCDEF-photo.jpg', false];
        yield 'prefix without a dash' => [$inside, 'storage', '.0123456789abcdef', false];
        yield 'pattern in the middle of a name' => [$inside, 'storage', 'photo.0123456789abcdef-1.jpg', false];
        yield 'stored image' => [$inside, 'storage', 'new_v1.jpg', false];
        yield 'image in input' => [$inside, 'input', 'landscape.jpg', false];
    }

    #[DataProvider('symlinks')]
    public function testKeepsASymlinkNamedLikeAPartialFileAndItsTarget(string $targetName, string $linkName): void
    {
        [$storage, $input] = StorageLayout::create($this->files, 'input inside storage');
        $target = $this->files->withContent('outside', $targetName);
        $link = $storage . '/' . $linkName;
        symlink($target, $link);

        $this->runConsole($storage, $input);

        $this->assertSame([true, true], [is_link($link), file_exists($target)]);
    }

    /**
     * One row is one symlink in the storage directory: the name of its target outside it and of the link.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function symlinks(): iterable
    {
        yield 'link to a file outside' => ['outside.jpg', '.aaaaaaaaaaaaaaaa-link.jpg'];
    }

    /**
     * @return array{int, string}
     */
    private function runConsole(string $storage, string $input): array
    {
        $this->useTemporaryDirectories($storage, $input);
        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:storage:remove-partials'));

        return [$tester->execute([]), $tester->getDisplay()];
    }
}
