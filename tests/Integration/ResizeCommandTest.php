<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageProcessor;
use App\Infrastructure\Cli\ResizeCommand;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Tests\Support\AppTestCase;
use Tests\Support\SharedData;
use Tests\Support\TestFiles;

/**
 * app:image:resize through the kernel.
 */
final class ResizeCommandTest extends AppTestCase
{
    /**
     * Each row names the options, the options reported wrong, and the file it leaves in the input directory.
     *
     * @return iterable<string, array{array<string, string>, list<string>, string, string}>
     */
    public static function rejectedOptions(): iterable
    {
        yield 'no file' => [['--mw' => '60', '--mh' => '40', '--output' => 'thumbnail'], ['--file'], 'notes.txt', 'not an image'];
        yield 'negative frame side' => [['--file' => 'notes.txt', '--mw' => '-1', '--mh' => '40'], ['--file', '--mw'], 'notes.txt', 'not an image'];
        yield 'every option wrong at once' => [
            ['--file' => 'fake.jpg', '--mw' => '39', '--service' => 'ftp', '--output' => 'thumb.png'],
            ['--file', '--mw', '--mh', '--service', '--output'],
            'fake.jpg',
            '<?php echo 1;',
        ];
        foreach (SharedData::undecodableImages() as $label => [$name, $content]) {
            yield $label => [['--file' => $name, '--mw' => '60', '--mh' => '40'], ['--file'], $name, $content];
        }
    }

    /**
     * @param array<string, string> $options
     * @param list<string> $wrongFlags
     */
    #[DataProvider('rejectedOptions')]
    public function testRejectsTheWrongOptionsWithOneLineEachAndStoresNothing(array $options, array $wrongFlags, string $fileName, string $content): void
    {
        $this->files->add('storage/input/' . $fileName, $content);

        [$exitCode, $output, $errors] = $this->console('app:image:resize', $options);

        $lines = array_values(array_filter(explode("\n", $errors)));
        $usage = array_pop($lines);
        $this->assertSame(ResizeCommand::EXIT_INVALID, $exitCode);
        $this->assertSame('', $output);
        $this->assertSame($wrongFlags, array_map(static fn(string $line): string => (string) strstr($line, ':', true), $lines));
        $this->assertStringStartsWith('Usage: ', (string) $usage);
        $this->assertSame([], $this->storedFiles());
    }

    public function testABrokenLogDoesNotChangeTheFailureExitCode(): void
    {
        $this->files->add('storage/input/photo.png', TestFiles::image('png'));
        $failingProcessor = new readonly class implements ImageProcessor {
            public function cover(string $sourcePath, int $width, int $height, ImageFormat $format): string
            {
                throw new Error();
            }

            public function reencode(string $sourcePath, ImageFormat $format): string
            {
                throw new Error();
            }
        };
        $unwritableLog = new class extends AbstractLogger {
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException();
            }
        };

        [$exitCode, $output, $errors] = $this->console(
            'app:image:resize',
            ['--file' => 'photo.png', '--mw' => '60', '--mh' => '40', '--output' => 'thumbnail'],
            [ImageProcessor::class => $failingProcessor, 'monolog.logger.cli' => $unwritableLog],
        );

        $this->assertSame(ResizeCommand::EXIT_FAILURE, $exitCode);
        $this->assertSame('', $output);
        $this->assertCount(1, array_filter(explode("\n", $errors)));
    }
}
