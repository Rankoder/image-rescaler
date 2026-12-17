<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Tests\Support\AppTestCase;
use Tests\Support\SpyLogger;
use Tests\Support\TestFiles;

/**
 * app:storage:clean and app:storage:remove-partials through the kernel.
 */
final class StorageCommandsTest extends AppTestCase
{
    private const string CLEAN = 'app:storage:clean';
    private const string REMOVE_PARTIALS = 'app:storage:remove-partials';

    /**
     * @return iterable<string, array{string}>
     */
    public static function commands(): iterable
    {
        yield 'remove-partials' => [self::REMOVE_PARTIALS];
        yield 'clean' => [self::CLEAN];
    }

    /**
     * A sample image would come back after clean, so none is used here.
     *
     * @return iterable<string, array{string, string, bool, 3?: string}> the command, the file, whether it goes, and the input directory
     */
    public static function files(): iterable
    {
        yield 'clean: stored image' => [self::CLEAN, 'storage/new_v1.jpg', true];
        yield 'clean: partial file in storage' => [self::CLEAN, 'storage/.0123456789abcdef-old_v1.jpg', true];
        yield 'clean: placeholder in storage' => [self::CLEAN, 'storage/.gitkeep', false];
        yield 'clean: lock file in storage' => [self::CLEAN, 'storage/.lock', true];
        yield 'clean: added image' => [self::CLEAN, 'storage/input/holiday.jpg', true];
        yield 'clean: partial file in input' => [self::CLEAN, 'storage/input/.fedcba9876543210-old.jpg', true];
        yield 'clean: lock file in input' => [self::CLEAN, 'storage/input/.lock', false];
        yield 'clean: placeholder in input' => [self::CLEAN, 'storage/input/.gitkeep', false];
        yield 'remove-partials: partial in storage' => [self::REMOVE_PARTIALS, 'storage/.0123456789abcdef-old_v1.jpg', true];
        yield 'remove-partials: partial in input inside storage' => [self::REMOVE_PARTIALS, 'storage/input/.fedcba9876543210-old.jpg', true];
        yield 'remove-partials: partial in input outside storage' => [self::REMOVE_PARTIALS, 'photos/.fedcba9876543210-old.jpg', true, 'photos'];
        yield 'remove-partials: partial in input next to storage2' => [self::REMOVE_PARTIALS, 'storage2/.fedcba9876543210-old.jpg', true, 'storage2'];
        yield 'remove-partials: lock file' => [self::REMOVE_PARTIALS, 'storage/input/.lock', false];
        yield 'remove-partials: placeholder' => [self::REMOVE_PARTIALS, 'storage/.gitkeep', false];
        yield 'remove-partials: prefix too short' => [self::REMOVE_PARTIALS, 'storage/.1234-photo.jpg', false];
        yield 'remove-partials: prefix in upper case' => [self::REMOVE_PARTIALS, 'storage/.0123456789ABCDEF-photo.jpg', false];
        yield 'remove-partials: prefix without a dash' => [self::REMOVE_PARTIALS, 'storage/.0123456789abcdef', false];
        yield 'remove-partials: pattern in the middle of a name' => [self::REMOVE_PARTIALS, 'storage/photo.0123456789abcdef-1.jpg', false];
        yield 'remove-partials: stored image' => [self::REMOVE_PARTIALS, 'storage/new_v1.jpg', false];
        yield 'remove-partials: image in input' => [self::REMOVE_PARTIALS, 'storage/input/landscape.jpg', false];
    }

