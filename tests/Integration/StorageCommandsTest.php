<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Interfaces\StorageCleanup;
use App\Domain\ValueObjects\CleanupResult;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\SpyLogger;
use Tests\Support\StorageCommandData;
use Tests\Support\TestFiles;
use Tests\Support\UsesTemporaryDirectories;

/**
 * What app:storage:remove-partials and app:storage:clean do alike when a directory is missing or the disk fails.
 */
final class StorageCommandsTest extends KernelTestCase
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

    #[DataProviderExternal(StorageCommandData::class, 'commands')]
    public function testAMissingDirectoryIsNotAnError(string $command, string $storage, string $input, string $reason): void
    {
        $this->useTemporaryDirectories($this->files->directory() . '/' . $storage, $this->files->directory() . '/' . $input);

        $tester = $this->tester($command);

        $this->assertSame(Command::SUCCESS, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertSame('', $tester->getErrorOutput());
    }

    #[DataProviderExternal(StorageCommandData::class, 'commands')]
    public function testAFailureIsOneLineOnStderrWithTheDetailsInTheLog(string $command, string $storage, string $input, string $reason): void
    {
        $logger = new SpyLogger();
        $tester = $this->tester($command, new readonly class ($reason) implements StorageCleanup {
            public function __construct(private string $reason) {}

            public function removePartials(): void
            {
                throw new RuntimeException($this->reason);
            }

            public function clean(): CleanupResult
            {
                throw new RuntimeException($this->reason);
            }
        }, $logger);

        $exitCode = $tester->execute([], ['capture_stderr_separately' => true]);

        $this->assertSame([2, ''], [$exitCode, $tester->getDisplay()]);
        $this->assertCount(1, array_filter(explode("\n", $tester->getErrorOutput())));
        $this->assertSame(['error'], array_column($logger->records, 0));
        $logged = $logger->records[0][2]['exception'] ?? null;
        $this->assertInstanceOf(RuntimeException::class, $logged);
        $this->assertSame($reason, $logged->getMessage());
    }

    private function tester(string $command, ?StorageCleanup $cleanup = null, ?SpyLogger $logger = null): CommandTester
    {
        // Boot once: a second boot would replace the container and drop the overrides below
        $application = new Application(self::bootKernel());
        if ($cleanup !== null) {
            self::getContainer()->set(StorageCleanup::class, $cleanup);
            self::getContainer()->set('monolog.logger.cli', $logger);
        }

        return new CommandTester($application->find($command));
    }
}
