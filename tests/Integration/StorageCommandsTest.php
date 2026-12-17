<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProviderExternal;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\AsUnprivilegedUser;
use Tests\Support\SpyLogger;
use Tests\Support\StorageCommandData;
use Tests\Support\StorageCommandTestCase;
use Tests\Support\StorageLayout;

/**
 * What app:storage:remove-partials and app:storage:clean do alike when a directory is missing or the disk fails.
 */
final class StorageCommandsTest extends StorageCommandTestCase
{
    #[DataProviderExternal(StorageCommandData::class, 'missingDirectories')]
    public function testAMissingDirectoryIsNotAnError(string $command, string $storage, string $input): void
    {
        $this->useTemporaryDirectories($this->files->directory() . '/' . $storage, $this->files->directory() . '/' . $input);

        $tester = $this->tester($command);

        $this->assertSame(Command::SUCCESS, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertSame('', $tester->getErrorOutput());
    }

    #[DataProviderExternal(StorageCommandData::class, 'failures')]
    public function testAFailureIsOneLineOnStderrWithTheDetailsInTheLog(string $command, string $name): void
    {
        $directories = StorageLayout::create($this->files);
        $this->files->withContent('content', 'storage/' . $name);
        $this->useTemporaryDirectories($directories['storage'], $directories['input']);
        $logger = new SpyLogger();
        $tester = $this->tester($command, $logger);

        // A directory nobody may write to: the file in it cannot be removed (as www-data, root would manage it)
        chmod($directories['storage'], 0o555);
        try {
            $exitCode = AsUnprivilegedUser::run(fn(): int => $tester->execute([], ['capture_stderr_separately' => true]));
        } finally {
            chmod($directories['storage'], 0o755);
        }

        $this->assertSame([2, ''], [$exitCode, $tester->getDisplay()]);
        $this->assertCount(1, array_filter(explode("\n", $tester->getErrorOutput())));
        $this->assertSame(['error'], array_column($logger->records, 0));
        $logged = $logger->records[0][2]['exception'] ?? null;
        $this->assertInstanceOf(RuntimeException::class, $logged);
        $this->assertStringContainsString($name, $logged->getMessage());
    }

    private function tester(string $command, ?SpyLogger $logger = null): CommandTester
    {
        // Boot once: a second boot would replace the container and drop the override below
        $application = new Application(self::bootKernel());
        if ($logger !== null) {
            self::getContainer()->set('monolog.logger.cli', $logger);
        }

        return new CommandTester($application->find($command));
    }
}
