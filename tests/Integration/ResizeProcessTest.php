<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Infrastructure\Cli\ResizeCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Tests\Support\CliResizeData;
use Tests\Support\CliResizeHelpers;
use Tests\Support\RunsConsoleProcess;
use Tests\Support\TestFiles;

/**
 * bin/console as a process, in an environment of its own: a temporary storage and input directory, debug on.
 */
final class ResizeProcessTest extends TestCase
{
    use CliResizeHelpers;
    use RunsConsoleProcess;

    private TestFiles $files;
    private string $storage;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->storage = self::createStorage($this->files);
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('storingArguments')]
    public function testStoresTheImageCroppedToTheFrame(string $source, int $size, array $arguments, int $width, int $height): void
    {
        self::sourceImage($this->files, $source, $size);

        [$exitCode, $output, $errors] = $this->runConsole($arguments);

        $stored = self::storedFiles($this->storage);
        $this->assertSame([Command::SUCCESS, '', 'Stored ' . basename($stored[0] ?? '') . "\n"], [$exitCode, $errors, $output]);
        $this->assertCount(1, $stored);
        $dimensions = getimagesize($stored[0]);
        $this->assertNotFalse($dimensions);
        $this->assertSame([$width, $height], [$dimensions[0], $dimensions[1]]);
    }

    /**
     * @return iterable<string, array{string, int, list<string>, int, int}>
     */
    public static function storingArguments(): iterable
    {
        yield 'long option names' => ['photo.png', 150, ['--file=photo.png', '--service=local', '--mw=60', '--mh=40', '--output=thumbnail'], 60, 40];
        yield 'short option names' => ['photo.png', 150, ['-f', 'photo.png', '-s', 'local', '--mw', '60', '--mh', '40', '-o', 'thumbnail'], 60, 40];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('unknownOption')]
    public function testAnUnknownOptionIsRejectedBySymfonyAndStoresNothing(array $arguments, string $unknown): void
    {
        [$exitCode, $output, $errors] = $this->runConsole($arguments);

        $this->assertSame([Command::FAILURE, ''], [$exitCode, $output]);
        $this->assertStringContainsString($unknown, $errors);
        $this->assertSame([], self::storedFiles($this->storage));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function unknownOption(): iterable
    {
        yield 'old short flag' => [['--file=photo.png', '-d', 'dropbox'], '-d'];
    }

    /**
     * @param array<string, string> $options
     * @param array<string, string> $environment
     */
    #[DataProviderExternal(CliResizeData::class, 'dropboxFailure')]
    public function testADropboxFailureIsOneLineOnStderr(int $size, array $options, array $environment): void
    {
        self::sourceImage($this->files, $options['--file'], $size);

        [$exitCode, $output, $errors] = $this->runConsole($this->tokensOf($options), $environment);

        $this->assertSame([ResizeCommand::EXIT_FAILURE, ''], [$exitCode, $output]);
        $this->assertCount(1, self::lines($errors));
    }

    /**
     * @param array<string, string> $options
     * @param array<string, string> $environment
     */
    #[DataProviderExternal(CliResizeData::class, 'dropboxFailureLog')]
    public function testADropboxFailureLogsTheDetailsWithoutTheToken(int $size, array $options, array $environment, string $logEntry, int $prefixLength): void
    {
        self::sourceImage($this->files, $options['--file'], $size);
        $logBefore = $this->cliLog();
        $token = $environment['DROPBOX_ACCESS_TOKEN'];

        $this->runConsole($this->tokensOf($options), $environment);

        $logged = substr($this->cliLog(), strlen($logBefore));
        $this->assertStringContainsString($logEntry, $logged);
        $this->assertStringNotContainsString($token, $logged);
        $this->assertStringNotContainsString(substr($token, 0, $prefixLength), $logged);
    }

    /**
     * @param array<string, string> $options
     * @return list<string>
     */
    private function tokensOf(array $options): array
    {
        return array_map(static fn(string $name, string $value): string => $name . '=' . $value, array_keys($options), $options);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{int, string, string}
     */
    private function runConsole(array $arguments, array $environment = []): array
    {
        return $this->runConsoleProcess(
            ['app:image:resize', ...$arguments],
            ['STORAGE_DIR' => $this->storage, 'INPUT_DIR' => self::inputDirectory($this->files), ...$environment],
        );
    }

    private function cliLog(): string
    {
        $path = dirname(__DIR__, 2) . '/var/log/cli.log';

        return is_file($path) ? (string) file_get_contents($path) : '';
    }
}
