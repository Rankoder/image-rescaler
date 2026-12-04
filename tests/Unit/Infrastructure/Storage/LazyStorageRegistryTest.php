<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Storage;

use App\Domain\Enums\StorageType;
use App\Infrastructure\LazyStorageRegistry;
use LogicException;
use PHPUnit\Framework\TestCase;

final class LazyStorageRegistryTest extends TestCase
{
    public function testAnUnregisteredStorageIsAProgrammingError(): void
    {
        $this->expectException(LogicException::class);

        (new LazyStorageRegistry([]))->get(StorageType::Dropbox);
    }
}
