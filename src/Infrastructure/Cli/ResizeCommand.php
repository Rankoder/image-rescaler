<?php

declare(strict_types=1);

namespace App\Infrastructure\Cli;

use App\Application\Services\ResizeAndStoreImage;
use App\Application\Validation\Field;
use App\Application\Validation\ResizeInput;
use App\Application\Validation\ValidationFailed;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ResizeCommand
{
    public const int EXIT_SUCCESS = 0;
    public const int EXIT_INVALID = 1;
    public const int EXIT_FAILURE = 2;
    public const string USAGE = 'Usage: bin/resize -f <file in the input directory> -w <max_width> -h <max_height> [-s <service>] [-o <output_filename>]';

    public function __construct(
        private ResizeAndStoreImage $resizeAndStoreImage,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, mixed> $options as returned by getopt('f:w:h:s:o:')
     * @param resource $output
     * @param resource $errorOutput
     */
    public function run(array $options, $output, $errorOutput): int
    {
        $option = static fn(string $name): ?string => is_string($options[$name] ?? null) ? $options[$name] : null;

        try {
            $stored = $this->resizeAndStoreImage->handle(new ResizeInput(
                null,
                $option('w'),
                $option('h'),
                $option('s'),
                $option('o'),
                $option('f'),
            ));
        } catch (ValidationFailed $failure) {
            foreach ($failure->errors as $error) {
                fwrite($errorOutput, sprintf("%s: %s\n", $this->option($error->field), $error->message));
            }
            fwrite($errorOutput, self::USAGE . "\n");

            return self::EXIT_INVALID;
        } catch (Throwable $failure) {
            // The details name buckets, paths and libraries, so they go to the log, not to the caller
            $this->logger->error('Resize failed', ['exception' => $failure]);
            fwrite($errorOutput, "Error: The image could not be processed or stored.\n");

            return self::EXIT_FAILURE;
        }

        fwrite($output, sprintf("Stored %s\n", $stored->path));

        return self::EXIT_SUCCESS;
    }

    private function option(?Field $field): string
    {
        return match ($field) {
            Field::File, Field::Image => '-f',
            Field::MaxWidth => '-w',
            Field::MaxHeight => '-h',
            Field::Service => '-s',
            Field::OutputFilename, Field::Name => '-o',
            null => 'request',
        };
    }
}
