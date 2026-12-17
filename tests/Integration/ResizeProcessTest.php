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
use Tests\Support\TestFiles;

/**
 * bin/console as a process, in an environment of its own: a temporary storage and input directory, debug on.
 */
final class ResizeProcessTest extends TestCase
{
    use CliResizeHelpers;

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
        yield 'long option names' => [
            'photo.png', 150,
            ['--file=photo.png', '--service=local', '--mw=60', '--mh=40', '--output=thumbnail'],
            60, 40,
        ];
        yield 'short option names' => [
            'photo.png', 150,
            ['-f', 'photo.png', '-s', 'local', '--mw', '60', '--mh', '40', '-o', 'thumbnail'],
            60, 40,
        ];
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
     */
    #[DataProviderExternal(CliResizeData::class, 'dropboxFailure')]
    public function testADropboxFailureIsOneLineOnStderr(int $size, array $options, string $directory, string $token, string $proxy, string $logEntry, int $prefixLength): void
    {
        self::sourceImage($this->files, $options['--file'], $size);

        [$exitCode, $output, $errors] = $this->runConsole($this->tokensOf($options), $this->dropboxEnvironment($directory, $token, $proxy));

        $this->assertSame([ResizeCommand::EXIT_FAILURE, ''], [$exitCode, $output]);
        $this->assertCount(1, self::lines($errors));
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProviderExternal(CliResizeData::class, 'dropboxFailure')]
    public function testADropboxFailureLogsTheDetailsWithoutTheToken(int $size, array $options, string $directory, string $token, string $proxy, string $logEntry, int $prefixLength): void
    {
        self::sourceImage($this->files, $options['--file'], $size);
        $logBefore = $this->cliLog();

        $this->runConsole($this->tokensOf($options), $this->dropboxEnvironment($directory, $token, $proxy));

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
     * @return array<string, string>
     */
    private function dropboxEnvironment(string $directory, string $token, string $proxy): array
    {
        return [
            'DROPBOX_DIRECTORY' => $directory,
            'DROPBOX_ACCESS_TOKEN' => $token,
            'HTTPS_PROXY' => $proxy,
        ];
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{int, string, string}
     */
    private function runConsole(array $arguments, array $environment = []): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/console', 'app:image:resize', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [
                'PATH' => (string) getenv('PATH'),
                'APP_ENV' => 'cli_test',
                'APP_DEBUG' => '1',
                'STORAGE_DIR' => $this->storage,
                'INPUT_DIR' => $this->storage . '/input',
                ...$environment,
            ],
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $errors];
    }

    private function cliLog(): string
    {
        $path = dirname(__DIR__, 2) . '/var/log/cli.log';

        return is_file($path) ? (string) file_get_contents($path) : '';
    }
}
