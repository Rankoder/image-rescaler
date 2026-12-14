<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure;

use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\StorageRegistry;
use App\Infrastructure\Adapters\Storage\DropboxStorageService;
use App\Infrastructure\Adapters\Storage\LocalStorageService;
use App\Infrastructure\Adapters\Storage\S3StorageService;
use App\Infrastructure\Kernel;
use Aws\Credentials\CredentialsInterface;
use Aws\S3\S3Client;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Tests\Support\AsUnprivilegedUser;
use Tests\Support\TestFiles;
use Throwable;

final class ContainerTest extends TestCase
{
    private TestFiles $files;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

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
     * @return iterable<string, array{StorageType, Closure(TestFiles): array<string, string>, class-string<Throwable>}>
     */
    public static function misconfiguredStorages(): iterable
    {
        yield 'S3 without a region' => [
            StorageType::S3,
            static fn(): array => ['AWS_REGION' => ''],
            InvalidArgumentException::class,
        ];
        yield 'S3 with a missing key file' => [
            StorageType::S3,
            static fn(TestFiles $files): array => ['AWS_ACCESS_KEY_ID_FILE' => $files->directory() . '/missing-secret'],
            RuntimeException::class,
        ];
        yield 'S3 with a directory as key file' => [
            StorageType::S3,
            static fn(TestFiles $files): array => ['AWS_ACCESS_KEY_ID_FILE' => $files->directory()],
            RuntimeException::class,
        ];
        yield 'S3 with an empty secret file' => [
            StorageType::S3,
            static fn(TestFiles $files): array => ['AWS_SECRET_ACCESS_KEY_FILE' => $files->withContent("\r\n", 'empty-aws-secret')],
            RuntimeException::class,
        ];
        yield 'Dropbox without a token' => [
            StorageType::Dropbox,
            static fn(): array => ['DROPBOX_ACCESS_TOKEN' => ''],
            RuntimeException::class,
        ];
        yield 'Dropbox with a missing token file' => [
            StorageType::Dropbox,
            static fn(TestFiles $files): array => ['DROPBOX_ACCESS_TOKEN_FILE' => $files->directory() . '/missing-token'],
            RuntimeException::class,
        ];
        yield 'Dropbox with an empty token file even when plain variable is set' => [
            StorageType::Dropbox,
            static fn(TestFiles $files): array => [
                'DROPBOX_ACCESS_TOKEN' => 'plain-token',
                'DROPBOX_ACCESS_TOKEN_FILE' => $files->withContent("\n", 'empty-dropbox-token'),
            ],
            RuntimeException::class,
        ];
        yield 'Dropbox directory without a leading slash' => [
            StorageType::Dropbox,
            static fn(): array => ['DROPBOX_ACCESS_TOKEN' => 'token', 'DROPBOX_DIRECTORY' => 'Apps/thumbnails'],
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
     * @param Closure(TestFiles): array<string, string> $settingsFactory
     * @param class-string<Throwable> $failure
     */
    #[DataProvider('misconfiguredStorages')]
    public function testAMisconfiguredStorageFailsOnlyWhenItIsUsed(StorageType $type, Closure $settingsFactory, string $failure): void
    {
        $this->withEnvironment($settingsFactory($this->files), function (ContainerInterface $container) use ($type, $failure): void {
            $registry = $container->get(StorageRegistry::class);
            $this->assertInstanceOf(StorageRegistry::class, $registry);
            $this->assertInstanceOf(LocalStorageService::class, $registry->get(StorageType::Local));
            $this->expectException($failure);
            $registry->get($type);
        });
    }

    public function testAnUnreadableSecretFileFailsLazilyOnlyWhenThatStorageIsUsed(): void
    {
        $secretFile = $this->files->withContent("secret-value\n", 'locked-secret');
        chmod($secretFile, 0o000);

        $this->withEnvironment(['AWS_SECRET_ACCESS_KEY_FILE' => $secretFile], function (ContainerInterface $container): void {
            $registry = $container->get(StorageRegistry::class);
            $this->assertInstanceOf(StorageRegistry::class, $registry);
            $this->assertInstanceOf(LocalStorageService::class, $registry->get(StorageType::Local));

            $this->expectException(RuntimeException::class);
            AsUnprivilegedUser::run(static fn(): object => $registry->get(StorageType::S3));
        });
    }

    /**
     * @return iterable<string, array{Closure(TestFiles): array<string, string>, string}>
     */
    public static function secretInputs(): iterable
    {
        yield 'file with trailing LF overrides plain variable' => [
            static fn(TestFiles $files): array => [
                'AWS_ACCESS_KEY_ID' => 'plain-key',
                'AWS_ACCESS_KEY_ID_FILE' => $files->withContent("file-secret\n", 'key-lf'),
            ],
            'file-secret',
        ];
        yield 'file with trailing CRLF trims both characters' => [
            static fn(TestFiles $files): array => [
                'AWS_ACCESS_KEY_ID_FILE' => $files->withContent("crlf-secret\r\n", 'key-crlf'),
            ],
            'crlf-secret',
        ];
        yield 'empty *_FILE variable is ignored in favour of plain variable' => [
            static fn(): array => [
                'AWS_ACCESS_KEY_ID' => 'fallback-key',
                'AWS_ACCESS_KEY_ID_FILE' => '',
            ],
            'fallback-key',
        ];
    }

    /**
     * @param Closure(TestFiles): array<string, string> $settingsFactory
     */
    #[DataProvider('secretInputs')]
    public function testSecretFilesTakePrecedenceStripNewlinesAndIgnoreEmptyPaths(Closure $settingsFactory, string $expectedSecret): void
    {
        $this->withEnvironment(
            $settingsFactory($this->files),
            function (ContainerInterface $container) use ($expectedSecret): void {
                $client = $container->get(S3Client::class);
                $this->assertInstanceOf(S3Client::class, $client);
                $credentials = $client->getCredentials()->wait();
                $this->assertInstanceOf(CredentialsInterface::class, $credentials);
                $this->assertSame($expectedSecret, $credentials->getAccessKeyId());
            },
        );
    }

    public function testDropboxReadsAccessTokenFromSecretFileWhenPlainTokenIsEmpty(): void
    {
        $this->withEnvironment(
            [
                'DROPBOX_ACCESS_TOKEN' => '',
                'DROPBOX_ACCESS_TOKEN_FILE' => $this->files->withContent("dropbox-secret\r\n", 'dropbox-token'),
            ],
            function (ContainerInterface $container): void {
                $registry = $container->get(StorageRegistry::class);
                $this->assertInstanceOf(StorageRegistry::class, $registry);
                $this->assertInstanceOf(DropboxStorageService::class, $registry->get(StorageType::Dropbox));
            },
        );
    }

    /**
     * @return iterable<string, array{array<string, string>, string, Closure(string): string}>
     */
    public static function containerParameters(): iterable
    {
        yield 'empty INPUT_DIR falls back to storage/input inside project' => [
            ['INPUT_DIR' => ''],
            'app.input_dir',
            static fn(string $projectDir): string => $projectDir . '/storage/input',
        ];
        yield 'relative INPUT_DIR resolves against project directory' => [
            ['INPUT_DIR' => 'storage/custom'],
            'app.input_dir',
            static fn(string $projectDir): string => $projectDir . '/storage/custom',
        ];
        yield 'absolute INPUT_DIR is kept unchanged' => [
            ['INPUT_DIR' => '/data/input'],
            'app.input_dir',
            static fn(): string => '/data/input',
        ];
        yield 'empty STORAGE_DIR falls back to storage inside project' => [
            ['STORAGE_DIR' => ''],
            'app.storage_dir',
            static fn(string $projectDir): string => $projectDir . '/storage',
        ];
        yield 'empty DROPBOX_DIRECTORY defaults to /Apps/image-rescaler' => [
            ['DROPBOX_DIRECTORY' => ''],
            'app.dropbox_dir',
            static fn(): string => '/Apps/image-rescaler',
        ];
        yield 'root DROPBOX_DIRECTORY stays a single slash' => [
            ['DROPBOX_DIRECTORY' => '/'],
            'app.dropbox_dir',
            static fn(): string => '/',
        ];
        yield 'DROPBOX_DIRECTORY trims trailing slash' => [
            ['DROPBOX_DIRECTORY' => '/Apps/thumbnails/'],
            'app.dropbox_dir',
            static fn(): string => '/Apps/thumbnails',
        ];
        yield 'empty APP_PORT defaults to localhost:8080' => [
            ['APP_HOST' => '', 'APP_PORT' => ''],
            'app.public_base_url',
            static fn(): string => 'http://localhost:8080',
        ];
        yield 'custom APP_HOST and APP_PORT build base URL' => [
            ['APP_HOST' => 'images.test', 'APP_PORT' => '8081'],
            'app.public_base_url',
            static fn(): string => 'http://images.test:8081',
        ];
    }

    /**
     * @param array<string, string> $settings
     * @param Closure(string): string $expectedFactory
     */
    #[DataProvider('containerParameters')]
    public function testContainerParametersResolveEmptyComposeDefaultsAndPaths(
        array $settings,
        string $parameter,
        Closure $expectedFactory,
    ): void {
        $this->withEnvironment($settings, function (ContainerInterface $container) use ($parameter, $expectedFactory): void {
            $projectDir = $container->getParameter('kernel.project_dir');
            $this->assertIsString($projectDir);
            $this->assertSame($expectedFactory($projectDir), $container->getParameter($parameter));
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

        foreach (['AWS_ACCESS_KEY_ID_FILE', 'AWS_SECRET_ACCESS_KEY_FILE', 'DROPBOX_ACCESS_TOKEN_FILE'] as $fileVar) {
            unset($_ENV[$fileVar], $_SERVER[$fileVar]);
        }
        foreach ($settings as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        $kernel = new Kernel('test', true);
        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            $this->assertInstanceOf(ContainerInterface::class, $container);
            $assertion($container);
        } finally {
            $kernel->shutdown();
            $_ENV = $previousEnv;
            $_SERVER = $previousServer;
        }
    }
}
