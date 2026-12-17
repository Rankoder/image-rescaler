<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure;

use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\StorageRegistry;
use App\Infrastructure\Adapters\Storage\DropboxStorageService;
use App\Infrastructure\Adapters\Storage\LocalStorageService;
use App\Infrastructure\Adapters\Storage\S3StorageService;
use Aws\Credentials\CredentialsInterface;
use Aws\S3\S3Client;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Tests\Support\AsUnprivilegedUser;
use Tests\Support\HttpKernelTestCase;
use Tests\Support\TestFiles;
use Throwable;

final class ContainerTest extends HttpKernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AWS_ACCESS_KEY_ID_FILE', 'AWS_SECRET_ACCESS_KEY_FILE', 'DROPBOX_ACCESS_TOKEN_FILE'] as $fileVar) {
            unset($_ENV[$fileVar], $_SERVER[$fileVar]);
        }
    }

    /**
     * @return iterable<string, array{StorageType, class-string, Closure(TestFiles): array<string, string>}>
     */
    public static function storages(): iterable
    {
        foreach (StorageType::cases() as $type) {
            yield $type->value => [$type, match ($type) {
                StorageType::Local => LocalStorageService::class,
                StorageType::S3 => S3StorageService::class,
                StorageType::Dropbox => DropboxStorageService::class,
            }, static fn(): array => []];
        }
        yield 'Dropbox with the token in a file and none in the variable' => [
            StorageType::Dropbox,
            DropboxStorageService::class,
            static fn(TestFiles $files): array => ['DROPBOX_ACCESS_TOKEN' => '', 'DROPBOX_ACCESS_TOKEN_FILE' => $files->withContent("dropbox-secret\r\n", 'dropbox-token')],
        ];
    }

    /**
     * @param class-string $adapter
     * @param Closure(TestFiles): array<string, string> $settings
     */
    #[DataProvider('storages')]
    public function testRegistersAnAdapterForEveryStorageType(StorageType $type, string $adapter, Closure $settings): void
    {
        $this->assertInstanceOf($adapter, $this->storageRegistry($settings($this->files))->get($type));
    }

    /**
     * Each row names the storage, the settings it is misconfigured with (made from the test files) and what using it throws.
     *
     * @return iterable<string, array{StorageType, Closure(TestFiles): array<string, string>, class-string<Throwable>}>
     */
    public static function misconfiguredStorages(): iterable
    {
        yield 'S3 without a region' => [StorageType::S3, static fn(): array => ['AWS_REGION' => ''], InvalidArgumentException::class];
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
            static fn(TestFiles $files): array => ['AWS_SECRET_ACCESS_KEY_FILE' => $files->withContent("\r\n", 'secret-file')],
            RuntimeException::class,
        ];
        yield 'Dropbox without a token' => [StorageType::Dropbox, static fn(): array => ['DROPBOX_ACCESS_TOKEN' => ''], RuntimeException::class];
        yield 'Dropbox with a missing token file' => [
            StorageType::Dropbox,
            static fn(TestFiles $files): array => ['DROPBOX_ACCESS_TOKEN_FILE' => $files->directory() . '/missing-secret'],
            RuntimeException::class,
        ];
        yield 'Dropbox with an empty token file even when plain variable is set' => [
            StorageType::Dropbox,
            static fn(TestFiles $files): array => [
                'DROPBOX_ACCESS_TOKEN' => 'plain-token',
                'DROPBOX_ACCESS_TOKEN_FILE' => $files->withContent("\n", 'secret-file'),
            ],
            RuntimeException::class,
        ];
        yield 'Dropbox directory without a leading slash' => [
            StorageType::Dropbox,
            static fn(): array => ['DROPBOX_ACCESS_TOKEN' => 'token', 'DROPBOX_DIRECTORY' => 'Apps/thumbnails'],
            RuntimeException::class,
        ];
    }

    /**
     * @param Closure(TestFiles): array<string, string> $settings
     * @param class-string<Throwable> $failure
     */
    #[DataProvider('misconfiguredStorages')]
    public function testAMisconfiguredStorageFailsOnlyWhenItIsUsed(StorageType $type, Closure $settings, string $failure): void
    {
        $registry = $this->storageRegistry($settings($this->files));

        $this->assertInstanceOf(LocalStorageService::class, $registry->get(StorageType::Local));
        $this->expectException($failure);
        $registry->get($type);
    }

    public function testAnUnreadableSecretFileFailsLazilyOnlyWhenThatStorageIsUsed(): void
    {
        $secretFile = $this->files->withContent("secret-value\n", 'locked-secret');
        chmod($secretFile, 0o000);

        $registry = $this->storageRegistry(['AWS_SECRET_ACCESS_KEY_FILE' => $secretFile]);
        $this->assertInstanceOf(LocalStorageService::class, $registry->get(StorageType::Local));

        $this->expectException(RuntimeException::class);
        AsUnprivilegedUser::run(fn() => $registry->get(StorageType::S3));
    }

    /**
     * @return iterable<string, array{Closure(TestFiles): array<string, string>, string}>
     */
    public static function secretInputs(): iterable
    {
        yield 'file with trailing LF overrides plain variable' => [
            static fn(TestFiles $files): array => ['AWS_ACCESS_KEY_ID' => 'plain-key', 'AWS_ACCESS_KEY_ID_FILE' => $files->withContent("file-secret\n", 'aws-key-file')],
            'file-secret',
        ];
        yield 'file with trailing CRLF trims both characters' => [
            static fn(TestFiles $files): array => ['AWS_ACCESS_KEY_ID_FILE' => $files->withContent("crlf-secret\r\n", 'aws-key-file')],
            'crlf-secret',
        ];
        yield 'empty *_FILE variable is ignored in favour of plain variable' => [
            static fn(): array => ['AWS_ACCESS_KEY_ID' => 'fallback-key', 'AWS_ACCESS_KEY_ID_FILE' => ''],
            'fallback-key',
        ];
    }

    /**
     * @param Closure(TestFiles): array<string, string> $settings
     */
    #[DataProvider('secretInputs')]
    public function testSecretFilesTakePrecedenceStripNewlinesAndIgnoreEmptyPaths(Closure $settings, string $expectedSecret): void
    {
        $client = $this->container($settings($this->files))->get(S3Client::class);

        $this->assertInstanceOf(S3Client::class, $client);
        $credentials = $client->getCredentials()->wait();
        $this->assertInstanceOf(CredentialsInterface::class, $credentials);
        $this->assertSame($expectedSecret, $credentials->getAccessKeyId());
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function containerParameters(): iterable
    {
        $projectDir = dirname(__DIR__, 3);

        yield 'empty INPUT_DIR falls back to storage/input inside project' => [['INPUT_DIR' => ''], 'app.input_dir', $projectDir . '/storage/input'];
        yield 'relative INPUT_DIR resolves against project directory' => [['INPUT_DIR' => 'storage/custom'], 'app.input_dir', $projectDir . '/storage/custom'];
        yield 'absolute INPUT_DIR is kept unchanged' => [['INPUT_DIR' => '/data/input'], 'app.input_dir', '/data/input'];
        yield 'empty STORAGE_DIR falls back to storage inside project' => [['STORAGE_DIR' => ''], 'app.storage_dir', $projectDir . '/storage'];
        yield 'empty DROPBOX_DIRECTORY defaults to /Apps/image-rescaler' => [['DROPBOX_DIRECTORY' => ''], 'app.dropbox_dir', '/Apps/image-rescaler'];
        yield 'root DROPBOX_DIRECTORY stays a single slash' => [['DROPBOX_DIRECTORY' => '/'], 'app.dropbox_dir', '/'];
        yield 'DROPBOX_DIRECTORY trims trailing slash' => [['DROPBOX_DIRECTORY' => '/Apps/thumbnails/'], 'app.dropbox_dir', '/Apps/thumbnails'];
        yield 'empty DEFAULT_URI and APP_PORT default to localhost:8080' => [['DEFAULT_URI' => '', 'APP_PORT' => ''], 'router.request_context.base_url', 'http://localhost:8080'];
        yield 'empty DEFAULT_URI builds localhost on APP_PORT' => [['DEFAULT_URI' => '', 'APP_PORT' => '8081'], 'router.request_context.base_url', 'http://localhost:8081'];
        yield 'DEFAULT_URI is kept with its scheme, port and path' => [
            ['DEFAULT_URI' => 'https://cdn.test:8443/base', 'APP_PORT' => '8081'],
            'router.request_context.base_url',
            'https://cdn.test:8443/base',
        ];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('containerParameters')]
    public function testContainerParametersResolveEmptyComposeDefaultsAndPaths(array $settings, string $parameter, string $expected): void
    {
        $this->assertSame($expected, $this->container($settings)->getParameter($parameter));
    }

    /**
     * @return iterable<string, array{StorageType, array<string, string>, string}> outside an HTTP request (the CLI) the url of a stored file takes its host and port from DEFAULT_URI
     */
    public static function publicUrls(): iterable
    {
        yield 'S3 uses the configured bucket and region' => [
            StorageType::S3,
            ['AWS_REGION' => 'eu-central-1', 'AWS_BUCKET_NAME' => 'thumbs-bucket'],
            'https://thumbs-bucket.s3.eu-central-1.amazonaws.com/thumb_v1.jpg',
        ];
        yield 'a local file outside a request uses DEFAULT_URI' => [
            StorageType::Local,
            ['DEFAULT_URI' => 'https://cdn.test/base', 'APP_PORT' => '8081'],
            'https://cdn.test/base/files/thumb_v1.jpg',
        ];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('publicUrls')]
    public function testThePublicUrlOfAStoredFile(StorageType $type, array $settings, string $expected): void
    {
        $this->assertSame($expected, $this->storageRegistry($settings)->get($type)->getPublicUrl('thumb_v1.jpg'));
    }

    /**
     * @param array<string, string> $settings
     */
    private function container(array $settings = []): ContainerInterface
    {
        foreach ($settings as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        self::bootKernel();

        return self::getContainer();
    }

    /**
     * @param array<string, string> $settings
     */
    private function storageRegistry(array $settings = []): StorageRegistry
    {
        $registry = $this->container($settings)->get(StorageRegistry::class);
        $this->assertInstanceOf(StorageRegistry::class, $registry);

        return $registry;
    }
}
