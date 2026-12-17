<?php

declare(strict_types=1);

namespace Tests\Integration;

use Symfony\Component\Console\Command\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StorageCommandTestCase;
use Tests\Support\StorageLayout;

/**
 * app:storage:remove-partials through the Symfony console, in a temporary storage and input directory.
 */
final class RemovePartialsCommandTest extends StorageCommandTestCase
{
    #[DataProvider('files')]
    public function testRemovesOnlyThePartialFilesLyingDirectlyInTheTwoDirectories(string $layout, string $directory, string $name, bool $isRemoved): void
    {
        $directories = StorageLayout::create($this->files, $layout);
        $path = $directories[$directory] . '/' . $name;
        file_put_contents($path, 'content');

        [$exitCode, $output] = $this->runConsole('app:storage:remove-partials', $directories['storage'], $directories['input']);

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
        ['storage' => $storage, 'input' => $input] = StorageLayout::create($this->files, 'input inside storage');
        $target = $this->files->withContent('outside', $targetName);
        $link = $storage . '/' . $linkName;
        symlink($target, $link);

        $this->runConsole('app:storage:remove-partials', $storage, $input);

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
}
