<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageProcessor;
use App\Infrastructure\Cli\ResizeCommand;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Stringable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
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

    private const string SOURCE_IMAGE = 'photo.png';
    private const int SOURCE_SIZE = 150;
    private const string INVALID_IMAGE = 'fake.jpg';
    private const string OUTSIDE_INPUT = '../../etc/passwd';
    private const string OUTPUT = 'thumbnail';
    private const string STORED_FILE = 'thumbnail_v1.png';
    private const string STORED = "Stored " . self::STORED_FILE . "\n";
    private const string FRAME_WIDTH = '60';
    private const string FRAME_HEIGHT = '40';
    private const string SERVICE_LOCAL = 'local';
    private const string SERVICE_FTP = 'ftp';
    private const string TOO_NARROW = '39';
    private const string PROCESSING_FAILURE = 'GD crashed';
    private const string UNWRITABLE_LOG = 'Cannot open cli.log';
    private const string FAILURE = "Error: The image could not be processed or stored.\n";
    private const string USAGE = "Usage: bin/console app:image:resize [-f|--file FILE] [--mw MW] [--mh MH] [-s|--service SERVICE] [-o|--output OUTPUT]\n";
    private const array VALID_OPTIONS = [
        '--file' => self::SOURCE_IMAGE,
        '--mw' => self::FRAME_WIDTH,
        '--mh' => self::FRAME_HEIGHT,
        '--output' => self::OUTPUT,
    ];

    private TestFiles $files;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new TestFiles();
        $storage = $this->files->directory() . '/storage';
        mkdir($storage . '/input', 0o777, true);
        $this->useTemporaryDirectories($storage, $storage . '/input');
        $this->files->png(self::SOURCE_SIZE, self::SOURCE_SIZE, 'storage/input/' . self::SOURCE_IMAGE);
        $this->files->withContent('<?php echo 1;', 'storage/input/' . self::INVALID_IMAGE);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->restoreTemporaryDirectories();
        $this->files->remove();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function storingOptions(): iterable
    {
        yield 'long option names' => [self::VALID_OPTIONS];
        yield 'short option names' => [['-f' => self::SOURCE_IMAGE, '-s' => self::SERVICE_LOCAL, '--mw' => self::FRAME_WIDTH, '--mh' => self::FRAME_HEIGHT, '-o' => self::OUTPUT]];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('storingOptions')]
    public function testStoresTheImageCroppedToTheFrame(array $options): void
    {
        [$exitCode, $output, $errors] = $this->runResize($options);

        $this->assertSame([Command::SUCCESS, self::STORED, ''], [$exitCode, $output, $errors]);
        $size = getimagesize($this->files->directory() . '/storage/' . self::STORED_FILE);
        $this->assertNotFalse($size);
        $this->assertSame([(int) self::FRAME_WIDTH, (int) self::FRAME_HEIGHT], [$size[0], $size[1]]);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function rejectedOptions(): iterable
    {
        yield 'file outside the input directory' => [
            ['--file' => self::OUTSIDE_INPUT] + self::VALID_OPTIONS,
            "--file: The image does not exist in the input directory.\n" . self::USAGE,
        ];
        yield 'every option wrong at once' => [
            ['--file' => self::INVALID_IMAGE, '--mw' => self::TOO_NARROW, '--service' => self::SERVICE_FTP, '--output' => self::OUTPUT],
            "--file: The file is not a JPEG, PNG or WebP image.\n"
            . "--mw: max_width must be between 40 and 5000.\n"
            . "--mh: max_height is required.\n"
            . "--service: service must be one of: local, s3, dropbox.\n"
            . self::USAGE,
        ];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('rejectedOptions')]
    public function testRejectsInvalidOptionsWithOneLineEachAndStoresNothing(array $options, string $expectedErrors): void
    {
        [$exitCode, $output, $errors] = $this->runResize($options);

        $this->assertSame([ResizeCommand::EXIT_INVALID, '', $expectedErrors], [$exitCode, $output, $errors]);
        $this->assertSame([], $this->storedFiles());
    }

    /**
     * @return iterable<string, array{LoggerInterface}>
     */
    public static function failureLogs(): iterable
    {
        yield 'log can be written' => [new SpyLogger()];
        yield 'log cannot be written' => [self::unwritableLog()];
    }

    #[DataProvider('failureLogs')]
    public function testAFailureExitsWithFailureCodeAndOneErrorLine(LoggerInterface $logger): void
    {
        [$exitCode, $output, $errors] = $this->runResize(
            self::VALID_OPTIONS,
            processor: $this->failingProcessor(new Error(self::PROCESSING_FAILURE)),
            logger: $logger,
        );

        $this->assertSame([ResizeCommand::EXIT_FAILURE, '', self::FAILURE], [$exitCode, $output, $errors]);
        $this->assertSame([], $this->storedFiles());
    }

    public function testLogsTheFailureWithItsException(): void
    {
        $thrown = new Error(self::PROCESSING_FAILURE . ' in /var/www/html/storage/secret');
        $logger = new SpyLogger();

        $this->runResize(self::VALID_OPTIONS, processor: $this->failingProcessor($thrown), logger: $logger);

        $this->assertCount(1, $logger->records);
        $this->assertSame([LogLevel::ERROR, $thrown], [$logger->records[0][0], $logger->records[0][2]['exception']]);
    }

    private static function unwritableLog(): LoggerInterface
    {
        return new class (self::UNWRITABLE_LOG) extends AbstractLogger {
            public function __construct(private readonly string $failure) {}

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException($this->failure);
            }
        };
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
    ): array {
        // Boot once: a second boot would replace the container and drop the overrides below
        $application = new Application(self::bootKernel());
        $container = self::getContainer();
        if ($processor !== null) {
            $container->set(ImageProcessor::class, $processor);
        }
        if ($logger !== null) {
            $container->set('monolog.logger.cli', $logger);
        }

        $tester = new CommandTester($application->find('app:image:resize'));
        $exitCode = $tester->execute($options, ['capture_stderr_separately' => true]);

        return [$exitCode, $tester->getDisplay(), $tester->getErrorOutput()];
    }

    /**
     * Files directly in the storage directory, not in the input directory next to them.
     *
     * @return list<string>
     */
    private function storedFiles(): array
    {
        return array_values(array_filter(glob($this->files->directory() . '/storage/*') ?: [], 'is_file'));
    }
}
