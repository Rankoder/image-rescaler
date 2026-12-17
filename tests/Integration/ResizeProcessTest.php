<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Infrastructure\Cli\ResizeCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Tests\Support\TestFiles;

/**
 * bin/console as a process, in an environment of its own: a temporary storage and input directory, debug on.
 */
final class ResizeProcessTest extends TestCase
{
    private const string SOURCE_IMAGE = 'photo.png';
    private const int SOURCE_SIZE = 150;
    private const string OUTPUT = 'thumbnail';
    private const string STORED_FILE = 'thumbnail_v1.png';
    private const string STORED = "Stored " . self::STORED_FILE . "\n";
    private const string FAILURE = "Error: The image could not be processed or stored.\n";
    private const string SERVICE_DROPBOX = 'dropbox';
    private const string UNKNOWN_OPTION = '-d';
    private const string FRAME_WIDTH = '60';
    private const string FRAME_HEIGHT = '40';
    private const array VALID_OPTIONS = [
        '--file=' . self::SOURCE_IMAGE,
        '--mw=' . self::FRAME_WIDTH,
        '--mh=' . self::FRAME_HEIGHT,
        '--output=' . self::OUTPUT,
    ];
    private const string DROPBOX_DIRECTORY = '/Apps/image-rescaler';
    // Nothing listens on this port, so the request fails without leaving the machine
    private const string UNREACHABLE_PROXY = 'http://127.0.0.1:9';
    // Long enough that its first 15 characters, the most an exception trace shows, do not occur by chance in the log
    private const string DROPBOX_TOKEN = 'tok-7f3a91c2-secret';
    private const int TRACE_ARGUMENT_LENGTH = 15;

    private TestFiles $files;
    private string $storage;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->storage = $this->files->directory() . '/storage';
        mkdir($this->storage . '/input', 0o777, true);
        $this->files->png(self::SOURCE_SIZE, self::SOURCE_SIZE, 'storage/input/' . self::SOURCE_IMAGE);
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testStoresTheImageAndPrintsItsPath(): void
    {
        [$exitCode, $output, $errors] = $this->runConsole(self::VALID_OPTIONS);

        $this->assertSame([Command::SUCCESS, self::STORED, ''], [$exitCode, $output, $errors]);
        $this->assertFileExists($this->storage . '/' . self::STORED_FILE);
    }

    public function testAnUnknownOptionExitsWithInvalidCodeAndPrintsNothingOnStdout(): void
    {
        [$exitCode, $output, $errors] = $this->runConsole(['--file=' . self::SOURCE_IMAGE, self::UNKNOWN_OPTION, self::SERVICE_DROPBOX]);

        $this->assertSame([ResizeCommand::EXIT_INVALID, ''], [$exitCode, $output], $errors);
        $this->assertStringContainsString(self::UNKNOWN_OPTION, $errors);
    }

    public function testAFailureExitsWithFailureCodeAndLogsTheDetailsWithoutTheToken(): void
    {
        $logBefore = $this->cliLog();

        // A valid Dropbox setup, but the proxy port is closed: the request goes through the SDK and fails without network
        [$exitCode, $output, $errors] = $this->runConsole(
            [...self::VALID_OPTIONS, '--service=' . self::SERVICE_DROPBOX],
            [
                'DROPBOX_DIRECTORY' => self::DROPBOX_DIRECTORY,
                'DROPBOX_ACCESS_TOKEN' => self::DROPBOX_TOKEN,
                'HTTPS_PROXY' => self::UNREACHABLE_PROXY,
            ],
        );

        // Only the one error line: the SDK's deprecation notices stay out of stderr (the php channel is not on it)
        $this->assertSame([ResizeCommand::EXIT_FAILURE, '', self::FAILURE], [$exitCode, $output, $errors]);
        $logged = substr($this->cliLog(), strlen($logBefore));
        $this->assertStringContainsString('cli.ERROR: Resize failed', $logged);
        $this->assertStringNotContainsString(self::DROPBOX_TOKEN, $logged);
        $this->assertStringNotContainsString(substr(self::DROPBOX_TOKEN, 0, self::TRACE_ARGUMENT_LENGTH), $logged);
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
