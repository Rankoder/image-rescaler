<?php

declare(strict_types=1);

namespace App\Domain\Interfaces;

use App\Domain\ValueObjects\CleanupResult;

/**
 * Housekeeping of the local storage and input directories; S3 and Dropbox are never touched.
 */
interface StorageCleanup
{
    /**
     * Removes the partial files a killed process left; every other file stays.
     */
    public function removePartials(): void;

    /**
     * Back to the initial state with the sample images; an input directory outside the storage directory may hold
     * someone's own images, so it is left alone.
     */
    public function clean(): CleanupResult;
}
