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
use Tests\Support\StoredFiles;
use Tests\Support\TestFiles;
use Tests\Support\Wiring;
use Throwable;

final class ResizeCommandTest extends TestCase
{
    private TestFiles $outside;
    private TestFiles $files;
    private string $outputName;

    protected function setUp(): void
    {
        $this->outside = new TestFiles();
        $this->files = new TestFiles();
        $this->outputName = uniqid('cli_test_');
    }

    protected function tearDown(): void
    {
        $this->files->remove();
        $this->outside->remove();
        StoredFiles::remove($this->outputName);
    }

    public function testStoresTheImageCroppedToTheFrame(): void
    {
        $this->files->png(150, 150, 'photo.png');

        [$exitCode, $output, $errors] = $this->runCommand(['f' => 'photo.png', 'w' => '60', 'h' => '40', 'o' => $this->outputName]);

        $this->assertSame([ResizeCommand::EXIT_SUCCESS, "Stored {$this->outputName}_v1.png\n", ''], [$exitCode, $output, $errors]);
        $size = getimagesize(StoredFiles::path($this->outputName . '_v1.png'));
        $this->assertNotFalse($size);
        $this->assertSame([60, 40], [$size[0], $size[1]]);
    }

    public function testGoesThroughTheSameValidationAsTheApiAndReportsEveryError(): void
    {
        $this->files->withContent('<?php echo 1;', 'photo.jpg');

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
        $this->assertSame([], StoredFiles::matching($this->outputName));
    }

    public function testReadsOnlyFromTheInputDirectory(): void
    {
        [$exitCode, , $errors] = $this->runCommand(['f' => '../../etc/passwd', 'w' => '60', 'h' => '40', 'o' => $this->outputName]);

        $this->assertSame(ResizeCommand::EXIT_INVALID, $exitCode);
        $this->assertStringStartsWith("-f: The image does not exist in the input directory.\n", $errors);
        $this->assertSame([], StoredFiles::matching($this->outputName));
    }

    public function testRejectsASymlinkPointingOutsideTheInputDirectory(): void
    {
        $target = $this->outside->jpeg(150, 150, 'secret.jpg');
        symlink($target, $this->files->directory() . '/link.jpg');

        [$exitCode, $output, $errors] = $this->runCommand(['f' => 'link.jpg', 'w' => '60', 'h' => '40', 'o' => $this->outputName]);

        $this->assertSame(ResizeCommand::EXIT_INVALID, $exitCode);
        $this->assertSame('', $output);
        $this->assertSame("-f: The image does not exist in the input directory.\n" . ResizeCommand::USAGE . "\n", $errors);
        $this->assertStringNotContainsString($target, $errors);
        $this->assertSame([], StoredFiles::matching($this->outputName));
    }

    public function testRejectsAFileWhoseNameIsNotAPlainImageInTheDirectory(): void
    {
        $this->files->jpeg(150, 150, '.0123-hidden.jpg');

        [$exitCode, , $errors] = $this->runCommand(['f' => '.0123-hidden.jpg', 'w' => '60', 'h' => '40']);

        $this->assertSame(ResizeCommand::EXIT_INVALID, $exitCode);
        $this->assertStringStartsWith("-f: The image does not exist in the input directory.\n", $errors);
    }

    public function testLogsUnexpectedFailuresAndExitsWithFailureCode(): void
    {
        $this->files->png(150, 150, 'photo.png');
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
        $this->assertSame([], StoredFiles::matching($this->outputName));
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

        $resizeAndStoreImage = Wiring::resizeAndStoreImage(
            processor: $processor,
            library: new InputDirectory($this->files->directory(), new ExclusiveCopy(), new NameRule()),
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
