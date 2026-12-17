<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Runs bin/console as a process in an environment of its own: the cli_test kernel with debug on and only what the
 * test passes besides.
 */
trait RunsConsoleProcess
{
    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{int, string, string} the exit code, stdout and stderr
     */
    private function runConsoleProcess(array $arguments, array $environment): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/console', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => (string) getenv('PATH'), 'APP_ENV' => 'cli_test', 'APP_DEBUG' => '1', ...$environment],
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $errors];
    }
}
