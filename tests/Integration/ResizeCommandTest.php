<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageProcessor;
use App\Infrastructure\Cli\ResizeCommand;
use Error;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Stringable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\SpyLogger;
use Tests\Support\TestFiles;
use Tests\Support\UsesTemporaryDirectories;
use Throwable;

/**
 * app:image:resize through the Symfony console, with the storage and the input directory in a temporary directory.
 */
final class ResizeCommandTest extends KernelTestCase
{
    use UsesTemporaryDirectories;

    private const string OUTPUT = 'thumbnail';
    private const array VALID_OPTIONS = ['--file' => 'photo.png', '--mw' => '60', '--mh' => '40', '--output' => self::OUTPUT];

    private TestFiles $files;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new TestFiles();
        $storage = $this->files->directory() . '/storage';
        mkdir($storage . '/input', 0o777, true);
        $this->useTemporaryDirectories($storage, $storage . '/input');
        $this->files->withContent('<?php echo 1;', 'storage/input/fake.jpg');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->restoreTemporaryDirectories();
        $this->files->remove();
    }

    public function testStoresTheImageCroppedToTheFrame(): void
    {
        $this->files->png(150, 150, 'storage/input/photo.png');

        [$exitCode, $output, $errors] = $this->runResize(self::VALID_OPTIONS);

        $this->assertSame([Command::SUCCESS, 'Stored thumbnail_v1.png' . "\n", ''], [$exitCode, $output, $errors]);
        $size = getimagesize($this->storedFiles()[0] ?? '');
        $this->assertNotFalse($size);
        $this->assertSame([60, 40], [$size[0], $size[1]]);
    }

    public function testReportsEveryInvalidOptionAndPrintsUsage(): void
    {
        // A non-image file, a frame side missing and the wrong one, and an unknown storage
        [$exitCode, $output, $errors] = $this->runResize(['--file' => 'fake.jpg', '--mw' => '39', '--service' => 'ftp', '--output' => self::OUTPUT]);

        $this->assertSame([ResizeCommand::EXIT_INVALID, ''], [$exitCode, $output]);
        preg_match_all('/^(--[a-z]+): .+$/m', $errors, $flags);
        $this->assertSame(['--file', '--mw', '--mh', '--service'], $flags[1]);
        $this->assertStringEndsWith(ResizeCommand::USAGE . "\n", $errors);
        $this->assertSame([], $this->storedFiles());
    }

    public function testAcceptsTheShortOptionNames(): void
    {
        $this->files->png(150, 150, 'storage/input/photo.png');

        [$exitCode, $output, $errors] = $this->runResize(['-f' => 'photo.png', '-s' => 'local', '--mw' => '60', '--mh' => '40', '-o' => self::OUTPUT]);

        $this->assertSame([Command::SUCCESS, 'Stored thumbnail_v1.png' . "\n", ''], [$exitCode, $output, $errors]);
    }

    public function testKeepsTheResultAndTheErrorLineWhenQuiet(): void
    {
        $this->files->png(150, 150, 'storage/input/photo.png');

        [$storedCode, $storedOutput] = $this->runResize(self::VALID_OPTIONS, verbosity: OutputInterface::VERBOSITY_QUIET);
        [$invalidCode, , $invalidErrors] = $this->runResize(['--file' => 'fake.jpg'], verbosity: OutputInterface::VERBOSITY_QUIET);
        [$failureCode, , $failureErrors] = $this->runResize(
            self::VALID_OPTIONS,
            processor: $this->failingProcessor(new Error('GD crashed')),
            verbosity: OutputInterface::VERBOSITY_QUIET,
        );

        $this->assertSame([Command::SUCCESS, 'Stored thumbnail_v1.png' . "\n"], [$storedCode, $storedOutput]);
        $this->assertSame(ResizeCommand::EXIT_INVALID, $invalidCode);
        $this->assertStringContainsString('--file:', $invalidErrors);
        $this->assertSame([ResizeCommand::EXIT_FAILURE, "Error: The image could not be processed or stored.\n"], [$failureCode, $failureErrors]);
    }

    public function testReadsOnlyFromTheInputDirectory(): void
    {
        [$exitCode, , $errors] = $this->runResize(['--file' => '../../etc/passwd'] + self::VALID_OPTIONS);

        $this->assertSame(ResizeCommand::EXIT_INVALID, $exitCode);
        $this->assertStringStartsWith("--file: The image does not exist in the input directory.\n", $errors);
        $this->assertSame([], $this->storedFiles());
    }

    public function testLogsUnexpectedFailuresAndExitsWithFailureCode(): void
    {
        $this->files->png(150, 150, 'storage/input/photo.png');
        $thrown = new Error('GD crashed in /var/www/html/storage/secret');
        $logger = new SpyLogger();

        [$exitCode, $output, $errors] = $this->runResize(self::VALID_OPTIONS, processor: $this->failingProcessor($thrown), logger: $logger);

        $this->assertSame([ResizeCommand::EXIT_FAILURE, '', "Error: The image could not be processed or stored.\n"], [$exitCode, $output, $errors]);
        $this->assertCount(1, $logger->records);
        $this->assertSame([LogLevel::ERROR, $thrown], [$logger->records[0][0], $logger->records[0][2]['exception']]);
        $this->assertSame([], $this->storedFiles());
    }

    public function testAFailingLogDoesNotChangeTheExitCode(): void
    {
        $this->files->png(150, 150, 'storage/input/photo.png');
        $unwritableLog = new class extends AbstractLogger {
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('Cannot open cli.log');
            }
        };

        [$exitCode, $output, $errors] = $this->runResize(
            self::VALID_OPTIONS,
            processor: $this->failingProcessor(new Error('GD crashed')),
            logger: $unwritableLog,
        );

        $this->assertSame([ResizeCommand::EXIT_FAILURE, '', "Error: The image could not be processed or stored.\n"], [$exitCode, $output, $errors]);
    }

    private function failingProcessor(Throwable $failure): ImageProcessor
    {
        return new readonly class ($failure) implements ImageProcessor {
            public function __construct(private Throwable $failure) {}

            public function cover(string $sourcePath, int $width, int $height, ImageFormat $format): string
            {
                throw $this->failure;
            }

            public function reencode(string $sourcePath, ImageFormat $format): string
            {
                throw $this->failure;
            }
        };
    }

    /**
     * @param array<string, string> $options
     * @return array{int, string, string}
     */
    private function runResize(
        array $options,
        ?ImageProcessor $processor = null,
        ?LoggerInterface $logger = null,
        int $verbosity = OutputInterface::VERBOSITY_NORMAL,
    ): array {
        // Boot once: a second boot would replace the container and drop the overrides below
        $application = new Application(self::bootKernel());
        $container = self::getContainer();
        $this->assertSame('test', $container->getParameter('kernel.environment'));
        if ($processor !== null) {
            $container->set(ImageProcessor::class, $processor);
        }
        if ($logger !== null) {
            $container->set('monolog.logger.cli', $logger);
        }

        $tester = new CommandTester($application->find('app:image:resize'));
        $exitCode = $tester->execute($options, ['capture_stderr_separately' => true, 'verbosity' => $verbosity]);

        return [$exitCode, $tester->getDisplay(), $tester->getErrorOutput()];
    }

    /**
     * @return list<string>
     */
    private function storedFiles(): array
    {
        return glob($this->files->directory() . '/storage/' . self::OUTPUT . '*') ?: [];
    }
}
