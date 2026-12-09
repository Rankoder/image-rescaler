<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Infrastructure\Cli\ResizeCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/resize as a process: only invalid options, so nothing is read from or written to the project's storage.
 */
final class ResizeScriptTest extends TestCase
{
    public function testInvalidOptionsExitWithUsageAndPrintNothing(): void
    {
        [$exitCode, $output, $errors] = $this->runScript(['-w', '10']);

        $this->assertSame(ResizeCommand::EXIT_INVALID, $exitCode, $errors);
        $this->assertSame('', $output);
        $this->assertStringEndsWith(ResizeCommand::USAGE . "\n", $errors);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function malformedArguments(): iterable
    {
        yield 'unknown option' => [['-f', 'missing.jpg', '-w', '100', '-h', '100', '-d', 'dropbox'], '-d'];
        yield 'unexpected argument' => [['-f', 'missing.jpg', '-w', '100', '-h', '100', 'extra.jpg'], 'extra.jpg'];
        yield 'option without value' => [['-f', 'missing.jpg', '-w', '100', '-h', '100', '-s'], '-s'];
        yield 'repeated option' => [['-f', 'missing.jpg', '-w', '100', '-w', '200', '-h', '100'], '-w'];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('malformedArguments')]
    public function testMalformedArgumentsFailBeforeValidation(array $arguments, string $expectedToken): void
    {
        [$exitCode, $output, $errors] = $this->runScript($arguments);

        $this->assertSame(ResizeCommand::EXIT_INVALID, $exitCode, $errors);
        $this->assertSame('', $output);
        $this->assertStringContainsString($expectedToken . ':', $errors);
        $this->assertStringNotContainsString('-f:', $errors);
        $this->assertStringEndsWith(ResizeCommand::USAGE . "\n", $errors);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runScript(array $arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/resize', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $errors];
    }
}
