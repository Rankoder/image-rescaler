<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The base of the tests: a test directory of their own, removed afterwards, with STORAGE_DIR at its storage/ and
 * INPUT_DIR at storage/input/. Neither directory is created; adding a file there creates it.
 */
abstract class AppTestCase extends KernelTestCase
{
    protected TestFiles $files;
    protected string $storage;
    protected string $input;

    /** @var array{array<mixed>, array<mixed>} */
    private array $environmentBeforeTest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->environmentBeforeTest = [$_ENV, $_SERVER];
        $this->files = new TestFiles();
        $this->useDirectories('storage', 'storage/input');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        [$_ENV, $_SERVER] = $this->environmentBeforeTest;
        $this->files->remove();
    }

    protected function useDirectories(string $storage, string $input): void
    {
        $this->storage = $this->files->directory() . '/' . $storage;
        $this->input = $this->files->directory() . '/' . $input;
        $this->setEnvironment(['STORAGE_DIR' => $this->storage, 'INPUT_DIR' => $this->input]);
    }

    /**
     * Takes effect when the kernel boots next.
     *
     * @param array<string, string> $variables
     */
    protected function setEnvironment(array $variables): void
    {
        foreach ($variables as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }

    /**
     * @return list<string> what lies in the storage directory besides the input directory, partial files included
     */
    protected function storedFiles(): array
    {
        return is_dir($this->storage) ? array_values(array_diff(scandir($this->storage) ?: [], ['.', '..', basename($this->input)])) : [];
    }

    /**
     * @param array<string, string> $input
     * @param array<string, object> $services replaced in the container
     * @param ?callable(callable(): int): int $around runs the command, e.g. TestFiles::asUnprivileged(...)
     * @return array{int, string, string} the exit code, the output and the error output
     */
    protected function console(string $command, array $input = [], array $services = [], ?callable $around = null): array
    {
        // Boot once: a second boot would replace the container and drop the services
        $application = new Application(self::bootKernel());
        foreach ($services as $id => $service) {
            self::getContainer()->set($id, $service);
        }
        $tester = new CommandTester($application->find($command));
        $run = static fn(): int => $tester->execute($input, ['capture_stderr_separately' => true]);

        return [$around === null ? $run() : $around($run), $tester->getDisplay(), $tester->getErrorOutput()];
    }

    /**
     * bin/console as a process: the cli_test kernel with debug on, the directories of the test and only the given
     * variables besides.
     *
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{int, string, string} the exit code, stdout and stderr
     */
    protected function consoleProcess(array $arguments, array $environment = []): array
    {
        return self::runProcesses(
            [[PHP_BINARY, dirname(__DIR__, 2) . '/bin/console', ...$arguments]],
            ['PATH' => (string) getenv('PATH'), 'APP_ENV' => 'cli_test', 'APP_DEBUG' => '1', 'STORAGE_DIR' => $this->storage, 'INPUT_DIR' => $this->input, ...$environment],
        )[0];
    }

    /**
     * Starts every command before it waits for any.
     *
     * @param list<list<string>> $commands
     * @param ?array<string, string> $environment null inherits the environment of the tests
     * @return list<array{int, string, string}> the exit code, stdout and stderr of each
     */
    protected static function runProcesses(array $commands, ?array $environment = null): array
    {
        $started = array_map(static function (array $command) use ($environment): array {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
            self::assertIsResource($process);

            return [$process, $pipes];
        }, $commands);

        return array_map(static function (array $running): array {
            [$process, $pipes] = $running;
            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);

            return [proc_close($process), $output, $errors];
        }, $started);
    }
}
