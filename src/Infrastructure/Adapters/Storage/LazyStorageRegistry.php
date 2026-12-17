<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapters\Storage;

use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\ImageStorage;
use App\Domain\Interfaces\StorageRegistry;
use LogicException;
use Psr\Container\ContainerInterface;

/**
 * Builds a storage only when it is asked for, so a missing S3 or Dropbox setting fails only the uploads that use it.
 * The storages are the service locator of this class in config/services.yaml, keyed by the StorageType value.
 */
final readonly class LazyStorageRegistry implements StorageRegistry
{
    public function __construct(private ContainerInterface $storages) {}

    public function get(StorageType $type): ImageStorage
    {
        if (!$this->storages->has($type->value)) {
            throw new LogicException("No storage is registered for {$type->value}.");
        }

        $storage = $this->storages->get($type->value);
        if (!$storage instanceof ImageStorage) {
            throw new LogicException(sprintf('Service registered for "%s" must implement %s.', $type->value, ImageStorage::class));
        }

        return $storage;
    }
}
