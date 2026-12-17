<?php

declare(strict_types=1);

namespace App\Domain\Interfaces;

use App\Domain\ValueObjects\CleanupResult;

/**
 * Housekeeping of the local storage and input directories. It touches the local disk only: files in S3 and
 * Dropbox are never listed, removed or reset.
 */
interface StorageCleanup
{
    /**
     * Removes the partial files a killed process left directly in the storage and input directories.
     * A missing directory is skipped; links and every other file stay.
     */
    public function removePartials(): void;

    /**
     * Brings the storage and input directories back to their initial state: only the placeholders stay and the
     * sample images are put back. An input directory outside the storage directory may hold someone's own
     * images, so it is left alone and the result says so.
     */
    public function clean(): CleanupResult;
}
