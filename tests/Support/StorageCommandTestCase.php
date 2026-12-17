<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The base of the app:storage:* tests through the console: a test directory of its own, removed afterwards, and
 * the storage and input directories pointed at it.
 */
abstract class StorageCommandTestCase extends KernelTestCase
{
    use UsesTemporaryDirectories;

    protected TestFiles $files;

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

    /**
     * @return array{int, string} the exit code and the output
     */
    protected function runConsole(string $command, string $storage, string $input): array
    {
        $this->useTemporaryDirectories($storage, $input);
        $tester = new CommandTester((new Application(self::bootKernel()))->find($command));

        return [$tester->execute([]), $tester->getDisplay()];
    }
}
