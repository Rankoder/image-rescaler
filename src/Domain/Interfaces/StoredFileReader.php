<?php

declare(strict_types=1);

namespace App\Domain\Interfaces;

use App\Domain\ValueObjects\StoredFileInfo;

/**
 * The images stored with the local service, looked up by name for GET /files/{name}.
 */
interface StoredFileReader
{
    /**
     * The stored image of that name, null when there is no file of that name or it is not an image.
     * A file that is there but cannot be read is a failure, not null.
     */
    public function find(string $name): ?StoredFileInfo;
}
