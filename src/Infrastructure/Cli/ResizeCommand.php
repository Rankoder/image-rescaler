<?php

declare(strict_types=1);

namespace App\Infrastructure\Cli;

use App\Application\Services\ResizeAndStoreImage;
use App\Application\Validation\Field;
use App\Application\Validation\ResizeInput;
use App\Application\Validation\ValidationError;
use App\Application\Validation\ValidationFailed;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * The command-line entry point of the resize use case: reads the options, runs ResizeAndStoreImage and turns its
 * outcome into one line on stdout or stderr and an exit code. It does not validate options or crop images itself;
 * those rules stay in the Application layer and are the same as for HTTP.
 */
#[AsCommand(name: 'app:image:resize', description: 'Crops an image to a frame and stores it')]
final class ResizeCommand extends Command
{
    public const int EXIT_INVALID = 1;
    public const int EXIT_FAILURE = 2;
    public const string USAGE = 'Usage: bin/console app:image:resize -f <file in the input directory> --mw <max_width> --mh <max_height> [--service <service>] [--output <output_filename>]';

    public function __construct(
        private readonly ResizeAndStoreImage $resizeAndStoreImage,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        // No option is required by Symfony: a missing one is reported by the validation of the resize, all at once
        $this
            ->addOption('file', 'f', InputOption::VALUE_REQUIRED, 'Image in the input directory')
            ->addOption('mw', null, InputOption::VALUE_REQUIRED, 'Frame width in pixels')
            ->addOption('mh', null, InputOption::VALUE_REQUIRED, 'Frame height in pixels')
            ->addOption('service', 's', InputOption::VALUE_REQUIRED, 'Storage: local, s3 or dropbox')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Output file name without extension');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        try {
            $stored = $this->resizeAndStoreImage->handle($this->resizeInput($input));
        } catch (ValidationFailed $failure) {
            return $this->writeInvalid($errorOutput, array_map(
                fn(ValidationError $error): string => sprintf('%s: %s', $this->flagOf($error->field), $error->message),
                $failure->errors,
            ));
        } catch (Throwable $failure) {
            // Write the error line before logging: in the CLI SAPI error_log() also writes to stderr
            $errorOutput->writeln('Error: The image could not be processed or stored.', OutputInterface::VERBOSITY_QUIET);
            $this->logFailure($failure);

            return self::EXIT_FAILURE;
        }

        $output->writeln(sprintf('Stored %s', $stored->path), OutputInterface::VERBOSITY_QUIET);

        return Command::SUCCESS;
    }

    /**
     * A log file that cannot be written must not change the exit code: the error line is already out.
     */
    private function logFailure(Throwable $failure): void
    {
        try {
            $this->logger->error('Resize failed', ['exception' => $failure]);
        } catch (Throwable) {
        }
    }

    private function resizeInput(InputInterface $input): ResizeInput
    {
        return new ResizeInput(
            null,
            $this->value($input, 'mw'),
            $this->value($input, 'mh'),
            $this->value($input, 'service'),
            $this->value($input, 'output'),
            $this->value($input, 'file'),
        );
    }

    private function value(InputInterface $input, string $option): ?string
    {
        $value = $input->getOption($option);

        return is_string($value) ? $value : null;
    }

    /**
     * @param list<string> $lines
     */
    private function writeInvalid(OutputInterface $errorOutput, array $lines): int
    {
        foreach ([...$lines, self::USAGE] as $line) {
            $errorOutput->writeln($line, OutputInterface::VERBOSITY_QUIET);
        }

        return self::EXIT_INVALID;
    }

    private function flagOf(?Field $field): string
    {
        return match ($field) {
            Field::File, Field::Image => '--file',
            Field::MaxWidth => '--mw',
            Field::MaxHeight => '--mh',
            Field::Service => '--service',
            Field::OutputFilename, Field::Name => '--output',
            null => 'request',
        };
    }
}
