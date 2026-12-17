<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\Validation\FileNames;
use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\StoredFileReader;
use App\Domain\ValueObjects\StoredFileInfo;

/**
 * A stored image by its name: a name that cannot be one of them is refused before the reader is asked.
 */
final readonly class FindStoredFile
{
    private const int MAX_LENGTH = 200;

    public function __construct(private StoredFileReader $reader) {}

    public function handle(string $name): ?StoredFileInfo
    {
        return $this->isStoredName($name) ? $this->reader->find($name) : null;
    }

    // Served names use the canonical extension of each format only (.jpg, not .jpeg), as the contract says
    private function isStoredName(string $name): bool
    {
        $extensions = array_map(
            static fn(ImageFormat $format): string => $format->extension(),
            ImageFormat::cases(),
        );

        return preg_match(
            sprintf('/^[%s]{1,%d}\.(%s)\z/', FileNames::SAFE_CHARACTERS, self::MAX_LENGTH, implode('|', $extensions)),
            $name,
        ) === 1;
    }
}
