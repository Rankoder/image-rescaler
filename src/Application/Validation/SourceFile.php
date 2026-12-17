<?php

declare(strict_types=1);

namespace App\Application\Validation;

/**
 * The image to process as an entry point found it, and the field its errors are reported for.
 */
final readonly class SourceFile
{
    private function __construct(
        public string $path,
        public string $name,
        public bool $tooLarge,
        public Field $field,
    ) {}

    public static function at(string $path, string $name, Field $field = Field::File): self
    {
        return new self($path, $name, false, $field);
    }

    // PHP keeps no file over its upload limits, only the name
    public static function tooLarge(string $name): self
    {
        return new self('', $name, true, Field::File);
    }
}
