<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Infrastructure\Cli\ResizeCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Tests\Support\AppTestCase;
use Tests\Support\TestFiles;

/**
 * bin/console as a process, in an environment of its own.
 */
final class ConsoleProcessTest extends AppTestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function storageCommands(): iterable
    {
        yield 'remove-partials' => ['app:storage:remove-partials', '.0123456789abcdef-old_v1.jpg', ''];
        yield 'clean' => ['app:storage:clean', 'new_v1.jpg', "Removed 1 file.\n"];
    }

    #[DataProvider('storageCommands')]
    public function testAStorageCommandRemovesTheFileItIsAfter(string $command, string $name, string $expectedOutput): void
    {
        $path = $this->files->add('storage/' . $name, 'content');

        [$exitCode, $output, $errors] = $this->consoleProcess([$command]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame($expectedOutput, $output);
        $this->assertSame('', $errors);
        $this->assertFileDoesNotExist($path);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function resizeArguments(): iterable
    {
        yield 'long option names' => [['--file=photo.png', '--service=local', '--mw=60', '--mh=40', '--output=thumbnail']];
        yield 'short option names' => [['-f', 'photo.png', '-s', 'local', '--mw', '60', '--mh', '40', '-o', 'thumbnail']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('resizeArguments')]
    public function testResizeStoresTheImageCroppedToTheFrame(array $arguments): void
    {
        $this->files->add('storage/input/photo.png', TestFiles::image('png'));

        [$exitCode, $output, $errors] = $this->consoleProcess(['app:image:resize', ...$arguments]);

        $size = getimagesize($this->storage . '/thumbnail_v1.png');
        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame("Stored thumbnail_v1.png\n", $output);
        $this->assertSame('', $errors);
        $this->assertSame(['thumbnail_v1.png'], $this->storedFiles());
        $this->assertNotFalse($size);
        $this->assertSame([60, 40], [$size[0], $size[1]]);
    }

    public function testAnUnknownOptionIsRejectedBySymfonyAndStoresNothing(): void
    {
        [$exitCode, $output, $errors] = $this->consoleProcess(['app:image:resize', '--file=photo.png', '-d', 'dropbox']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertSame('', $output);
        $this->assertStringContainsString('-d', $errors);
        $this->assertSame([], $this->storedFiles());
    }

    public function testADropboxFailureIsOneLineOnStderrAndLogsTheDetailsWithoutTheToken(): void
    {
        $this->files->add('storage/input/photo.png', TestFiles::image('png'));
        $token = 'tok-7f3a91c2-secret';
        $logBefore = $this->cliLog();

        [$exitCode, $output, $errors] = $this->consoleProcess(
            ['app:image:resize', '--file=photo.png', '--mw=60', '--mh=40', '--output=thumbnail', '--service=dropbox'],
            ['DROPBOX_DIRECTORY' => '/Apps/image-rescaler', 'DROPBOX_ACCESS_TOKEN' => $token, 'HTTPS_PROXY' => 'http://127.0.0.1:9'],
        );

        $logged = substr($this->cliLog(), strlen($logBefore));
        $this->assertSame(ResizeCommand::EXIT_FAILURE, $exitCode);
        $this->assertSame('', $output);
        $this->assertCount(1, array_filter(explode("\n", $errors)));
        $this->assertStringContainsString('cli.ERROR', $logged);
        // not even the start of the token, which a truncated dump would show
        $this->assertStringNotContainsString(substr($token, 0, 15), $logged);
    }

    private function cliLog(): string
    {
        $path = dirname(__DIR__, 2) . '/var/log/cli.log';

        return is_file($path) ? (string) file_get_contents($path) : '';
    }
}
