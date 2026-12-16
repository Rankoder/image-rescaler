<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Domain\Enums\ImageFormat;

/**
 * A stored image: the real path of its file and the format its content has.
 */
final readonly class StoredFileInfo
{
    public function __construct(
        public string $path,
        public ImageFormat $format,
    ) {}
}
