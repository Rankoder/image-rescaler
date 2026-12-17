<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Tests\Support\RunsConsoleProcess;
use Tests\Support\StorageLayout;
use Tests\Support\TestFiles;

/**
 * bin/console app:storage:* as a process, in an environment of its own: a temporary storage and input directory.
 */
final class StorageProcessTest extends TestCase
{
    use RunsConsoleProcess;

    private TestFiles $files;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    #[DataProvider('commands')]
    public function testRemovesTheFileTheCommandIsAfter(string $command, string $name, string $output): void
    {
        ['storage' => $storage, 'input' => $input] = StorageLayout::create($this->files, 'input inside storage');
        $path = $this->files->withContent('content', 'storage/' . $name);

        [$exitCode, $stdout, $errors] = $this->runConsole($command, $storage, $input);

        $this->assertSame([Command::SUCCESS, $output, '', false], [$exitCode, $stdout, $errors, file_exists($path)]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function commands(): iterable
    {
        yield 'remove-partials' => ['app:storage:remove-partials', '.0123456789abcdef-old_v1.jpg', ''];
        yield 'clean' => ['app:storage:clean', 'new_v1.jpg', "Removed 1 file.\n"];
    }

    /**
     * @return array{int, string, string}
     */
    private function runConsole(string $command, string $storage, string $input): array
    {
        return $this->runConsoleProcess([$command], ['STORAGE_DIR' => $storage, 'INPUT_DIR' => $input]);
    }
}
