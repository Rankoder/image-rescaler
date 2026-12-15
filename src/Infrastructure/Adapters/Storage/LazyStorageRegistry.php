<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Storage;

use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\StorageRegistry;
use App\Domain\Interfaces\StorageServiceInterface;
use LogicException;
use Psr\Container\ContainerInterface;

/**
 * Builds a storage only when it is asked for, so a missing S3 or Dropbox setting fails only the uploads that use it.
 */
final readonly class LazyStorageRegistry implements StorageRegistry
{
    public function __construct(private ContainerInterface $storages) {}

    public function get(StorageType $type): StorageServiceInterface
    {
        if (!$this->storages->has($type->value)) {
            throw new LogicException("No storage is registered for {$type->value}.");
        }

        $storage = $this->storages->get($type->value);
        if (!$storage instanceof StorageServiceInterface) {
            throw new LogicException(sprintf('Service registered for "%s" must implement %s.', $type->value, StorageServiceInterface::class));
        }

        return $storage;
    }
}
