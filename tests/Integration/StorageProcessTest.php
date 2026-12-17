<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Tests\Support\StorageLayout;
use Tests\Support\TestFiles;

/**
 * bin/console app:storage:* as a process, in an environment of its own: a temporary storage and input directory.
 */
final class StorageProcessTest extends TestCase
{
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
        [$storage, $input] = StorageLayout::create($this->files, 'input inside storage');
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
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/console', $command],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [
                'PATH' => (string) getenv('PATH'),
                'APP_ENV' => 'cli_test',
                'APP_DEBUG' => '1',
                'STORAGE_DIR' => $storage,
                'INPUT_DIR' => $input,
            ],
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $errors];
    }
}
