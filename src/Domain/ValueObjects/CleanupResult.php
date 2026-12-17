<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

/**
 * What StorageCleanup::clean() did: how many files it removed, and whether it left the input directory alone.
 */
final readonly class CleanupResult
{
    public function __construct(
        public int $removed,
        public bool $inputSkipped,
    ) {}
}
