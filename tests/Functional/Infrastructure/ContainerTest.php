<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure;

use App\Domain\Enums\StorageType;
use App\Domain\Interfaces\StorageRegistry;
use App\Domain\Interfaces\StorageServiceInterface;
use App\Infrastructure\Adapters\Storage\DropboxStorageService;
use App\Infrastructure\Adapters\Storage\LocalStorageService;
use App\Infrastructure\Adapters\Storage\S3StorageService;
use App\Infrastructure\Kernel;
use Aws\Credentials\CredentialsInterface;
use Aws\S3\S3Client;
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
    private ?Kernel $kernel = null;
    private ?StorageRegistry $registry = null;

    /** @var array<mixed> */
    private array $previousEnv = [];

    /** @var array<mixed> */
    private array $previousServer = [];

    protected function setUp(): void
    {
        $this->previousEnv = $_ENV;
        $this->previousServer = $_SERVER;
        $this->files = new TestFiles();

        foreach (['AWS_ACCESS_KEY_ID_FILE', 'AWS_SECRET_ACCESS_KEY_FILE', 'DROPBOX_ACCESS_TOKEN_FILE'] as $fileVar) {
            unset($_ENV[$fileVar], $_SERVER[$fileVar]);
        }
    }

    protected function tearDown(): void
    {
        $this->registry = null;
        $this->kernel?->shutdown();
        $this->kernel = null;
        $_ENV = $this->previousEnv;
        $_SERVER = $this->previousServer;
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
        $this->assertInstanceOf($adapter, $this->storageRegistry()->get($type));
    }

    /**
     * @return iterable<string, array{StorageType, array<string, string>, class-string<Throwable>, ?string, ?string, bool}>
     */
    public static function misconfiguredStorages(): iterable
    {
        yield 'S3 without a region' => [
            StorageType::S3,
            ['AWS_REGION' => ''],
            InvalidArgumentException::class,
            null,
            null,
            false,
        ];
        yield 'S3 with a missing key file' => [
            StorageType::S3,
            [],
            RuntimeException::class,
            'AWS_ACCESS_KEY_ID_FILE',
            null,
            false,
        ];
        yield 'S3 with a directory as key file' => [
            StorageType::S3,
            [],
            RuntimeException::class,
            'AWS_ACCESS_KEY_ID_FILE',
            null,
            true,
        ];
        yield 'S3 with an empty secret file' => [
            StorageType::S3,
            [],
            RuntimeException::class,
            'AWS_SECRET_ACCESS_KEY_FILE',
            "\r\n",
            false,
        ];
        yield 'Dropbox without a token' => [
            StorageType::Dropbox,
            ['DROPBOX_ACCESS_TOKEN' => ''],
            RuntimeException::class,
            null,
            null,
            false,
        ];
        yield 'Dropbox with a missing token file' => [
            StorageType::Dropbox,
            [],
            RuntimeException::class,
            'DROPBOX_ACCESS_TOKEN_FILE',
            null,
            false,
        ];
        yield 'Dropbox with an empty token file even when plain variable is set' => [
            StorageType::Dropbox,
            ['DROPBOX_ACCESS_TOKEN' => 'plain-token'],
            RuntimeException::class,
            'DROPBOX_ACCESS_TOKEN_FILE',
            "\n",
            false,
        ];
        yield 'Dropbox directory without a leading slash' => [
            StorageType::Dropbox,
            ['DROPBOX_ACCESS_TOKEN' => 'token', 'DROPBOX_DIRECTORY' => 'Apps/thumbnails'],
            RuntimeException::class,
            null,
            null,
            false,
        ];
    }

    public function testTheS3PublicUrlUsesTheConfiguredBucketAndRegion(): void
    {
        $registry = $this->storageRegistry(['AWS_REGION' => 'eu-central-1', 'AWS_BUCKET_NAME' => 'thumbs-bucket']);

        $this->assertSame(
            'https://thumbs-bucket.s3.eu-central-1.amazonaws.com/thumb_v1.jpg',
            $registry->get(StorageType::S3)->getPublicUrl('thumb_v1.jpg'),
        );
    }

    /**
     * @param array<string, string> $settings
     * @param class-string<Throwable> $failure
     */
    #[DataProvider('misconfiguredStorages')]
    public function testAMisconfiguredStorageFailsOnlyWhenItIsUsed(
        StorageType $type,
        array $settings,
        string $failure,
        ?string $secretFileVar,
        ?string $secretFileContent,
        bool $secretIsDirectory,
    ): void {
        if ($secretFileVar !== null) {
            $settings[$secretFileVar] = match (true) {
                $secretIsDirectory => $this->files->directory(),
                $secretFileContent !== null => $this->files->withContent($secretFileContent, 'secret-file'),
                default => $this->files->directory() . '/missing-secret',
            };
        }

        $registry = $this->storageRegistry($settings);

        $this->assertInstanceOf(LocalStorageService::class, $registry->get(StorageType::Local));
        $this->expectException($failure);
        $registry->get($type);
    }

    public function testAnUnreadableSecretFileFailsLazilyOnlyWhenThatStorageIsUsed(): void
    {
        $secretFile = $this->files->withContent("secret-value\n", 'locked-secret');
        chmod($secretFile, 0o000);

        $this->registry = $this->storageRegistry(['AWS_SECRET_ACCESS_KEY_FILE' => $secretFile]);
        $this->assertInstanceOf(LocalStorageService::class, $this->registry->get(StorageType::Local));

        $this->expectException(RuntimeException::class);
        AsUnprivilegedUser::run($this->getS3FromRegistry(...));
    }

    /**
     * @return iterable<string, array{array<string, string>, ?string, string}>
     */
    public static function secretInputs(): iterable
    {
        yield 'file with trailing LF overrides plain variable' => [
            ['AWS_ACCESS_KEY_ID' => 'plain-key'],
            "file-secret\n",
            'file-secret',
        ];
        yield 'file with trailing CRLF trims both characters' => [
            [],
            "crlf-secret\r\n",
            'crlf-secret',
        ];
        yield 'empty *_FILE variable is ignored in favour of plain variable' => [
            ['AWS_ACCESS_KEY_ID' => 'fallback-key', 'AWS_ACCESS_KEY_ID_FILE' => ''],
            null,
            'fallback-key',
        ];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('secretInputs')]
    public function testSecretFilesTakePrecedenceStripNewlinesAndIgnoreEmptyPaths(
        array $settings,
        ?string $fileContent,
        string $expectedSecret,
    ): void {
        if ($fileContent !== null) {
            $settings['AWS_ACCESS_KEY_ID_FILE'] = $this->files->withContent($fileContent, 'aws-key-file');
        }

        $client = $this->container($settings)->get(S3Client::class);
        $this->assertInstanceOf(S3Client::class, $client);
        $credentials = $client->getCredentials()->wait();
        $this->assertInstanceOf(CredentialsInterface::class, $credentials);
        $this->assertSame($expectedSecret, $credentials->getAccessKeyId());
    }

    public function testDropboxReadsAccessTokenFromSecretFileWhenPlainTokenIsEmpty(): void
    {
        $registry = $this->storageRegistry([
            'DROPBOX_ACCESS_TOKEN' => '',
            'DROPBOX_ACCESS_TOKEN_FILE' => $this->files->withContent("dropbox-secret\r\n", 'dropbox-token'),
        ]);

        $this->assertInstanceOf(DropboxStorageService::class, $registry->get(StorageType::Dropbox));
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function containerParameters(): iterable
    {
        $projectDir = dirname(__DIR__, 3);

        yield 'empty INPUT_DIR falls back to storage/input inside project' => [
            ['INPUT_DIR' => ''],
            'app.input_dir',
            $projectDir . '/storage/input',
        ];
        yield 'relative INPUT_DIR resolves against project directory' => [
            ['INPUT_DIR' => 'storage/custom'],
            'app.input_dir',
            $projectDir . '/storage/custom',
        ];
        yield 'absolute INPUT_DIR is kept unchanged' => [
            ['INPUT_DIR' => '/data/input'],
            'app.input_dir',
            '/data/input',
        ];
        yield 'empty STORAGE_DIR falls back to storage inside project' => [
            ['STORAGE_DIR' => ''],
            'app.storage_dir',
            $projectDir . '/storage',
        ];
        yield 'empty DROPBOX_DIRECTORY defaults to /Apps/image-rescaler' => [
            ['DROPBOX_DIRECTORY' => ''],
            'app.dropbox_dir',
            '/Apps/image-rescaler',
        ];
        yield 'root DROPBOX_DIRECTORY stays a single slash' => [
            ['DROPBOX_DIRECTORY' => '/'],
            'app.dropbox_dir',
            '/',
        ];
        yield 'DROPBOX_DIRECTORY trims trailing slash' => [
            ['DROPBOX_DIRECTORY' => '/Apps/thumbnails/'],
            'app.dropbox_dir',
            '/Apps/thumbnails',
        ];
        yield 'empty DEFAULT_URI and APP_PORT default to localhost:8080' => [
            ['DEFAULT_URI' => '', 'APP_PORT' => ''],
            'router.request_context.base_url',
            'http://localhost:8080',
        ];
        yield 'empty DEFAULT_URI builds localhost on APP_PORT' => [
            ['DEFAULT_URI' => '', 'APP_PORT' => '8081'],
            'router.request_context.base_url',
            'http://localhost:8081',
        ];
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
    public function testContainerParametersResolveEmptyComposeDefaultsAndPaths(
        array $settings,
        string $parameter,
        string $expected,
    ): void {
        $this->assertSame($expected, $this->container($settings)->getParameter($parameter));
    }

    /**
     * Outside an HTTP request (the CLI), the url of a stored file takes its host and port from DEFAULT_URI.
     */
    public function testTheLocalUrlOutsideARequestUsesDefaultUri(): void
    {
        $registry = $this->storageRegistry(['DEFAULT_URI' => 'https://cdn.test/base', 'APP_PORT' => '8081']);

        $this->assertSame('https://cdn.test/base/files/thumb_v1.jpg', $registry->get(StorageType::Local)->getPublicUrl('thumb_v1.jpg'));
    }

    /**
     * @param array<string, string> $settings
     */
    private function container(array $settings = []): ContainerInterface
    {
        $this->kernel?->shutdown();
        foreach ($settings as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        $this->kernel = new Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->assertInstanceOf(ContainerInterface::class, $container);

        return $container;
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

    private function getS3FromRegistry(): StorageServiceInterface
    {
        $this->assertNotNull($this->registry);

        return $this->registry->get(StorageType::S3);
    }
}
