<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Infrastructure\Cli\ResizeCommand;
use PHPUnit\Framework\TestCase;

/**
 * bin/resize as a process: only invalid options, so nothing is read from or written to the project's storage.
 */
final class ResizeScriptTest extends TestCase
{
    public function testInvalidOptionsExitWithUsageAndPrintNothing(): void
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/resize', '-w', '10'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        $this->assertSame(ResizeCommand::EXIT_INVALID, proc_close($process), $errors);
        $this->assertSame('', $output);
        $this->assertStringEndsWith(ResizeCommand::USAGE . "\n", $errors);
    }
}
