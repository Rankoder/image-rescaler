<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\StorageRegistry;
use App\Domain\Interfaces\StorageServiceInterface;
use Throwable;

/**
 * A storage registry whose every storage fails with the given exception.
 */
final readonly class ThrowingStorageRegistry implements StorageRegistry
{
    public function __construct(private Throwable $failure) {}

    public function get(StorageType $type): StorageServiceInterface
    {
        throw $this->failure;
    }
}
