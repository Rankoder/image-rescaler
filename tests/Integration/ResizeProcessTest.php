<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Infrastructure\Cli\ResizeCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Tests\Support\TestFiles;

/**
 * bin/console as a process, in an environment of its own: a temporary storage and input directory, debug on.
 */
final class ResizeProcessTest extends TestCase
{
    // Long enough that its first 15 characters, the most an exception trace shows, do not occur by chance in the log
    private const string DROPBOX_TOKEN = 'tok-7f3a91c2-secret';

    private TestFiles $files;
    private string $storage;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->storage = $this->files->directory() . '/storage';
        mkdir($this->storage . '/input', 0o777, true);
        $this->files->png(150, 150, 'storage/input/photo.png');
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testStoresTheImageAndPrintsItsPath(): void
    {
        [$exitCode, $output, $errors] = $this->runConsole(['--file=photo.png', '--mw=60', '--mh=40', '--output=thumbnail']);

        $this->assertSame([Command::SUCCESS, "Stored thumbnail_v1.png\n", ''], [$exitCode, $output, $errors]);
        $this->assertFileExists($this->storage . '/thumbnail_v1.png');
    }

    public function testTheLastRepeatedOptionWins(): void
    {
        [$exitCode, $output, $errors] = $this->runConsole(['--file=photo.png', '--mw=10', '--mw=60', '--mh=40', '--output=thumbnail']);

        $this->assertSame([Command::SUCCESS, "Stored thumbnail_v1.png\n", ''], [$exitCode, $output, $errors]);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function malformedArguments(): iterable
    {
        yield 'unknown option' => [['--file=photo.png', '-d', 'dropbox'], '-d'];
        yield 'unexpected argument' => [['--file=photo.png', 'extra.jpg'], 'extra.jpg'];
        yield 'option without value' => [['--file=photo.png', '--mw'], '--mw'];
        yield 'negative value without equals sign' => [['--file=photo.png', '--mw', '-1'], '--mw'];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('malformedArguments')]
    public function testMalformedArgumentsExitWithInvalidCode(array $arguments, string $expectedToken): void
    {
        [$exitCode, $output, $errors] = $this->runConsole($arguments);

        $this->assertSame([ResizeCommand::EXIT_INVALID, ''], [$exitCode, $output], $errors);
        $this->assertStringContainsString($expectedToken, $errors);
    }

    public function testAFailureExitsWithFailureCodeAndLogsTheDetailsWithoutTheToken(): void
    {
        $logBefore = $this->cliLog();

        // A valid Dropbox setup, but the proxy port is closed: the request goes through the SDK and fails without network
        [$exitCode, $output, $errors] = $this->runConsole(
            ['--file=photo.png', '--mw=60', '--mh=40', '--service=dropbox'],
            [
                'DROPBOX_DIRECTORY' => '/Apps/image-rescaler',
                'DROPBOX_ACCESS_TOKEN' => self::DROPBOX_TOKEN,
                'HTTPS_PROXY' => 'http://127.0.0.1:9',
            ],
        );

        // Only the one error line: the SDK's deprecation notices stay out of stderr (the php channel is not on it)
        $this->assertSame([ResizeCommand::EXIT_FAILURE, '', "Error: The image could not be processed or stored.\n"], [$exitCode, $output, $errors]);
        $logged = substr($this->cliLog(), strlen($logBefore));
        $this->assertStringContainsString('cli.ERROR: Resize failed', $logged);
        $this->assertStringNotContainsString(self::DROPBOX_TOKEN, $logged);
        $this->assertStringNotContainsString(substr(self::DROPBOX_TOKEN, 0, 15), $logged);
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
