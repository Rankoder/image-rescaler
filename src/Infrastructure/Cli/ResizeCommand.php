<?php

declare(strict_types=1);

namespace App\Infrastructure\Cli;

use App\Application\Services\ResizeAndStoreImage;
use App\Application\Validation\Field;
use App\Application\Validation\ResizeInput;
use App\Application\Validation\ValidationError;
use App\Application\Validation\ValidationFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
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
    public const int EXIT_FAILURE = FailureReport::EXIT_FAILURE;

    public function __construct(
        private readonly ResizeAndStoreImage $resizeAndStoreImage,
        private readonly FailureReport $failure,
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
        try {
            $stored = $this->resizeAndStoreImage->handle($this->resizeInput($input));
        } catch (ValidationFailed $failure) {
            return $this->writeInvalid($this->failure->errorOutput($output), array_map(
                fn(ValidationError $error): string => sprintf('%s: %s', $this->flagOf($error->field), $error->message),
                $failure->errors,
            ));
        } catch (Throwable $failure) {
            return $this->failure->write($output, 'The image could not be processed or stored.', 'Resize failed', $failure);
        }

        $output->writeln(sprintf('Stored %s', $stored->storedName));

        return Command::SUCCESS;
    }

    private function resizeInput(InputInterface $input): ResizeInput
    {
        return new ResizeInput(
            file: null,
            maxWidth: $this->value($input, 'mw'),
            maxHeight: $this->value($input, 'mh'),
            service: $this->value($input, 'service'),
            outputFilename: $this->value($input, 'output'),
            image: $this->value($input, 'file'),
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
        foreach ([...$lines, 'Usage: bin/console ' . $this->getSynopsis()] as $line) {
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
