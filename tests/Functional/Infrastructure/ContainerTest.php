<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure;

use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\StorageRegistry;
use App\Infrastructure\Adapters\Storage\DropboxStorageService;
use App\Infrastructure\Adapters\Storage\LocalStorageService;
use App\Infrastructure\Adapters\Storage\S3StorageService;
use App\Infrastructure\Kernel;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Throwable;

final class ContainerTest extends TestCase
{
    /**
     * @return iterable<string, array{StorageType, class-string}>
     */
    public static function storages(): iterable
    {
        foreach (StorageType::cases() as $type) {
            yield $type->value => [$type, match ($type) {
                StorageType::Local => LocalStorageService::class,
                StorageType::S3 => S3StorageService::class,
                StorageType::Dropbox => DropboxStorageService::class,
            }];
        }
    }

    /**
     * @param class-string $adapter
     */
    #[DataProvider('storages')]
    public function testRegistersAnAdapterForEveryStorageType(StorageType $type, string $adapter): void
    {
        $this->withEnvironment([], function (ContainerInterface $container) use ($type, $adapter): void {
            $registry = $container->get(StorageRegistry::class);
            $this->assertInstanceOf(StorageRegistry::class, $registry);
            $this->assertInstanceOf($adapter, $registry->get($type));
        });
    }

    /**
     * @return iterable<string, array{StorageType, array<string, string>, class-string<Throwable>}>
     */
    public static function misconfiguredStorages(): iterable
    {
        yield 'S3 without a region' => [StorageType::S3, ['AWS_REGION' => ''], InvalidArgumentException::class];
        yield 'Dropbox without a token' => [StorageType::Dropbox, ['DROPBOX_ACCESS_TOKEN' => ''], RuntimeException::class];
        yield 'Dropbox directory without a leading slash' => [
            StorageType::Dropbox,
            ['DROPBOX_ACCESS_TOKEN' => 'token', 'DROPBOX_DIRECTORY' => 'Apps/thumbnails'],
            RuntimeException::class,
        ];
    }

    public function testTheS3PublicUrlUsesTheConfiguredBucketAndRegion(): void
    {
        $this->withEnvironment(
            ['AWS_REGION' => 'eu-central-1', 'AWS_BUCKET_NAME' => 'thumbs-bucket'],
            function (ContainerInterface $container): void {
                $registry = $container->get(StorageRegistry::class);
                $this->assertInstanceOf(StorageRegistry::class, $registry);
                $this->assertSame(
                    'https://thumbs-bucket.s3.eu-central-1.amazonaws.com/thumb_v1.jpg',
                    $registry->get(StorageType::S3)->getPublicUrl('thumb_v1.jpg'),
                );
            },
        );
    }

    /**
     * @param array<string, string> $settings
     * @param class-string<Throwable> $failure
     */
    #[DataProvider('misconfiguredStorages')]
    public function testAMisconfiguredStorageFailsOnlyWhenItIsUsed(StorageType $type, array $settings, string $failure): void
    {
        $this->withEnvironment($settings, function (ContainerInterface $container) use ($type, $failure): void {
            $registry = $container->get(StorageRegistry::class);
            $this->assertInstanceOf(StorageRegistry::class, $registry);
            $this->assertInstanceOf(LocalStorageService::class, $registry->get(StorageType::Local));
            $this->expectException($failure);
            $registry->get($type);
        });
    }

    /**
     * @param array<string, string> $settings
     * @param Closure(ContainerInterface): void $assertion
     */
    private function withEnvironment(array $settings, Closure $assertion): void
    {
        $previousEnv = $_ENV;
        $previousServer = $_SERVER;

        foreach (['INPUT_DIR', 'STORAGE_DIR', 'DROPBOX_DIRECTORY'] as $reset) {
            $_ENV[$reset] = $_SERVER[$reset] = '';
        }
        foreach (['AWS_ACCESS_KEY_ID_FILE', 'AWS_SECRET_ACCESS_KEY_FILE', 'DROPBOX_ACCESS_TOKEN_FILE'] as $fileVar) {
            unset($_ENV[$fileVar], $_SERVER[$fileVar]);
        }
        foreach ($settings as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        $kernel = new Kernel('test', false);
        try {
            $kernel->boot();
            $assertion($kernel->getContainer());
        } finally {
            $kernel->shutdown();
            $_ENV = $previousEnv;
            $_SERVER = $previousServer;
        }
    }
}
