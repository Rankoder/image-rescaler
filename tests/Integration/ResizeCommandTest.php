<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageProcessor;
use App\Infrastructure\Cli\ResizeCommand;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\CliResizeData;
use Tests\Support\CliResizeHelpers;
use Tests\Support\TestFiles;
use Tests\Support\UndecodableImageData;
use Tests\Support\UsesTemporaryDirectories;
use Throwable;

/**
 * app:image:resize through the Symfony console, with the storage and the input directory in a temporary directory.
 */
final class ResizeCommandTest extends KernelTestCase
{
    use CliResizeHelpers;
    use UsesTemporaryDirectories;

    private TestFiles $files;
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new TestFiles();
        $this->storage = self::createStorage($this->files);
        $this->useTemporaryDirectories($this->storage, self::inputDirectory($this->files));
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->restoreTemporaryDirectories();
        $this->files->remove();
    }

    /**
     * @param array<string, string> $options
     * @param list<string> $wrongFlags
     */
    #[DataProvider('rejectedOptions')]
    public function testRejectsTheWrongOptionsWithOneLineEachAndStoresNothing(array $options, array $wrongFlags, string $fileName, string $content): void
    {
        $this->files->withContent($content, self::inputPath($fileName));

        [$exitCode, $output, $errors] = $this->runResize($options);

        $lines = self::lines($errors);
        $usage = array_pop($lines);
        $flags = array_map(static fn(string $line): string => (string) strstr($line, ':', true), $lines);
        $this->assertSame([ResizeCommand::EXIT_INVALID, '', $wrongFlags], [$exitCode, $output, $flags]);
        $this->assertStringStartsWith('Usage: ', (string) $usage);
        $this->assertSame([], self::storedFiles($this->storage));
    }

    /**
     * Each row names the file it leaves in the input directory.
     *
     * @return iterable<string, array{array<string, string>, list<string>, string, string}>
     */
    public static function rejectedOptions(): iterable
    {
        yield 'no file' => [
            ['--mw' => '60', '--mh' => '40', '--output' => 'thumbnail'],
            ['--file'],
            'notes.txt',
            'not an image',
        ];
        yield 'negative frame side' => [
            ['--file' => 'notes.txt', '--mw' => '-1', '--mh' => '40'],
            ['--file', '--mw'],
            'notes.txt',
            'not an image',
        ];
        yield 'every option wrong at once' => [
            ['--file' => 'fake.jpg', '--mw' => '39', '--service' => 'ftp', '--output' => 'thumb.png'],
            ['--file', '--mw', '--mh', '--service', '--output'],
            'fake.jpg',
            '<?php echo 1;',
        ];
    }

    #[DataProviderExternal(UndecodableImageData::class, 'images')]
    public function testAnImageThatDoesNotDecodeIsInvalidInput(string $name, string $content): void
    {
        $this->files->withContent($content, self::inputPath($name));

        [$exitCode, , $errors] = $this->runResize(['--file' => $name, '--mw' => '60', '--mh' => '40']);

        $this->assertSame(ResizeCommand::EXIT_INVALID, $exitCode);
        $this->assertStringStartsWith('--file:', $errors);
        $this->assertSame([], self::storedFiles($this->storage));
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProviderExternal(CliResizeData::class, 'validOptions')]
    public function testABrokenLogDoesNotChangeTheFailureExitCode(int $size, array $options): void
    {
        self::sourceImage($this->files, $options['--file'], $size);

        [$exitCode, $output, $errors] = $this->runResize(
            $options,
            processor: $this->failingProcessor(new Error()),
            logger: $this->unwritableLog(),
        );

        $this->assertSame([ResizeCommand::EXIT_FAILURE, ''], [$exitCode, $output]);
        $this->assertCount(1, self::lines($errors));
    }

    private function unwritableLog(): LoggerInterface
    {
        return new class extends AbstractLogger {
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException();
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
}