    #[DataProvider('files')]
    public function testRemovesOnlyTheFilesTheCommandIsAfter(string $command, string $file, bool $isRemoved, string $input = 'storage/input'): void
    {
        $this->useDirectories('storage', $input);
        $path = $this->files->add($file, 'content');

        [$exitCode] = $this->console($command);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame($isRemoved, !file_exists($path));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function symlinks(): iterable
    {
        yield 'clean: link to a file outside' => [self::CLEAN, 'link.jpg', true];
        yield 'remove-partials: link to a file outside' => [self::REMOVE_PARTIALS, '.aaaaaaaaaaaaaaaa-link.jpg', false];
    }

    #[DataProvider('symlinks')]
    public function testASymlinkGoesAsALinkAndItsTargetAndTheSubdirectoriesStay(string $command, string $link, bool $isRemoved): void
    {
        $target = $this->files->add('outside.jpg', 'outside');
        mkdir($this->storage . '/archive', 0o777, true);
        symlink($target, $this->storage . '/' . $link);

        $this->console($command);

        $this->assertSame($isRemoved, !is_link($this->storage . '/' . $link));
        $this->assertFileExists($target);
        $this->assertDirectoryExists($this->storage . '/archive');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function inputsOutsideStorage(): iterable
    {
        yield 'a separate directory' => ['photos'];
        yield 'a sibling whose name starts like the storage' => ['storage2'];
    }

    #[DataProvider('inputsOutsideStorage')]
    public function testCleanLeavesAnInputDirectoryOutsideTheStorageAloneAndSaysSo(string $input): void
    {
        $this->useDirectories('storage', $input);
        $stored = $this->files->add('storage/new_v1.jpg', 'stored');
        $this->files->add($input . '/holiday.jpg', 'holiday');

        [$exitCode, $output] = $this->console(self::CLEAN);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame("Removed 1 file.\nThe input directory is outside the storage directory and was left as it is.\n", $output);
        $this->assertFileDoesNotExist($stored);
        $this->assertSame(['holiday.jpg'], array_map('basename', glob($this->input . '/*') ?: []));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function directoriesToRestore(): iterable
    {
        yield 'files in both directories' => [['storage/new_v1.jpg', 'storage/other_v1.jpg', 'storage/input/holiday.jpg'], "Removed 3 files.\n"];
        yield 'input directory that does not exist yet' => [['storage/new_v1.jpg'], "Removed 1 file.\n"];
    }

    /**
     * @param list<string> $files
     */
    #[DataProvider('directoriesToRestore')]
    public function testCleanPutsTheSampleImagesBackAndReportsTheRemovedFiles(array $files, string $expectedOutput): void
    {
        foreach ($files as $file) {
            $this->files->add($file, 'content');
        }
        $samples = glob(dirname(__DIR__, 2) . '/resources/images/*') ?: [];

        [$exitCode, $output] = $this->console(self::CLEAN);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame($expectedOutput, $output);
        $this->assertNotSame([], $samples);
        $this->assertSame(array_map('basename', $samples), array_map('basename', glob($this->input . '/*') ?: []));
        foreach ($samples as $sample) {
            $this->assertFileEquals($sample, $this->input . '/' . basename($sample));
        }
    }

    #[DataProvider('commands')]
    public function testAMissingDirectoryIsNotAnError(string $command): void
    {
        [$exitCode, , $errors] = $this->console($command);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame('', $errors);
    }

    #[DataProvider('commands')]
    public function testAFailureIsOneLineOnStderrWithTheDetailsInTheLog(string $command): void
    {
        $this->files->add('storage/.0123456789abcdef-x.jpg', 'content');
        $logger = new SpyLogger();

        // A directory nobody may write to: the file in it cannot be removed (as www-data, root would manage it)
        chmod($this->storage, 0o555);
        try {
            [$exitCode, $output, $errors] = $this->console($command, services: ['monolog.logger.cli' => $logger], around: TestFiles::asUnprivileged(...));
        } finally {
            chmod($this->storage, 0o755);
        }

        $this->assertSame(2, $exitCode);
        $this->assertSame('', $output);
        $this->assertCount(1, array_filter(explode("\n", $errors)));
        $this->assertSame(['error'], array_column($logger->records, 0));
        $logged = $logger->records[0][2]['exception'] ?? null;
        $this->assertInstanceOf(RuntimeException::class, $logged);
        $this->assertStringContainsString('.0123456789abcdef-x.jpg', $logged->getMessage());
    }
}
