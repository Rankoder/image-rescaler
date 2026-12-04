<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Application\Validation\NameRule;
use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageProcessor;
use App\Infrastructure\Cli\ResizeCommand;
use App\Infrastructure\Helpers\ExclusiveCopy;
use App\Infrastructure\Adapters\Filesystem\InputDirectory;
use Error;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Stringable;
use Tests\Support\TestFiles;
use Tests\Support\Wiring;
use Throwable;

final class ResizeCommandTest extends TestCase
{
    private TestFiles $files;
    private Wiring $wiring;
    private string $outputName;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->wiring = Wiring::forDirectory($this->files->directory());
        $this->outputName = uniqid('cli_test_');
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testStoresTheImageCroppedToTheFrame(): void
    {
        $this->files->png(150, 150, 'storage/input/photo.png');

        [$exitCode, $output, $errors] = $this->runCommand(['f' => 'photo.png', 'w' => '60', 'h' => '40', 'o' => $this->outputName]);

        $this->assertSame([ResizeCommand::EXIT_SUCCESS, "Stored {$this->outputName}_v1.png\n", ''], [$exitCode, $output, $errors]);
        $size = getimagesize($this->wiring->storedPath($this->outputName . '_v1.png'));
        $this->assertNotFalse($size);
        $this->assertSame([60, 40], [$size[0], $size[1]]);
    }

    public function testGoesThroughTheSameValidationAsTheApiAndReportsEveryError(): void
    {
        $this->files->withContent('<?php echo 1;', 'storage/input/photo.jpg');

        [$exitCode, $output, $errors] = $this->runCommand(['f' => 'photo.jpg', 'w' => '39', 's' => 'ftp', 'o' => $this->outputName]);

        $this->assertSame(ResizeCommand::EXIT_INVALID, $exitCode);
        $this->assertSame('', $output);
        $this->assertSame(
            "-f: The file is not a JPEG, PNG or WebP image.\n"
            . "-w: max_width must be between 40 and 5000.\n"
            . "-h: max_height is required.\n"
            . "-s: service must be one of: local, s3, dropbox.\n"
            . ResizeCommand::USAGE . "\n",
            $errors,
        );
        $this->assertSame([], $this->wiring->storedMatching($this->outputName));
    }

    public function testReadsOnlyFromTheInputDirectory(): void
    {
        [$exitCode, , $errors] = $this->runCommand(['f' => '../../etc/passwd', 'w' => '60', 'h' => '40', 'o' => $this->outputName]);

        $this->assertSame(ResizeCommand::EXIT_INVALID, $exitCode);
        $this->assertStringStartsWith("-f: The image does not exist in the input directory.\n", $errors);
        $this->assertSame([], $this->wiring->storedMatching($this->outputName));
    }

    public function testLogsUnexpectedFailuresAndExitsWithFailureCode(): void
    {
        $this->files->png(150, 150, 'storage/input/photo.png');
        $thrown = new Error('GD crashed in /var/www/html/storage/secret');
        $processor = new readonly class ($thrown) implements ImageProcessor {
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
        $logger = $this->spyLogger();

        [$exitCode, $output, $errors] = $this->runCommand(
            ['f' => 'photo.png', 'w' => '60', 'h' => '40', 'o' => $this->outputName],
            processor: $processor,
            logger: $logger,
        );

        $this->assertSame(ResizeCommand::EXIT_FAILURE, $exitCode);
        $this->assertSame('', $output);
        $this->assertSame("Error: The image could not be processed or stored.\n", $errors);
        $this->assertSame([[LogLevel::ERROR, 'Resize failed', ['exception' => $thrown]]], $logger->records);
        $this->assertSame([], $this->wiring->storedMatching($this->outputName));
    }

    /**
     * @param array<string, string> $options
     * @return array{int, string, string}
     */
    private function runCommand(
        array $options,
        ?ImageProcessor $processor = null,
        LoggerInterface $logger = new NullLogger(),
    ): array {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        $this->assertNotFalse($output);
        $this->assertNotFalse($errors);

        $resizeAndStoreImage = $this->wiring->resizeAndStoreImage(
            processor: $processor,
            library: new InputDirectory($this->wiring->config()->inputDirectory, new ExclusiveCopy(), new NameRule()),
        );
        $exitCode = (new ResizeCommand($resizeAndStoreImage, $logger))->run($options, $output, $errors);

        rewind($output);
        rewind($errors);

        return [$exitCode, (string) stream_get_contents($output), (string) stream_get_contents($errors)];
    }

    /**
     * @return AbstractLogger&object{records: list<array{mixed, string, array<string, mixed>}>}
     */
    private function spyLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<string, mixed>}> */
            public array $records = [];

            /**
             * @param array<string, mixed> $context
             */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
    }
}
