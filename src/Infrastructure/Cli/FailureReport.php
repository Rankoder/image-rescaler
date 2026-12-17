<?php

declare(strict_types=1);

namespace App\Infrastructure\Cli;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * How every command ends when it fails: one line on stderr for the operator, the details in the CLI log, exit
 * code 2. It does not decide what a failure is; the command that catches it does.
 */
final readonly class FailureReport
{
    public const int EXIT_FAILURE = 2;

    public function __construct(private LoggerInterface $logger) {}

    public function write(OutputInterface $output, string $line, string $logMessage, Throwable $failure): int
    {
        $this->errorOutput($output)->writeln('Error: ' . $line, OutputInterface::VERBOSITY_QUIET);
        $this->log($logMessage, $failure);

        return self::EXIT_FAILURE;
    }

    public function errorOutput(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }

    /**
     * A log file that cannot be written must not change the exit code: the error line is already out.
     */
    private function log(string $message, Throwable $failure): void
    {
        try {
            $this->logger->error($message, ['exception' => $failure]);
        } catch (Throwable) {
        }
    }
}
