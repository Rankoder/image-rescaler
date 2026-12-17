<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

/**
 * What StorageCleanup::clean() did.
 */
final readonly class CleanupResult
{
    public function __construct(
        public int $removed,
        public bool $inputSkipped,
    ) {}
}
