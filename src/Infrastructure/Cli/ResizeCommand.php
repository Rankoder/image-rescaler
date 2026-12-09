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
    private const array OPTIONS = ['f', 'w', 'h', 's', 'o'];

    public function __construct(
        private ResizeAndStoreImage $resizeAndStoreImage,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, mixed> $options as returned by getopt('f:w:h:s:o:')
     * @param resource $output
     * @param resource $errorOutput
     * @param list<string> $argv
     */
    public function run(array $options, $output, $errorOutput, array $argv = []): int
    {
        $argumentErrors = $this->argumentErrors($options, $argv);
        if ($argumentErrors !== []) {
            return $this->writeInvalid($errorOutput, $argumentErrors);
        }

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
            return $this->writeInvalid(
                $errorOutput,
                array_map(
                    fn($error): string => sprintf('%s: %s', $this->option($error->field), $error->message),
                    $failure->errors,
                ),
            );
        } catch (Throwable $failure) {
            // Write the error line before logging: in the CLI SAPI error_log() also writes to stderr
            fwrite($errorOutput, "Error: The image could not be processed or stored.\n");
            $this->logger->error('Resize failed', ['exception' => $failure]);

            return self::EXIT_FAILURE;
        }

        fwrite($output, sprintf("Stored %s\n", $stored->path));

        return self::EXIT_SUCCESS;
    }

    /**
     * getopt() silently drops unknown options, trailing flags without values and tokens after a positional argument,
     * so raw $argv is scanned to surface them.
     *
     * @param array<string, mixed> $options
     * @param list<string> $argv
     * @return list<string>
     */
    private function argumentErrors(array $options, array $argv): array
    {
        if ($argv === []) {
            return $this->parsedOptionErrors($options);
        }

        $errors = [];
        $seen = [];
        $count = count($argv);

        for ($i = 1; $i < $count; $i++) {
            $token = $argv[$i];
            if (str_starts_with($token, '--')) {
                $errors[] = sprintf('%s: Unknown option.', $token);
                continue;
            }
            if (!str_starts_with($token, '-') || $token === '-') {
                $errors[] = sprintf('%s: Unexpected argument.', $token);
                continue;
            }

            $short = $token[1];
            $flag = '-' . $short;
            if (!in_array($short, self::OPTIONS, true)) {
                $errors[] = sprintf('%s: Unknown option.', $flag);
                continue;
            }

            $seen[$short] = ($seen[$short] ?? 0) + 1;
            if ($seen[$short] === 2) {
                $errors[] = sprintf('%s: Option cannot be given more than once.', $flag);
            }
            if (strlen($token) === 2) {
                if ($i + 1 >= $count) {
                    $errors[] = sprintf('%s: Option requires a value.', $flag);
                } else {
                    $i++;
                }
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function parsedOptionErrors(array $options): array
    {
        $errors = [];
        foreach ($options as $name => $value) {
            $flag = '-' . (string) $name;
            if (!in_array((string) $name, self::OPTIONS, true)) {
                $errors[] = sprintf('%s: Unknown option.', $flag);
            } elseif (!is_string($value)) {
                $errors[] = sprintf('%s: Option cannot be given more than once.', $flag);
            }
        }

        return $errors;
    }

    /**
     * @param resource $errorOutput
     * @param list<string> $lines
     */
    private function writeInvalid($errorOutput, array $lines): int
    {
        foreach ($lines as $line) {
            fwrite($errorOutput, $line . "\n");
        }
        fwrite($errorOutput, self::USAGE . "\n");

        return self::EXIT_INVALID;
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
